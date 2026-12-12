<?php

declare(strict_types=1);

namespace Verti\Seismo\Data;

final readonly class SpanItem
{
    public const string PHASE_TERMINATE = 'terminate';

    public function __construct(
        public string $type,
        public float $offsetMs,
        public float $durationMs,
        public string $label,
        public ?string $result = null,
        public ?int $status = null,
        /** @var array<string, mixed>|null */
        public ?array $meta = null,
        public ?string $phase = null,
    ) {}

    public function inTerminatePhase(float $responseOffsetMs): self
    {
        return new self(
            type: $this->type,
            offsetMs: $responseOffsetMs + $this->offsetMs,
            durationMs: $this->durationMs,
            label: $this->label,
            result: $this->result,
            status: $this->status,
            meta: $this->meta,
            phase: self::PHASE_TERMINATE,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $data = [
            'type' => $this->type,
            'offset_ms' => round(max(0.0, $this->offsetMs), 2),
            'duration_ms' => round(max(0.0, $this->durationMs), 2),
            'label' => $this->label,
        ];

        if ($this->type === 'CACHE' && $this->result !== null) {
            $data['result'] = $this->result;
        }

        if ($this->type === 'HTTP' && $this->status !== null) {
            $data['status'] = $this->status;
        }

        if ($this->meta !== null && $this->meta !== []) {
            $data['meta'] = $this->meta;
        }

        if ($this->phase !== null) {
            $data['phase'] = $this->phase;
        }

        return $data;
    }
}
