<?php

declare(strict_types=1);

namespace Verti\Seismo\Collectors;

use Illuminate\Container\Container;
use Illuminate\Http\Request;
use Verti\Seismo\Data\RequestData;
use Verti\Seismo\Data\SeismoConfig;
use Verti\Seismo\Support\Scrubber;

final class RequestCollector
{
    public function __construct(
        private readonly Scrubber $scrubber,
    ) {}

    public function collect(SeismoConfig $config, string $source): ?RequestData
    {
        if ($source !== 'HTTP') {
            return null;
        }

        // Resolve from the active container so Octane's cloned sandbox request is always read.
        $container = Container::getInstance();

        if (! $container->bound('request')) {
            return null;
        }

        $request = $container->make('request');

        if (! $request instanceof Request) {
            return null;
        }

        $payload = $this->scrubber->scrubArray($request->all(), $config);

        $routeUri = $request->route()?->uri();
        $endpoint = '/'.ltrim(is_string($routeUri) && $routeUri !== '' ? $routeUri : $request->path(), '/');

        return new RequestData(
            method: strtoupper($request->method()),
            endpoint: $endpoint,
            client: $this->resolveClient($request, $config),
            payload: $payload,
        );
    }

    private function resolveClient(Request $request, SeismoConfig $config): ?string
    {
        $platform = $config->clientPlatformHeader !== null
            ? trim((string) $request->header($config->clientPlatformHeader, ''))
            : '';

        $version = $config->clientVersionHeader !== null
            ? trim((string) $request->header($config->clientVersionHeader, ''))
            : '';

        if ($platform !== '' && $version !== '') {
            return sprintf('%s · %s %s', $platform, $config->clientVersionHeader, $version);
        }

        if ($platform !== '') {
            return $platform;
        }

        if ($version !== '' && $config->clientVersionHeader !== null) {
            return sprintf('%s %s', $config->clientVersionHeader, $version);
        }

        if ($config->fallbackUserAgent) {
            $userAgent = trim((string) $request->userAgent());

            if ($userAgent !== '') {
                return $this->scrubber->truncateString($userAgent, 120);
            }
        }

        return null;
    }
}
