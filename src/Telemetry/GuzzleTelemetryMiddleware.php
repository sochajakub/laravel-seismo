<?php

declare(strict_types=1);

namespace Verti\Seismo\Telemetry;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Container\Container;
use Illuminate\Contracts\Foundation\Application;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Throwable;

/**
 * Records the calls of a raw Guzzle client, which fires none of the events of Laravel's `Http::` client.
 */
final class GuzzleTelemetryMiddleware
{
    public const string NAME = 'seismo';

    /**
     * Clients can share one handler stack, so the middleware is replaced instead of added again.
     */
    public static function attachTo(ClientInterface $client): void
    {
        $stack = method_exists($client, 'getConfig') ? $client->getConfig('handler') : null;

        if (! $stack instanceof HandlerStack) {
            return;
        }

        $stack->remove(self::NAME);
        $stack->push(new self, self::NAME);
    }

    public function __invoke(callable $handler): callable
    {
        return function (RequestInterface $request, array $options) use ($handler): PromiseInterface {
            $url = (string) $request->getUri();

            // The session is taken here, because an async call can settle after the response, in the next session.
            $session = $this->session($url);
            $startedAt = microtime(true);

            return $handler($request, $options)->then(
                function (ResponseInterface $response) use ($request, $url, $session, $startedAt): ResponseInterface {
                    $this->record($request->getMethod(), $url, $response->getStatusCode(), $session, $startedAt);

                    return $response;
                },
                function (mixed $reason) use ($request, $url, $session, $startedAt): PromiseInterface {
                    $status = $reason instanceof RequestException ? $reason->getResponse()?->getStatusCode() : null;
                    $this->record($request->getMethod(), $url, $status, $session, $startedAt);

                    return Create::rejectionFor($reason);
                },
            );
        };
    }

    private function session(string $url): ?TelemetrySession
    {
        try {
            $container = Container::getInstance();

            if (! $container instanceof Application
                || OutgoingHttp::isSeismoEndpoint($container, $url)
                || ! TelemetryGate::allows($container, $container)) {
                return null;
            }

            return $container->make(TelemetryTracker::class)->activeSession();
        } catch (Throwable) {
            return null;
        }
    }

    private function record(string $method, string $url, ?int $status, ?TelemetrySession $session, float $startedAt): void
    {
        try {
            $session?->recordHttp($startedAt, TelemetryTracker::formatHttpLabel($method, $url), $status);

            $container = Container::getInstance();

            if (! OutgoingHttp::isSeismoEndpoint($container, $url)) {
                OutgoingHttp::recordBreadcrumb($container, $method, $url, $status);
            }
        } catch (Throwable) {
            // Never interfere with outgoing HTTP calls.
        }
    }
}
