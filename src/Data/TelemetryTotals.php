<?php

declare(strict_types=1);

namespace Verti\Seismo\Data;

final readonly class TelemetryTotals
{
    public function __construct(
        public int $dbCount = 0,
        public float $dbMs = 0.0,
        public int $cacheHits = 0,
        public int $cacheMisses = 0,
        public int $cacheWrites = 0,
        public float $cacheMs = 0.0,
        public int $httpCount = 0,
        public float $httpMs = 0.0,
    ) {}

    /**
     * @return array{
     *     db_count: int,
     *     db_ms: float,
     *     cache_hits: int,
     *     cache_misses: int,
     *     cache_writes: int,
     *     cache_ms: float,
     *     http_count: int,
     *     http_ms: float
     * }
     */
    public function toArray(): array
    {
        return [
            'db_count' => max(0, $this->dbCount),
            'db_ms' => round(max(0.0, $this->dbMs), 2),
            'cache_hits' => max(0, $this->cacheHits),
            'cache_misses' => max(0, $this->cacheMisses),
            'cache_writes' => max(0, $this->cacheWrites),
            'cache_ms' => round(max(0.0, $this->cacheMs), 2),
            'http_count' => max(0, $this->httpCount),
            'http_ms' => round(max(0.0, $this->httpMs), 2),
        ];
    }
}
