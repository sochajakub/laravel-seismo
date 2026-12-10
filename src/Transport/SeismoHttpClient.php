<?php

declare(strict_types=1);

namespace Verti\Seismo\Transport;

use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Response;
use Throwable;
use Verti\Seismo\Data\DeliveryResult;
use Verti\Seismo\Data\EventPayload;
use Verti\Seismo\Data\SeismoConfig;

final class SeismoHttpClient
{
    public const int MAX_SINGLE_BYTES = 262144;

    public const int MAX_BATCH_EVENTS = 100;

    public const int MAX_BATCH_BYTES = 2097152;

    public function __construct(
        private readonly HttpFactory $http,
    ) {}

    public function sendSingle(EventPayload $payload, SeismoConfig $config): DeliveryResult
    {
        try {
            $json = $payload->toJson();
        } catch (Throwable $e) {
            return DeliveryResult::permanent(400, $e->getMessage());
        }

        return $this->sendRawSingle($json, $config, $config->timeout);
    }

    public function sendRawSingle(string $jsonPayload, SeismoConfig $config, ?float $timeout = null): DeliveryResult
    {
        if (strlen($jsonPayload) > self::MAX_SINGLE_BYTES) {
            return DeliveryResult::permanent(413, 'Seismo single event payload exceeds 256 KB limit.');
        }

        return $this->postJson(
            url: $config->endpoint.'/api/v1/ingest',
            jsonBody: $jsonPayload,
            timeout: $timeout ?? $config->timeout,
            config: $config,
        );
    }

    /**
     * @param  list<string>  $jsonPayloads
     */
    public function sendBatch(array $jsonPayloads, SeismoConfig $config): DeliveryResult
    {
        if ($jsonPayloads === []) {
            return DeliveryResult::success();
        }

        if (count($jsonPayloads) > self::MAX_BATCH_EVENTS) {
            return DeliveryResult::permanent(413, 'Seismo batch exceeds maximum of 100 events.');
        }

        $jsonBody = '{"events":['.implode(',', $jsonPayloads).']}';

        if (strlen($jsonBody) > self::MAX_BATCH_BYTES) {
            return DeliveryResult::permanent(413, 'Seismo batch payload exceeds 2 MB limit.');
        }

        return $this->postJson(
            url: $config->endpoint.'/api/v1/ingest/batch',
            jsonBody: $jsonBody,
            timeout: $config->batchTimeout,
            config: $config,
        );
    }

    private function postJson(string $url, string $jsonBody, float $timeout, SeismoConfig $config): DeliveryResult
    {
        try {
            $response = $this->http
                ->connectTimeout($config->connectTimeout)
                ->timeout($timeout)
                ->acceptJson()
                ->withHeaders([
                    'X-Seismo-Key' => $config->apiKey,
                ])
                ->withBody($jsonBody, 'application/json')
                ->post($url);

            return $this->classifyResponse($response);
        } catch (Throwable $e) {
            return DeliveryResult::retryable(null, $e->getMessage());
        }
    }

    private function classifyResponse(Response $response): DeliveryResult
    {
        $status = $response->status();

        if ($status >= 200 && $status < 300) {
            return DeliveryResult::success($status);
        }

        if ($status === 429 || $status >= 500) {
            return DeliveryResult::retryable($status, sprintf('HTTP %d from Seismo ingest API.', $status));
        }

        return DeliveryResult::permanent($status, sprintf('Permanent HTTP %d from Seismo ingest API.', $status));
    }
}
