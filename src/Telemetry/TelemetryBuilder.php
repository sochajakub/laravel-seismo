<?php

declare(strict_types=1);

namespace Verti\Seismo\Telemetry;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;
use Verti\Seismo\Collectors\EnvironmentCollector;
use Verti\Seismo\Data\CommandEventPayload;
use Verti\Seismo\Data\JobEventPayload;
use Verti\Seismo\Data\RequestEventPayload;
use Verti\Seismo\Data\SeismoConfig;
use Verti\Seismo\Data\WorkerData;
use Verti\Seismo\Support\Scrubber;

final class TelemetryBuilder
{
    /** @var list<string> */
    public const array ALLOWED_HTTP_METHODS = [
        'GET',
        'HEAD',
        'POST',
        'PUT',
        'PATCH',
        'DELETE',
        'OPTIONS',
    ];

    /** @var list<string> */
    public const array BUILTIN_IGNORED_COMMANDS = [
        'schedule:run',
        'schedule:work',
        'queue:*',
        'horizon*',
        'octane:*',
        'seismo:*',
    ];

    /** @var list<string> */
    private const array FORBIDDEN_REQUEST_HEADERS = [
        'authorization',
        'cookie',
        'proxy-authorization',
        'x-auth-token',
        'x-xsrf-token',
        'x-csrf-token',
        'x-seismo-key',
    ];

    private const int MAX_REQUEST_BODY_BYTES = 8192;

    private const int MAX_RESPONSE_BODY_BYTES = 8192;

    public function __construct(
        private readonly EnvironmentCollector $environmentCollector,
        private readonly Scrubber $scrubber,
    ) {}

    public function shouldIgnoreCommand(string $command, SeismoConfig $config): bool
    {
        $trimmed = trim($command);

        if ($trimmed === '') {
            return true;
        }

        foreach (self::BUILTIN_IGNORED_COMMANDS as $pattern) {
            if (Str::is($pattern, $trimmed)) {
                return true;
            }
        }

        foreach ($config->commandsIgnore as $pattern) {
            if (Str::is($pattern, $trimmed)) {
                return true;
            }
        }

        return false;
    }

    public function shouldIgnoreJob(string $jobClass, SeismoConfig $config): bool
    {
        $trimmed = trim($jobClass);

        if ($trimmed === '') {
            return true;
        }

        foreach ($config->jobsIgnore as $pattern) {
            if (Str::is($pattern, $trimmed)) {
                return true;
            }
        }

        return false;
    }

    public function shouldIgnoreRequest(Request $request, SeismoConfig $config): bool
    {
        if ($config->requestsIgnore === []) {
            return false;
        }

        $path = '/'.ltrim($request->path(), '/');
        $route = $this->resolveRoute($request);

        foreach ($config->requestsIgnore as $pattern) {
            $normalized = '/'.ltrim($pattern, '/');

            if (Str::is($normalized, $path) || ($route !== '' && Str::is($normalized, $route))) {
                return true;
            }
        }

        return false;
    }

    public function buildRequestEvent(
        Request $request,
        Response $response,
        TelemetrySession $session,
        SeismoConfig $config,
        float $durationMs,
        ?string $eventId = null,
        ?CarbonImmutable $respondedAt = null,
        ?float $terminateMs = null,
        ?WorkerData $worker = null,
    ): ?RequestEventPayload {
        $method = strtoupper($request->method());

        if (! in_array($method, self::ALLOWED_HTTP_METHODS, true)) {
            return null;
        }

        $status = $response->getStatusCode();

        if ($status < 100 || $status > 599) {
            return null;
        }

        if ($this->shouldIgnoreRequest($request, $config)) {
            return null;
        }

        $id = $eventId ?? $session->eventId;
        $totals = $session->totals();
        $occurredAt = $respondedAt ?? CarbonImmutable::now('UTC');
        $duration = round(max(0.0, $durationMs), 2);
        $includeSpans = SpanSampler::shouldIncludeSpans($id, $status, $duration, $totals, $config->requestsTimelineSampleRate);
        [$timezone, $utcOffset] = $this->resolveTimezone($config->serverTimezone);

        return new RequestEventPayload(
            eventId: $this->limitBytes($id, 64),
            occurredAt: $occurredAt->toISOString() ?? $occurredAt->format('Y-m-d\TH:i:s.u\Z'),
            serverTimezone: $timezone,
            serverUtcOffset: $utcOffset,
            host: self::resolveHost(),
            method: $method,
            url: $this->buildScrubbedUrl($request, $config),
            route: $this->limitBytes($this->resolveRoute($request), 512),
            status: $status,
            durationMs: $duration,
            memoryMb: round(memory_get_peak_usage(true) / 1048576, 1),
            userId: $this->resolveUserId(),
            totals: $totals,
            spans: $includeSpans ? $session->spans() : null,
            request: $includeSpans ? $this->collectRequestMetadata($request, $config) : null,
            environment: $includeSpans ? $this->environmentCollector->collect($config, 'HTTP', includePeakMemory: false) : null,
            context: $includeSpans ? $this->collectSessionContext($session, $config) : null,
            terminateMs: $terminateMs,
            response: $includeSpans && $status >= 400 ? $this->collectResponseMetadata($response, $config) : null,
            worker: $worker,
        );
    }

