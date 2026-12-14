<?php

declare(strict_types=1);

namespace Verti\Seismo\Telemetry;

use Illuminate\Contracts\Foundation\Application;
use Throwable;

final class RedisTelemetryBuffer implements TelemetryBuffer
{
    public function __construct(
        private readonly Application $app,
    ) {}

    public static function requestsKey(?string $host = null): string
    {
        return 'seismo:requests:'.($host ?? TelemetryBuilder::resolveHost());
    }

    public static function commandsKey(?string $host = null): string
    {
        return 'seismo:commands:'.($host ?? TelemetryBuilder::resolveHost());
    }

    public static function jobsKey(?string $host = null): string
    {
        return 'seismo:jobs:'.($host ?? TelemetryBuilder::resolveHost());
    }

    public function push(string $key, string $jsonPayload, int $maxItems, ?string $connection = null): bool
    {
        try {
            $redis = $this->resolveConnection($connection);

            if ($redis === null) {
                return false;
            }

            $redis->command('rpush', [$key, $jsonPayload]);
            $redis->command('ltrim', [$key, -max(1, $maxItems), -1]);

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @return list<string>
     */
    public function peek(string $key, int $limit, ?string $connection = null): array
    {
        if ($limit <= 0) {
            return [];
        }

        try {
            $redis = $this->resolveConnection($connection);

            if ($redis === null) {
                return [];
            }

            $items = $redis->command('lrange', [$key, 0, $limit - 1]);

            if (! is_array($items)) {
                return [];
            }

            return array_values(array_filter(
                $items,
                static fn (mixed $item): bool => is_string($item) && $item !== '',
            ));
        } catch (Throwable) {
            return [];
        }
    }

    public function trimLeft(string $key, int $count, ?string $connection = null): void
    {
        if ($count <= 0) {
            return;
        }

        try {
            $redis = $this->resolveConnection($connection);

            if ($redis === null) {
                return;
            }

            $redis->command('ltrim', [$key, $count, -1]);
        } catch (Throwable) {
            // Silently ignore Redis errors.
        }
    }

    private function resolveConnection(?string $connection): mixed
    {
        if (! $this->app->bound('redis')) {
            return null;
        }

        return $this->app->make('redis')->connection($connection);
    }
}
