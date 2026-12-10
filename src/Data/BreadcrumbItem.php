<?php

declare(strict_types=1);

namespace Verti\Seismo\Data;

final readonly class BreadcrumbItem
{
    public function __construct(
        public float $offsetMs,
        public string $type,
        public string $message,
        public ?float $durationMs = null,
    ) {}

    /**
     * @return array{offset_ms: float, type: string, message: string, duration_ms: float|null}
     */
    public function toArray(): array
    {
        return [
            'offset_ms' => $this->offsetMs,
            'type' => $this->type,
            'message' => $this->message,
            'duration_ms' => $this->durationMs,
        ];
    }
}
