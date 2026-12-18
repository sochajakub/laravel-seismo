<?php

declare(strict_types=1);

namespace Verti\Seismo\Data;

final readonly class WorkerData
{
    public function __construct(
        public string $id,
        public int $requests,
        public float $memoryUsedMb,
        public float $memoryRealMb,
        public int $gcRuns,
        public int $gcCollected,
        public int $gcRoots,
        public int $uptimeS,
        public int $memoryLimitMb = 0,
        public int $requestLimit = 0,
    ) {}

    /**
     * @return array<string, int|float|string>
     */
    public function toArray(): array
    {
        $data = [
            'id' => $this->id,
            'requests' => max(0, $this->requests),
            'memory_used_mb' => round(max(0.0, $this->memoryUsedMb), 2),
            'memory_real_mb' => round(max(0.0, $this->memoryRealMb), 2),
            'gc_runs' => max(0, $this->gcRuns),
            'gc_collected' => max(0, $this->gcCollected),
            'gc_roots' => max(0, $this->gcRoots),
            'uptime_s' => max(0, $this->uptimeS),
        ];

        if ($this->memoryLimitMb > 0) {
            $data['memory_limit_mb'] = $this->memoryLimitMb;
        }

        if ($this->requestLimit > 0) {
            $data['request_limit'] = $this->requestLimit;
        }

        return $data;
    }
}
