<?php

declare(strict_types=1);

namespace SomehowDigital\Craft\Lettermint\api;

use Closure;
use Fiber;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Sends the requests of started tasks in parallel, although the SDK waits for each response.
 *
 * A task pauses once its request is queued, and Guzzle sends all queued requests while waiting for any of them. This
 * only works for tasks that share a client.
 *
 * @internal
 */
final readonly class ParallelClient implements ClientInterface
{
	public function __construct(
		private ClientInterface $http,
	) {}

	/**
	 * Runs the task up to its request, at most one. The returned function waits for the response and returns the result.
	 *
	 * @template T
	 * @param Closure():T $task
	 * @return Closure():T
	 */
	public static function start(Closure $task): Closure
	{
		$fiber = new Fiber($task);
		$fiber->start();

		return static function () use ($fiber): mixed {
			// Tasks may also finish without a request.
			if ($fiber->isSuspended()) {
				$fiber->resume();
			}

			return $fiber->getReturn();
		};
	}

	/**
	 * Only within a started task.
	 *
	 * @param array<mixed> $options
	 */
	public function request(string $method, $uri, array $options = []): ResponseInterface
	{
		$promise = $this->http->requestAsync($method, $uri, $options);
		Fiber::suspend();

		/** @var ResponseInterface */
		return $promise->wait();
	}

	/**
	 * @param array<mixed> $options
	 */
	public function requestAsync(string $method, $uri, array $options = []): PromiseInterface
	{
		return $this->http->requestAsync($method, $uri, $options);
	}

	/**
	 * @param array<mixed> $options
	 */
	public function send(RequestInterface $request, array $options = []): ResponseInterface
	{
		return $this->http->send($request, $options);
	}

	/**
	 * @param array<mixed> $options
	 */
	public function sendAsync(RequestInterface $request, array $options = []): PromiseInterface
	{
		return $this->http->sendAsync($request, $options);
	}

	/**
	 * @deprecated Removed from the interface in Guzzle 8.
	 */
	public function getConfig(?string $option = null): mixed
	{
		return $this->http->getConfig($option);
	}
}
