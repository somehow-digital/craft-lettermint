<?php

declare(strict_types=1);

namespace SomehowDigital\Craft\Lettermint\api;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Lettermint\Exceptions\AuthenticationException;
use Lettermint\Exceptions\LettermintConfigException;
use Lettermint\Exceptions\LettermintException;
use Lettermint\Exceptions\NotFoundException;
use Lettermint\Exceptions\PermissionException;
use Lettermint\Lettermint;
use SensitiveParameter;
use SomehowDigital\Craft\Lettermint\enums\ApiError;
use SomehowDigital\Craft\Lettermint\models\ApiResult;
use SomehowDigital\Craft\Lettermint\models\Period;
use SomehowDigital\Craft\Lettermint\models\Project;
use SomehowDigital\Craft\Lettermint\models\Stats;
use SomehowDigital\Craft\Lettermint\models\Team;
use SomehowDigital\Craft\Lettermint\models\TeamApiData;

/**
 * Reads the team, then its usage, project and stats in parallel, unless the token is rejected for the team.
 *
 * @internal
 */
final readonly class TeamApi
{
	/**
	 * Maximum number of domains listed.
	 */
	public const PAGE_SIZE = 100;

	/**
	 * Timeout in seconds, so pages don't hang.
	 */
	private const TIMEOUT = 10;

	public function __construct(
		private ParallelClient $http,
		#[SensitiveParameter]
		private string $token,
	) {}

	/**
	 * Never requests the team's other projects. `project` and `stats` are null without a project; `stats` also when
	 * the project failed to load or `$withStats` is false.
	 */
	public function load(?string $projectId = null, bool $withStats = false): TeamApiData
	{
		$team = $this->read(static fn(Lettermint $client): Team => Mapper::team($client->team->retrieve()))();

		if ($team->error === ApiError::Invalid) {
			$rejected = ApiResult::failed(ApiError::Invalid);

			return new TeamApiData($team, $rejected, $projectId !== null ? $rejected : null);
		}

		$usage = $this->read(static fn(Lettermint $client): ?Period => Mapper::usage($client->team->usage()));

		if ($projectId === null) {
			return new TeamApiData($team, $usage());
		}

		$project = $this->project($projectId);
		$stats = $withStats ? $this->stats($projectId) : null;
		$loaded = $project();

		return new TeamApiData($team, $usage(), $loaded, $loaded->data instanceof Project && $stats instanceof Closure ? $stats() : null);
	}

	/**
	 * Takes domain statuses from the domain list, as a project's domains lack them. A rejected list rejects the
	 * project too.
	 *
	 * @return Closure():ApiResult<Project>
	 */
	private function project(string $projectId): Closure
	{
		$project = $this->read(static fn(Lettermint $client): Project => Mapper::project($client->projects->retrieve($projectId, [
			'include' => ['routes', 'domains'],
		])));

		$domains = $this->read(static fn(Lettermint $client): array => Mapper::domains($client->domains->list([
			'page' => ['size' => self::PAGE_SIZE],
			'sort' => ['domain'],
			'filter' => ['project' => $projectId],
		])->get('data')));

		return static function () use ($project, $domains): ApiResult {
			$loaded = $project();
			$listed = $domains();

			if ($listed->error === ApiError::Invalid) {
				return ApiResult::failed(ApiError::Invalid);
			}

			return $loaded->data instanceof Project
				? ApiResult::loaded($loaded->data->withStatuses($listed->data ?? []))
				: $loaded;
		};
	}

	/**
	 * @return Closure():ApiResult<Stats>
	 */
	private function stats(string $projectId): Closure
	{
		$today = new DateTimeImmutable('today', new DateTimeZone('UTC'));

		return $this->read(static fn(Lettermint $client): Stats => Mapper::stats($client->stats->retrieve([
			'from' => $today->modify(sprintf('-%d days', Stats::DAYS - 1))->format('Y-m-d'),
			'to' => $today->format('Y-m-d'),
			'project_id' => $projectId,
		])));
	}

	/**
	 * Starts the request; the returned function waits for its result.
	 *
	 * @template T
	 * @param Closure(Lettermint):T $request
	 * @return Closure():ApiResult<T>
	 */
	private function read(Closure $request): Closure
	{
		return ParallelClient::start(fn(): ApiResult => $this->result($request));
	}

	/**
	 * @template T
	 * @param Closure(Lettermint):T $request
	 * @return ApiResult<T>
	 */
	private function result(Closure $request): ApiResult
	{
		try {
			return ApiResult::loaded($request(new Lettermint(teamToken: $this->token, timeout: self::TIMEOUT, httpClient: $this->http)));
		} catch (AuthenticationException|LettermintConfigException) {
			// The SDK rejects tokens that aren't valid header values.
			$error = ApiError::Invalid;
		} catch (PermissionException) {
			$error = ApiError::Forbidden;
		} catch (NotFoundException) {
			$error = ApiError::Missing;
		} catch (LettermintException) {
			$error = ApiError::Unavailable;
		}

		return ApiResult::failed($error);
	}
}
