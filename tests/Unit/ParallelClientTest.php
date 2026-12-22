<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Promise\Promise;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Uri;
use Psr\Http\Message\RequestInterface;
use SomehowDigital\Craft\Lettermint\api\ParallelClient;
use SomehowDigital\Craft\Lettermint\enums\TokenStatus;

/**
 * Records when requests are sent and waited for. Unlike `http()`, responses stay pending until then.
 *
 * @param ArrayObject<int,string> $log
 */
function pendingClient(ArrayObject $log): Client
{
	return new Client(['handler' => static function (RequestInterface $request) use ($log): PromiseInterface {
		$path = $request->getUri()->getPath();
		$log[] = "send {$path}";
		$promise = new Promise(static function () use (&$promise, $request, $path, $log): void {
			$log[] = "wait {$path}";
			assertInstance($promise, Promise::class)->resolve(teamApiResponses(TEAM_API_RESPONSES)($request));
		});

		return $promise;
	}]);
}

it('sends all requests after the team before waiting for any of them', function (): void {
	/** @var ArrayObject<int,string> $log */
	$log = new ArrayObject();
	Craft::$container->set(ClientInterface::class, pendingClient($log));

	[$tokenStatus, $api] = lettermintApi()->check('secret', 'team-secret', 'project-1', true);

	expect($log->getArrayCopy())->toBe([
		'send /v1/ping',
		'send /v1/team',
		'wait /v1/team',
		'send /v1/team/usage',
		'send /v1/projects/project-1',
		'send /v1/domains',
		'send /v1/stats',
		'wait /v1/projects/project-1',
		'wait /v1/domains',
		'wait /v1/team/usage',
		'wait /v1/stats',
		'wait /v1/ping',
	]);
	expect($tokenStatus)->toBe(TokenStatus::Valid);
	expect($api?->stats?->data?->totals->sent)->toBe(1000);
});

it('returns the result of a task without a request', function (): void {
	expect(ParallelClient::start(static fn(): string => 'result')())->toBe('result');
});

it('passes other calls on to the client', function (): void {
	$client = new ParallelClient(new Client(['base_uri' => 'https://example.test', 'handler' => static fn(RequestInterface $request, array $options): Response => new Response(200, [], "{$request->getMethod()} {$request->getUri()} " . json_encode($options['timeout'] ?? null))]));
	$request = new Request('GET', '/path');
	$options = ['timeout' => 3];

	expect((string) $client->send($request, $options)->getBody())->toBe('GET https://example.test/path 3');
	expect((string) assertInstance($client->sendAsync($request, $options)->wait(), Response::class)->getBody())->toBe('GET https://example.test/path 3');
	expect((string) assertInstance($client->requestAsync('GET', '/path', $options)->wait(), Response::class)->getBody())->toBe('GET https://example.test/path 3');
	// @phpstan-ignore method.deprecated (still part of the interface)
	expect((string) assertInstance($client->getConfig('base_uri'), Uri::class))->toBe('https://example.test');
});
