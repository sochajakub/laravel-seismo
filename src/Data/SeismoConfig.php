<?php

declare(strict_types=1);

namespace Verti\Seismo\Data;

final readonly class SeismoConfig
{
    /** @var list<string> */
    public const array DEFAULT_REDACT_HEADERS = [
        'authorization',
        'cookie',
        'proxy-authorization',
        'x-auth-token',
        'x-xsrf-token',
        'x-csrf-token',
    ];

    /**
     * @param  list<string>  $scrubFields
     * @param  list<class-string<\Throwable>>  $dontReport
     * @param  list<string>  $requestRedactHeaders
     */
    public function __construct(
        public bool $enabled,
        public string $endpoint,
        public string $apiKey,
        public ?string $versionFile,
        public string $serverTimezone,
        public ?string $clientPlatformHeader,
        public ?string $clientVersionHeader,
        public bool $fallbackUserAgent,
        public float $connectTimeout,
        public float $timeout,
        public float $batchTimeout,
        public ?string $circuitBreakerCacheStore,
        public int $circuitBreakerFailureThreshold,
        public int $circuitBreakerCooldownSeconds,
        public bool $outboxEnabled,
        public ?string $outboxConnection,
        public string $outboxTable,
        public int $outboxMaxRows,
        public int $outboxTtlHours,
        public int $outboxBatchSize,
        public int $outboxMaxAttempts,
        public bool $breadcrumbsEnabled,
        public int $breadcrumbsMaxItems,
        public bool $breadcrumbsQueries,
        public bool $breadcrumbsQueriesInCli,
        public bool $breadcrumbsHttpClient,
        public bool $breadcrumbsLogs,
        public array $scrubFields,
        public array $dontReport,
        public bool $queryBindings = false,
        public bool $requestHeaders = false,
        public array $requestRedactHeaders = self::DEFAULT_REDACT_HEADERS,
        public bool $includePreviousExceptions = false,
        public int $maxPreviousExceptionDepth = 5,
    ) {}

    /**
     * @param  array<string, mixed>  $config
     */
    public static function fromArray(array $config, string $fallbackTimezone = 'UTC'): self
    {
        $clientHeaders = is_array($config['client_headers'] ?? null) ? $config['client_headers'] : [];
        $http = is_array($config['http'] ?? null) ? $config['http'] : [];
        $circuit = is_array($config['circuit_breaker'] ?? null) ? $config['circuit_breaker'] : [];
        $outbox = is_array($config['outbox'] ?? null) ? $config['outbox'] : [];
        $breadcrumbs = is_array($config['breadcrumbs'] ?? null) ? $config['breadcrumbs'] : [];
        $privacy = is_array($config['privacy'] ?? null) ? $config['privacy'] : [];
        $request = is_array($config['request'] ?? null) ? $config['request'] : [];
        $exceptions = is_array($config['exceptions'] ?? null) ? $config['exceptions'] : [];

        $redactHeaders = array_key_exists('redact_headers', $request) && is_array($request['redact_headers'])
            ? array_values(array_filter(
                $request['redact_headers'],
                static fn (mixed $v): bool => is_string($v) && trim($v) !== '',
            ))
            : self::DEFAULT_REDACT_HEADERS;

        $serverTimezone = is_string($config['server_timezone'] ?? null) && $config['server_timezone'] !== ''
            ? $config['server_timezone']
            : $fallbackTimezone;

        $versionFile = is_string($config['version_file'] ?? null) && $config['version_file'] !== ''
            ? $config['version_file']
            : null;

        $cacheStore = is_string($circuit['cache_store'] ?? null) && $circuit['cache_store'] !== ''
            ? $circuit['cache_store']
            : null;

        $outboxConnection = is_string($outbox['connection'] ?? null) && $outbox['connection'] !== ''
            ? $outbox['connection']
            : null;

        return new self(
            enabled: (bool) ($config['enabled'] ?? false),
            endpoint: rtrim((string) ($config['endpoint'] ?? ''), '/'),
            apiKey: (string) ($config['api_key'] ?? ''),
            versionFile: $versionFile,
            serverTimezone: $serverTimezone,
            clientPlatformHeader: is_string($clientHeaders['platform'] ?? null) && $clientHeaders['platform'] !== ''
                ? $clientHeaders['platform']
                : null,
            clientVersionHeader: is_string($clientHeaders['version'] ?? null) && $clientHeaders['version'] !== ''
                ? $clientHeaders['version']
                : null,
            fallbackUserAgent: (bool) ($clientHeaders['fallback_user_agent'] ?? false),
            connectTimeout: (float) ($http['connect_timeout'] ?? 0.5),
            timeout: (float) ($http['timeout'] ?? 1.5),
            batchTimeout: (float) ($http['batch_timeout'] ?? 5.0),
            circuitBreakerCacheStore: $cacheStore,
            circuitBreakerFailureThreshold: max(1, (int) ($circuit['failure_threshold'] ?? 3)),
            circuitBreakerCooldownSeconds: max(1, (int) ($circuit['cooldown_seconds'] ?? 30)),
            outboxEnabled: (bool) ($outbox['enabled'] ?? true),
            outboxConnection: $outboxConnection,
            outboxTable: (string) ($outbox['table'] ?? 'seismo_outbox'),
            outboxMaxRows: max(1, (int) ($outbox['max_rows'] ?? 5000)),
            outboxTtlHours: max(1, (int) ($outbox['ttl_hours'] ?? 24)),
            outboxBatchSize: max(1, min(100, (int) ($outbox['batch_size'] ?? 50))),
            outboxMaxAttempts: max(1, (int) ($outbox['max_attempts'] ?? 20)),
            breadcrumbsEnabled: (bool) ($breadcrumbs['enabled'] ?? true),
            breadcrumbsMaxItems: max(1, (int) ($breadcrumbs['max_items'] ?? 30)),
            breadcrumbsQueries: (bool) ($breadcrumbs['queries'] ?? true),
            breadcrumbsQueriesInCli: (bool) ($breadcrumbs['queries_in_cli'] ?? false),
            breadcrumbsHttpClient: (bool) ($breadcrumbs['http_client'] ?? true),
            breadcrumbsLogs: (bool) ($breadcrumbs['logs'] ?? true),
            scrubFields: array_values(array_filter(
                is_array($config['scrub_fields'] ?? null) ? $config['scrub_fields'] : [],
                static fn (mixed $v): bool => is_string($v) && $v !== '',
            )),
            dontReport: array_values(array_filter(
                is_array($config['dont_report'] ?? null) ? $config['dont_report'] : [],
                static fn (mixed $v): bool => is_string($v) && $v !== '',
            )),
            queryBindings: (bool) ($privacy['query_bindings'] ?? false),
            requestHeaders: (bool) ($request['headers'] ?? false),
            requestRedactHeaders: $redactHeaders,
            includePreviousExceptions: (bool) ($exceptions['include_previous'] ?? false),
            maxPreviousExceptionDepth: max(1, (int) ($exceptions['max_previous_depth'] ?? 5)),
        );
    }

    public function isConfigured(): bool
    {
        return $this->enabled && $this->hasSafeEndpoint() && $this->apiKey !== '';
    }

    public function hasSafeEndpoint(): bool
    {
        if ($this->endpoint === '') {
            return false;
        }

        $parts = parse_url($this->endpoint);

        if ($parts === false || ! isset($parts['scheme'], $parts['host'])) {
            return false;
        }

        $scheme = strtolower($parts['scheme']);
        $host = strtolower($parts['host']);

        if ($scheme === 'https') {
            return true;
        }

        return $scheme === 'http' && in_array($host, ['localhost', '127.0.0.1', '::1'], true);
    }
}
