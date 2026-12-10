<?php

declare(strict_types=1);

namespace Verti\Seismo\Data;

final readonly class EnvironmentData
{
    public function __construct(
        public ?string $appVersion,
        public string $runtime,
        public ?float $peakMemoryMb = null,
    ) {}

    /**
     * @return array<string, string|float>
     */
    public function toArray(): array
    {
        $data = [];

        if ($this->appVersion !== null && $this->appVersion !== '') {
            $data['app_version'] = $this->appVersion;
        }

        $data['runtime'] = $this->runtime;

        if ($this->peakMemoryMb !== null) {
            $data['peak_memory_mb'] = $this->peakMemoryMb;
        }

        return $data;
    }
}
