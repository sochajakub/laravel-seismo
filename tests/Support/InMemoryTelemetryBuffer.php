<?php

declare(strict_types=1);

namespace Verti\Seismo\Tests\Support;

use Verti\Seismo\Telemetry\TelemetryBuffer;

final class InMemoryTelemetryBuffer implements TelemetryBuffer
{
    /** @var array<string, list<string>> */
    public array $lists = [];

    public function push(string $key, string $jsonPayload, int $maxItems, ?string $connection = null): bool
    {
        $this->lists[$key] ??= [];
        $this->lists[$key][] = $jsonPayload;

        if (count($this->lists[$key]) > $maxItems) {
            $this->lists[$key] = array_slice($this->lists[$key], -$maxItems);
        }

        return true;
    }

    /**
     * @return list<string>
     */
    public function peek(string $key, int $limit, ?string $connection = null): array
    {
        return array_slice($this->lists[$key] ?? [], 0, $limit);
    }

    public function trimLeft(string $key, int $count, ?string $connection = null): void
    {
        if (! isset($this->lists[$key])) {
            return;
        }

        $this->lists[$key] = array_slice($this->lists[$key], $count);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function decoded(string $key): array
    {
        return array_map(
            static fn (string $json): array => json_decode($json, true, flags: JSON_THROW_ON_ERROR),
            $this->lists[$key] ?? [],
        );
    }
}