    public function buildCommandEvent(
        string $command,
        string $line,
        int $exitCode,
        TelemetrySession $session,
        SeismoConfig $config,
        float $durationMs,
        ?string $eventId = null,
    ): CommandEventPayload {
        $id = $eventId ?? $session->eventId;
        [$timezone, $utcOffset] = $this->resolveTimezone($config->serverTimezone);
        $normalizedExitCode = $exitCode < 0 ? 1 : min(255, $exitCode);
        $cleanLine = trim($line);

        return new CommandEventPayload(
            eventId: $this->limitBytes($id, 64),
            occurredAt: CarbonImmutable::now('UTC')->toISOString() ?? CarbonImmutable::now('UTC')->format('Y-m-d\TH:i:s.u\Z'),
            serverTimezone: $timezone,
            serverUtcOffset: $utcOffset,
            host: self::resolveHost(),
            command: $this->limitBytes(trim($command), 255),
            line: $this->limitBytes($cleanLine !== '' ? $cleanLine : trim($command), 2048),
            exitCode: $normalizedExitCode,
            durationMs: round(max(0.0, $durationMs), 2),
            memoryMb: round(memory_get_peak_usage(true) / 1048576, 1),
            totals: $session->totals(),
            spans: $session->spans(),
            environment: $this->environmentCollector->collect($config, 'CLI', includePeakMemory: false),
            context: $this->collectSessionContext($session, $config),
        );
    }

