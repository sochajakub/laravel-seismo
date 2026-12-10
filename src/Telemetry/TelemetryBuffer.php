<?php

declare(strict_types=1);

namespace Verti\Seismo\Telemetry;

interface TelemetryBuffer
{
    public function push(string $key, string $jsonPayload, int $maxItems, ?string $connection = null): bool;

    /**
     * @return list<string>
     */
    public function peek(string $key, int $limit, ?string $connection = null): array;

    public function trimLeft(string $key, int $count, ?string $connection = null): void;
}
