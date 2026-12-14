<?php

declare(strict_types=1);

namespace Verti\Seismo\Data;

final readonly class JobEventPayload
{
    /**
     * @param  list<SpanItem>|null  $spans
     * @param  array<string, string>|null  $context
     */
    public function __construct(
        public string $eventId,
        public string $occurredAt,
        public ?string $serverTimezone,
        public ?string $serverUtcOffset,
        public string $host,
        public string $job,
        public string $queue,
        public string $connection,
        public int $attempts,
        public string $status,
        public ?float $queueWaitMs,
        public float $durationMs,
        public ?float $memoryMb,
        public ?string $traceId,
        public ?string $parentType,
        public TelemetryTotals $totals,
        public ?array $spans = null,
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
        $data['job'] = $this->job;
        $data['queue'] = $this->queue;
        $data['connection'] = $this->connection;
        $data['attempts'] = max(1, $this->attempts);
        $data['status'] = $this->status;

        if ($this->queueWaitMs !== null) {
            $data['queue_wait_ms'] = round(max(0.0, $this->queueWaitMs), 2);
        }

        $data['duration_ms'] = round(max(0.0, $this->durationMs), 2);

        if ($this->memoryMb !== null) {
            $data['memory_mb'] = round(max(0.0, $this->memoryMb), 1);
        }

        if ($this->traceId !== null && $this->traceId !== '') {
            $data['trace_id'] = $this->traceId;

            if ($this->parentType !== null && $this->parentType !== '') {
                $data['parent_type'] = $this->parentType;
            }
        }

        $data['totals'] = $this->totals->toArray();

        if ($this->spans !== null) {
            $data['spans'] = array_map(
                static fn (SpanItem $span): array => $span->toArray(),
                $this->spans,
            );
        }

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