    public function buildJobEvent(
        string $jobClass,
        string $queue,
        string $connection,
        int $attempts,
        string $status,
        TelemetrySession $session,
        SeismoConfig $config,
        float $durationMs,
        ?float $queueWaitMs = null,
        ?string $traceId = null,
        ?string $parentType = null,
        ?string $eventId = null,
    ): JobEventPayload {
        $id = $eventId ?? $session->eventId;
        [$timezone, $utcOffset] = $this->resolveTimezone($config->serverTimezone);
        $cleanJob = trim($jobClass);
        $cleanQueue = trim($queue) !== '' ? trim($queue) : 'default';
        $cleanConnection = trim($connection) !== '' ? trim($connection) : 'default';

        return new JobEventPayload(
            eventId: $this->limitBytes($id, 64),
            occurredAt: CarbonImmutable::now('UTC')->toISOString() ?? CarbonImmutable::now('UTC')->format('Y-m-d\TH:i:s.u\Z'),
            serverTimezone: $timezone,
            serverUtcOffset: $utcOffset,
            host: self::resolveHost(),
            job: $this->limitBytes($cleanJob !== '' ? $cleanJob : 'unknown', 255),
            queue: $this->limitBytes($cleanQueue, 128),
            connection: $this->limitBytes($cleanConnection, 64),
            attempts: max(1, $attempts),
            status: in_array($status, ['processed', 'failed', 'released'], true) ? $status : 'processed',
            queueWaitMs: $queueWaitMs !== null ? round(max(0.0, $queueWaitMs), 2) : null,
            durationMs: round(max(0.0, $durationMs), 2),
            memoryMb: round(memory_get_peak_usage(true) / 1048576, 1),
            traceId: $traceId !== null && $traceId !== '' ? $this->limitBytes($traceId, 64) : null,
            parentType: in_array($parentType, ['request', 'command', 'job'], true) ? $parentType : null,
            totals: $session->totals(),
            spans: $session->spans(),
            environment: $this->environmentCollector->collect($config, 'QUEUE', includePeakMemory: false),
            context: $this->collectSessionContext($session, $config),
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    private function collectSessionContext(TelemetrySession $session, SeismoConfig $config): ?array
    {
        $context = $session->context();

        if ($context === []) {
            return null;
        }

        return $this->scrubber->scrubArray($context, $config);
    }

    public static function resolveHost(): string
    {
        $host = gethostname();

        return is_string($host) && $host !== '' ? $host : 'unknown';
    }

    private function resolveRoute(Request $request): string
    {
        try {
            $route = $request->route();

            if ($route === null) {
                return '';
            }

            $uri = $route->uri();

            if (! is_string($uri) || $uri === '') {
                return '';
            }

            return '/'.ltrim($uri, '/');
        } catch (Throwable) {
            return '';
        }
    }

    private function buildScrubbedUrl(Request $request, SeismoConfig $config): string
    {
        $path = '/'.ltrim($request->path(), '/');
        $query = $request->query->all();

        if ($query === []) {
            return $this->limitBytes($path, 2048);
        }

        $scrubbed = $this->scrubber->scrubArray($query, $config);
        $queryString = http_build_query($scrubbed, '', '&', PHP_QUERY_RFC3986);
        $queryString = str_replace('%5BREDACTED%5D', Scrubber::REDACTED, $queryString);

        return $this->limitBytes($path.'?'.$queryString, 2048);
    }

    /**
     * @return array<string, mixed>
     */
    private function collectRequestMetadata(Request $request, SeismoConfig $config): array
    {
        $metadata = [];

        try {
            $ip = $request->ip();

            if (is_string($ip) && $ip !== '') {
                $metadata['ip'] = $ip;
            }
        } catch (Throwable) {
            // Ignore IP resolution errors.
        }

        $forbidden = array_fill_keys(
            array_map(
                static fn (string $name): string => strtolower(trim($name)),
                array_merge(self::FORBIDDEN_REQUEST_HEADERS, $config->requestRedactHeaders),
            ),
            true,
        );

        $headers = [];

        foreach ($config->requestsHeadersAllowlist as $headerName) {
            $normalized = strtolower(trim($headerName));

            if ($normalized === '' || isset($forbidden[$normalized])) {
                continue;
            }

            $value = $request->headers->get($headerName);

            if (is_string($value) && trim($value) !== '') {
                $headers[$headerName] = $this->limitBytes(trim($value), 256);
            }
        }

        if ($headers !== []) {
            $metadata['headers'] = $headers;
        }

        $body = $config->requestsBody ? $this->collectRequestBody($request, $config) : [];

        if ($body !== []) {
            $metadata['payload'] = $body;
        }

        return $metadata;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function collectResponseMetadata(Response $response, SeismoConfig $config): ?array
    {
        if ($response instanceof StreamedResponse || $response instanceof BinaryFileResponse) {
            return null;
        }

        try {
            $content = $response->getContent();

            if (! is_string($content) || trim($content) === '') {
                return null;
            }

            $trimmed = ltrim($content);
            $contentType = strtolower((string) $response->headers->get('Content-Type', ''));
            $looksJson = str_contains($contentType, 'json')
                || str_starts_with($trimmed, '{')
                || str_starts_with($trimmed, '[');

            if ($looksJson) {
                $decoded = json_decode($content, true);

                if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                    if ($decoded === []) {
                        return null;
                    }

                    return [
                        'body' => $this->scrubber->scrubArray($decoded, $config, self::MAX_RESPONSE_BODY_BYTES),
                    ];
                }
            }

            return [
                'body' => $this->scrubber->truncateString($content, self::MAX_RESPONSE_BODY_BYTES),
            ];
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @return array<array-key, mixed>
     */
    private function collectRequestBody(Request $request, SeismoConfig $config): array
    {
        try {
            // Not $request->all(): the query string already travels in the url.
            $input = $request->isJson() ? $request->json()->all() : $request->request->all();
            $files = $request->files->all();

            array_walk_recursive($files, static function (mixed &$file): void {
                if ($file instanceof UploadedFile) {
                    $file = sprintf('[FILE %s %s]', $file->getClientOriginalName(), $file->getClientMimeType());
                }
            });

            return $this->scrubber->scrubArray(array_replace_recursive($input, $files), $config, self::MAX_REQUEST_BODY_BYTES);
        } catch (Throwable) {
            return [];
        }
    }

    private function resolveUserId(): ?string
    {
        try {
            $container = Container::getInstance();

            if (! $container->bound('auth')) {
                return null;
            }

            $id = $container->make('auth')->id();

            if ($id === null || $id === '') {
                return null;
            }

            return (string) $id;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function resolveTimezone(string $configuredTimezone): array
    {
        try {
            $tz = new DateTimeZone($configuredTimezone);
            $offset = (new DateTimeImmutable('now', $tz))->format('P');

            return [$configuredTimezone, $offset];
        } catch (Throwable) {
            return ['UTC', '+00:00'];
        }
    }

    private function limitBytes(string $value, int $maxBytes): string
    {
        if (strlen($value) <= $maxBytes) {
            return $value;
        }

        return mb_strcut($value, 0, $maxBytes, 'UTF-8');
    }
}
