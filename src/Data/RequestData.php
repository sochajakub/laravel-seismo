<?php

declare(strict_types=1);

namespace Verti\Seismo\Data;

final readonly class RequestData
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public string $method,
        public string $endpoint,
        public ?string $client,
        public array $payload,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $data = [
            'method' => $this->method,
            'endpoint' => $this->endpoint,
        ];

        if ($this->client !== null && $this->client !== '') {
            $data['client'] = $this->client;
        }

        $data['payload'] = $this->payload === [] ? (object) [] : $this->payload;

        return $data;
    }
}
