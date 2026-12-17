<?php

declare(strict_types=1);

namespace Verti\Seismo\Data;

final readonly class RequestEventPayload
{
    /**
     * @param  list<SpanItem>|null  $spans
     * @param  array<string, mixed>|null  $request
     * @param  array<string, string>|null  $context
     * @param  array<string, mixed>|null  $response
     */
    public function __construct(
        public string $eventId,
        public string $occurredAt,
        public ?string $serverTimezone,
        public ?string $serverUtcOffset,
        public string $host,
        public string $method,
        public string $url,
        public string $route,
        public int $status,
        public float $durationMs,
        public ?float $memoryMb,
        public ?string $userId,
        public TelemetryTotals $totals,
        public ?array $spans = null,
        public ?array $request = null,
        public ?EnvironmentData $environment = null,
        public ?array $context = null,
        public ?float $terminateMs = null,
        public ?array $response = null,
        public ?WorkerData $worker = null,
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
        $data['method'] = $this->method;
        $data['url'] = $this->url;
        $data['route'] = $this->route;
        $data['status'] = $this->status;
        $data['duration_ms'] = round(max(0.0, $this->durationMs), 2);

        if ($this->terminateMs !== null) {
            $data['terminate_ms'] = round(max(0.0, $this->terminateMs), 2);
        }

        if ($this->memoryMb !== null) {
            $data['memory_mb'] = round(max(0.0, $this->memoryMb), 1);
        }

        if ($this->worker !== null) {
            $data['worker'] = $this->worker->toArray();
        }

        if ($this->userId !== null && $this->userId !== '') {
            $data['user_id'] = $this->userId;
        }

        $data['totals'] = $this->totals->toArray();

        // Seismo ignores request/environment/context without spans, so only send them when sampled.
        if ($this->spans !== null) {
            $data['spans'] = array_map(
                static fn (SpanItem $span): array => $span->toArray(),
                $this->spans,
            );

            if ($this->request !== null && $this->request !== []) {
                $data['request'] = $this->request;
            }

            if ($this->response !== null && $this->response !== []) {
                $data['response'] = $this->response;
            }

            if ($this->environment !== null) {
                $data['environment'] = $this->environment->toArray();
            }

            if ($this->context !== null && $this->context !== []) {
                $data['context'] = $this->context;
            }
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
