<?php

declare(strict_types=1);

namespace Verti\Seismo\Telemetry;

use Verti\Seismo\Data\WorkerData;

/**
 * Per-worker state under Octane. Static fields are isolated per thread in FrankenPHP ZTS
 * and per process in Swoole/RoadRunner, and reset naturally when the worker script restarts.
 */
final class OctaneWorkerState
{
    private static ?string $id = null;

    private static int $requests = 0;

    private static ?float $startedAt = null;

    private static int $memoryLimitMb = 0;

    private static int $requestLimit = 0;

    private static ?WorkerData $current = null;

    public static function onRequestReceived(?float $now = null): WorkerData
    {
        $timestamp = $now ?? microtime(true);

        if (self::$id === null) {
            self::$id = bin2hex(random_bytes(4));
            self::$startedAt = $timestamp;
            self::$memoryLimitMb = self::parseMemoryLimitMb((string) ini_get('memory_limit'));
            self::$requestLimit = self::readRequestLimit();
        }

        self::$requests++;

        $gc = gc_status();

        self::$current = new WorkerData(
            id: self::$id,
            requests: self::$requests,
            memoryUsedMb: round(memory_get_usage(false) / 1048576, 2),
            memoryRealMb: round(memory_get_usage(true) / 1048576, 2),
            gcRuns: (int) ($gc['runs'] ?? 0),
            gcCollected: (int) ($gc['collected'] ?? 0),
            gcRoots: (int) ($gc['roots'] ?? 0),
            uptimeS: max(0, (int) round($timestamp - (self::$startedAt ?? $timestamp))),
            memoryLimitMb: self::$memoryLimitMb,
            requestLimit: self::$requestLimit,
        );

        return self::$current;
    }

    /**
     * `octane:frankenphp --max-requests` reaches the worker script as MAX_REQUESTS. 0 = unknown.
     */
    private static function readRequestLimit(): int
    {
        $raw = $_ENV['MAX_REQUESTS'] ?? $_SERVER['MAX_REQUESTS'] ?? getenv('MAX_REQUESTS');

        return is_numeric($raw) ? max(0, (int) $raw) : 0;
    }

    public static function parseMemoryLimitMb(string $raw): int
    {
        $value = trim($raw);

        if ($value === '' || $value === '-1') {
            return 0;
        }

        if (! preg_match('/^(\d+)\s*([KMG])?$/i', $value, $matches)) {
            return 0;
        }

        $bytes = (float) $matches[1];
        $unit = strtoupper($matches[2] ?? '');

        $bytes *= match ($unit) {
            'K' => 1024.0,
            'M' => 1048576.0,
            'G' => 1073741824.0,
            default => 1.0,
        };

        return max(0, (int) round($bytes / 1048576.0));
    }

    public static function current(): ?WorkerData
    {
        return self::$current;
    }

    public static function clearCurrent(): void
    {
        self::$current = null;
    }

    /**
     * @internal For test isolation only.
     */
    public static function reset(): void
    {
        self::$id = null;
        self::$requests = 0;
        self::$startedAt = null;
        self::$memoryLimitMb = 0;
        self::$requestLimit = 0;
        self::$current = null;
    }
}
