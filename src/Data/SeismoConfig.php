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

    /** @var list<string> */
    public const array DEFAULT_REQUEST_HEADERS_ALLOWLIST = [
        'X-App-Version',
        'X-Platform',
    ];

    /**
     * @param  list<string>  $scrubFields
     * @param  list<class-string<\Throwable>>  $dontReport
     * @param  list<string>  $requestRedactHeaders
     * @param  list<string>  $requestsHeadersAllowlist
     * @param  list<string>  $requestsIgnore
     * @param  list<string>  $commandsIgnore
     * @param  list<string>  $jobsIgnore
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
        public bool $requestsEnabled = true,
        public ?string $requestsRedisConnection = null,
        public int $requestsBufferMaxItems = 50000,
        public int $requestsBatchSize = 500,
        public array $requestsHeadersAllowlist = self::DEFAULT_REQUEST_HEADERS_ALLOWLIST,
        public array $requestsIgnore = [],
        public bool $commandsEnabled = true,
        public ?string $commandsRedisConnection = null,
        public int $commandsBufferMaxItems = 5000,
        public int $commandsBatchSize = 100,
        public array $commandsIgnore = [],
        public float $requestsTimelineSampleRate = 1.0,
        public bool $requestsBody = false,
        public bool $jobData = false,
        public bool $jobsEnabled = true,
        public ?string $jobsRedisConnection = null,
        public int $jobsBufferMaxItems = 50000,
        public int $jobsBatchSize = 500,
        public array $jobsIgnore = [],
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
        $requests = is_array($config['requests'] ?? null) ? $config['requests'] : [];
        $telemetry = is_array($config['telemetry'] ?? null) ? $config['telemetry'] : [];
        $commands = is_array($config['commands'] ?? null) ? $config['commands'] : [];
        $jobs = is_array($config['jobs'] ?? null) ? $config['jobs'] : [];

        $redactHeaders = array_key_exists('redact_headers', $request) && is_array($request['redact_headers'])
            ? array_values(array_filter(
                $request['redact_headers'],
                static fn (mixed $v): bool => is_string($v) && trim($v) !== '',
            ))
            : self::DEFAULT_REDACT_HEADERS;

        $requestsHeadersAllowlist = array_key_exists('headers_allowlist', $requests) && is_array($requests['headers_allowlist'])
            ? array_values(array_filter(
                $requests['headers_allowlist'],
                static fn (mixed $v): bool => is_string($v) && trim($v) !== '',
            ))
            : self::DEFAULT_REQUEST_HEADERS_ALLOWLIST;

        $requestsRedisConnection = is_string($requests['redis_connection'] ?? null) && $requests['redis_connection'] !== ''
            ? $requests['redis_connection']
            : null;

        $commandsRedisConnection = is_string($commands['redis_connection'] ?? null) && $commands['redis_connection'] !== ''
            ? $commands['redis_connection']
            : null;

        $jobsRedisConnection = is_string($jobs['redis_connection'] ?? null) && $jobs['redis_connection'] !== ''
            ? $jobs['redis_connection']
            : null;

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
            requestsEnabled: (bool) ($requests['enabled'] ?? true),
            requestsRedisConnection: $requestsRedisConnection,
            requestsBufferMaxItems: max(1, (int) ($requests['buffer_max_items'] ?? 50000)),
            requestsBatchSize: max(1, min(500, (int) ($requests['batch_size'] ?? 500))),
            requestsHeadersAllowlist: $requestsHeadersAllowlist,
            requestsIgnore: array_values(array_filter(
                is_array($requests['ignore'] ?? null) ? $requests['ignore'] : [],
                static fn (mixed $v): bool => is_string($v) && $v !== '',
            )),
            commandsEnabled: (bool) ($commands['enabled'] ?? true),
            commandsRedisConnection: $commandsRedisConnection,
            commandsBufferMaxItems: max(1, (int) ($commands['buffer_max_items'] ?? 5000)),
            commandsBatchSize: max(1, min(100, (int) ($commands['batch_size'] ?? 100))),
            commandsIgnore: array_values(array_filter(
                is_array($commands['ignore'] ?? null) ? $commands['ignore'] : [],
                static fn (mixed $v): bool => is_string($v) && $v !== '',
            )),
            requestsTimelineSampleRate: max(0.0, min(1.0, (float) ($requests['timeline_sample_rate'] ?? 1.0))),
            requestsBody: (bool) ($requests['body'] ?? false),
            jobData: (bool) ($telemetry['job_data'] ?? false),
            jobsEnabled: (bool) ($jobs['enabled'] ?? true),
            jobsRedisConnection: $jobsRedisConnection,
            jobsBufferMaxItems: max(1, (int) ($jobs['buffer_max_items'] ?? 50000)),
            jobsBatchSize: max(1, min(500, (int) ($jobs['batch_size'] ?? 500))),
            jobsIgnore: array_values(array_filter(
                is_array($jobs['ignore'] ?? null) ? $jobs['ignore'] : [],
                static fn (mixed $v): bool => is_string($v) && $v !== '',
            )),
        );
    }

    public function isConfigured(): bool
    {
        return $this->enabled && $this->hasSafeEndpoint() && $this->apiKey !== '';
    }

    public function isRequestsConfigured(): bool
    {
        return $this->isConfigured() && $this->requestsEnabled;
    }

    public function isCommandsConfigured(): bool
    {
        return $this->isConfigured() && $this->commandsEnabled;
    }

    public function isJobsConfigured(): bool
    {
        return $this->isConfigured() && $this->jobsEnabled;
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
