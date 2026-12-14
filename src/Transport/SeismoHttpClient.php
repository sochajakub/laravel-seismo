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

    public const int MAX_REQUESTS_BATCH_EVENTS = 500;

    public const int MAX_COMMANDS_BATCH_EVENTS = 100;

    public const int MAX_BATCH_BYTES = 2097152;

    public function __construct(
        private readonly HttpFactory $http,
    ) {}

    public function sendSingle(EventPayload $payload, SeismoConfig $config): DeliveryResult
    {
        try {
            $json = $this->encodeWithinSingleLimit($payload);
        } catch (Throwable $e) {
            return DeliveryResult::permanent(400, $e->getMessage());
        }

        return $this->sendRawSingle($json, $config, $config->timeout);
    }

    private function encodeWithinSingleLimit(EventPayload $payload): string
    {
        $json = $payload->toJson();

        if (strlen($json) <= self::MAX_SINGLE_BYTES) {
            return $json;
        }

        $data = $payload->toArray();
        $flags = JSON_THROW_ON_ERROR
            | JSON_UNESCAPED_SLASHES
            | JSON_UNESCAPED_UNICODE
            | JSON_PRESERVE_ZERO_FRACTION
            | JSON_INVALID_UTF8_SUBSTITUTE;

        // Progressive shedding so oversized context/snippets never drop the core exception.
        if (isset($data['exception']['frames']) && is_array($data['exception']['frames'])) {
            foreach ($data['exception']['frames'] as &$frame) {
                unset($frame['code_snippet']);
            }
            unset($frame);

            $json = json_encode($data, $flags);

            if (strlen($json) <= self::MAX_SINGLE_BYTES) {
                return $json;
            }
        }

        if (isset($data['request']['payload'])) {
            $data['request']['payload'] = ['_truncated' => true];
            $json = json_encode($data, $flags);

            if (strlen($json) <= self::MAX_SINGLE_BYTES) {
                return $json;
            }
        }

        if (isset($data['breadcrumbs']) && is_array($data['breadcrumbs'])) {
            $data['breadcrumbs'] = array_slice($data['breadcrumbs'], -5);
            $json = json_encode($data, $flags);

            if (strlen($json) <= self::MAX_SINGLE_BYTES) {
                return $json;
            }
        }

        $data['context'] = ['_truncated' => true];

        return json_encode($data, $flags);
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

    /**
     * @param  list<string>  $jsonPayloads
     */
    public function sendRequestsBatch(array $jsonPayloads, SeismoConfig $config): DeliveryResult
    {
        if ($jsonPayloads === []) {
            return DeliveryResult::success();
        }

        if (count($jsonPayloads) > self::MAX_REQUESTS_BATCH_EVENTS) {
            return DeliveryResult::permanent(413, 'Seismo requests batch exceeds maximum of 500 events.');
        }

        $jsonBody = '{"requests":['.implode(',', $jsonPayloads).']}';

        if (strlen($jsonBody) > self::MAX_BATCH_BYTES) {
            return DeliveryResult::permanent(413, 'Seismo requests batch payload exceeds 2 MB limit.');
        }

        return $this->postJson(
            url: $config->endpoint.'/api/v1/requests',
            jsonBody: $jsonBody,
            timeout: $config->batchTimeout,
            config: $config,
        );
    }

    /**
     * @param  list<string>  $jsonPayloads
     */
    public function sendJobsBatch(array $jsonPayloads, SeismoConfig $config): DeliveryResult
    {
        if ($jsonPayloads === []) {
            return DeliveryResult::success();
        }

        if (count($jsonPayloads) > self::MAX_REQUESTS_BATCH_EVENTS) {
            return DeliveryResult::permanent(413, 'Seismo jobs batch exceeds maximum of 500 events.');
        }

        $jsonBody = '{"jobs":['.implode(',', $jsonPayloads).']}';

        if (strlen($jsonBody) > self::MAX_BATCH_BYTES) {
            return DeliveryResult::permanent(413, 'Seismo jobs batch payload exceeds 2 MB limit.');
        }

        return $this->postJson(
            url: $config->endpoint.'/api/v1/jobs',
            jsonBody: $jsonBody,
            timeout: $config->batchTimeout,
            config: $config,
        );
    }

    /**
     * @param  list<string>  $jsonPayloads
     */
    public function sendCommandsBatch(array $jsonPayloads, SeismoConfig $config, ?float $timeout = null): DeliveryResult
    {
        if ($jsonPayloads === []) {
            return DeliveryResult::success();
        }

        if (count($jsonPayloads) > self::MAX_COMMANDS_BATCH_EVENTS) {
            return DeliveryResult::permanent(413, 'Seismo commands batch exceeds maximum of 100 events.');
        }

        $jsonBody = '{"commands":['.implode(',', $jsonPayloads).']}';

        if (strlen($jsonBody) > self::MAX_BATCH_BYTES) {
            return DeliveryResult::permanent(413, 'Seismo commands batch payload exceeds 2 MB limit.');
        }

        return $this->postJson(
            url: $config->endpoint.'/api/v1/commands',
            jsonBody: $jsonBody,
            timeout: $timeout ?? $config->batchTimeout,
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

        $bodyError = $this->extractErrorMessage($response);

        return DeliveryResult::permanent(
            $status,
            $bodyError ?? sprintf('Permanent HTTP %d from Seismo ingest API.', $status),
        );
    }

    private function extractErrorMessage(Response $response): ?string
    {
        try {
            $decoded = $response->json();

            if (is_array($decoded) && is_string($decoded['error'] ?? null) && trim($decoded['error']) !== '') {
                return trim($decoded['error']);
            }
        } catch (Throwable) {
            // Fall back to generic status message.
        }

        return null;
    }
}
