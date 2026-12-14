<?php

declare(strict_types=1);

namespace Verti\Seismo\Telemetry;

use Illuminate\Container\Container;
use Verti\Seismo\Breadcrumbs\BreadcrumbBuffer;
use Verti\Seismo\Support\Scrubber;

/**
 * Rules shared by both sources of outgoing calls: the events of `Http::` and the middleware of raw Guzzle clients.
 */
final class OutgoingHttp
{
    public static function isSeismoEndpoint(Container $container, string $url): bool
    {
        $endpoint = (string) $container->make('config')->get('seismo.endpoint', '');

        return $endpoint !== '' && str_starts_with($url, rtrim($endpoint, '/').'/api/v1/');
    }

    public static function recordBreadcrumb(Container $container, string $method, string $url, ?int $status): void
    {
        $config = $container->make('config');

        if (! (bool) $config->get('seismo.breadcrumbs.enabled', true) || ! (bool) $config->get('seismo.breadcrumbs.http_client', true)) {
            return;
        }

        $container->make(BreadcrumbBuffer::class)->record('HTTP', sprintf(
            '%s %s -> %s',
            strtoupper($method),
            $container->make(Scrubber::class)->stripQueryString($url),
            $status ?? 'CONNECTION_FAILED',
        ));
    }
}
