<?php

declare(strict_types=1);

namespace Verti\Seismo\Data;

final readonly class CommandEventPayload
{
    /**
     * @param  list<SpanItem>  $spans
     * @param  array<string, string>|null  $context
     */
    public function __construct(
        public string $eventId,
        public string $occurredAt,
        public ?string $serverTimezone,
        public ?string $serverUtcOffset,
        public string $host,
        public string $command,
        public ?string $line,
        public int $exitCode,
        public float $durationMs,
        public ?float $memoryMb,
        public TelemetryTotals $totals,
        public array $spans = [],
        public ?EnvironmentData $environment = null,
        public ?array $context = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $data = [
            'event_id' => $this->eventId,
            'occurred_at' => $this->occurredAt,
        ];

        if ($this->serverTimezone !== null && $this->serverTimezone !== '') {
            $data['server_timezone'] = $this->serverTimezone;
        }

        if ($this->serverUtcOffset !== null && $this->serverUtcOffset !== '') {
            $data['server_utc_offset'] = $this->serverUtcOffset;
        }

        $data['host'] = $this->host;
        $data['command'] = $this->command;

        if ($this->line !== null && $this->line !== '') {
            $data['line'] = $this->line;
        }

        $data['exit_code'] = $this->exitCode;
        $data['duration_ms'] = round(max(0.0, $this->durationMs), 2);

        if ($this->memoryMb !== null) {
            $data['memory_mb'] = round(max(0.0, $this->memoryMb), 1);
        }

        $data['totals'] = $this->totals->toArray();
        $data['spans'] = array_map(
            static fn (SpanItem $span): array => $span->toArray(),
            $this->spans,
        );

        if ($this->environment !== null) {
            $data['environment'] = $this->environment->toArray();
        }

        if ($this->context !== null && $this->context !== []) {
            $data['context'] = $this->context;
        }

        return $data;
    }

    public function toJson(): string
    {
        return json_encode(
            $this->toArray(),
            JSON_THROW_ON_ERROR
                | JSON_UNESCAPED_SLASHES
                | JSON_UNESCAPED_UNICODE
                | JSON_PRESERVE_ZERO_FRACTION
                | JSON_INVALID_UTF8_SUBSTITUTE,
        );
    }
}
