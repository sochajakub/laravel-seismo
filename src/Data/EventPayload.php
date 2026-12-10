<?php

declare(strict_types=1);

namespace Verti\Seismo\Data;

use JsonException;

final readonly class EventPayload
{
    /**
     * @param  array<string, mixed>  $context
     * @param  list<BreadcrumbItem>|null  $breadcrumbs
     */
    public function __construct(
        public string $eventId,
        public string $type,
        public string $source,
        public string $occurredAt,
        public string $serverTimezone,
        public string $serverUtcOffset,
        public string $host,
        public EnvironmentData $environment,
        public array $context = [],
        public ?ExceptionData $exception = null,
        public ?array $breadcrumbs = null,
        public ?RequestData $request = null,
        public ?string $level = null,
        public ?string $message = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $data = [
            'event_id' => $this->eventId,
            'type' => $this->type,
        ];

        if ($this->type === 'log') {
            $data['level'] = $this->level ?? 'INFO';
            $data['source'] = $this->source;
            $data['occurred_at'] = $this->occurredAt;
            $data['server_timezone'] = $this->serverTimezone;
            $data['server_utc_offset'] = $this->serverUtcOffset;
            $data['host'] = $this->host;
            $data['message'] = $this->message ?? '';
            $data['context'] = $this->context === [] ? (object) [] : $this->context;
            $data['environment'] = $this->environment->toArray();

            return $data;
        }

        $data['source'] = $this->source;
        $data['occurred_at'] = $this->occurredAt;
        $data['server_timezone'] = $this->serverTimezone;
        $data['server_utc_offset'] = $this->serverUtcOffset;
        $data['host'] = $this->host;

        if ($this->exception !== null) {
            $data['exception'] = $this->exception->toArray();
        }

        $data['breadcrumbs'] = array_map(
            static fn (BreadcrumbItem $item): array => $item->toArray(),
            $this->breadcrumbs ?? [],
        );

        $data['environment'] = $this->environment->toArray();

        if ($this->request !== null) {
            $data['request'] = $this->request->toArray();
        }

        $data['context'] = $this->context === [] ? (object) [] : $this->context;

        return $data;
    }

    /**
     * @throws JsonException
     */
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
