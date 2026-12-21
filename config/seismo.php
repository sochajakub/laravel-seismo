<?php

declare(strict_types=1);

return [
    'enabled' => (bool) env('SEISMO_ENABLED', false),
    'endpoint' => (string) env('SEISMO_ENDPOINT', ''),
    'api_key' => (string) env('SEISMO_API_KEY', ''),

    'version_file' => env('SEISMO_VERSION_FILE', '.deploy/current-version'),
    'server_timezone' => env('SEISMO_SERVER_TIMEZONE', env('APP_SERVER_TIMEZONE', env('APP_TIMEZONE', 'UTC'))),

    'client_headers' => [
        'platform' => 'X-App-Platform',
        'version' => 'X-App-Version',
        'fallback_user_agent' => false,
    ],

    'http' => [
        'connect_timeout' => 0.5,
        'timeout' => 1.5,
        'batch_timeout' => 5.0,
    ],

    'circuit_breaker' => [
        'cache_store' => env('SEISMO_CACHE_STORE'), // null = default app cache store
        'failure_threshold' => 3,
        'cooldown_seconds' => 30,
    ],

    'outbox' => [
        'enabled' => true,
        'connection' => env('SEISMO_OUTBOX_CONNECTION'), // null = default DB connection
        'table' => 'seismo_outbox',
        'max_rows' => 5000,
        'ttl_hours' => 24,
        'batch_size' => 50,
        'max_attempts' => 20,
    ],

    'breadcrumbs' => [
        'enabled' => true,
        'max_items' => 30,
        'queries' => true,
        'queries_in_cli' => false,
        'http_client' => true,
        'logs' => true,
    ],

    'privacy' => [
        'query_bindings' => false,
    ],

    'request' => [
        'headers' => false,
        'redact_headers' => [
            'authorization',
            'cookie',
            'proxy-authorization',
            'x-auth-token',
            'x-xsrf-token',
            'x-csrf-token',
        ],
    ],

    'exceptions' => [
        'include_previous' => false,
        'max_previous_depth' => 5,
    ],

    'scrub_fields' => [
        'password',
        'password_confirmation',
        'current_password',
        'pwd',
        'passwd',
        'pin',
        'otp',
        'token',
        'jwt',
        'secret',
        'private_key',
        'api_key',
        'apikey',
        'authorization',
        'signature',
        'cookie',
        'session',
        'card_number',
        'cvv',
        'credit_card',
        'iban',
    ],

    'dont_report' => [
        // Exception classes ignored by Seismo in addition to the application's exception handler.
    ],

    'telemetry' => [
        // Where request and fallback command telemetry waits for seismo:ship-requests:
        // 'redis' or 'database' (table on the outbox connection, for apps without Redis).
        'buffer' => env('SEISMO_TELEMETRY_BUFFER', 'redis'),
        'table' => 'seismo_telemetry',
        // Send the constructor arguments of queued jobs with JOB spans (scrubbed with `scrub_fields`, max 2 KB per job).
        'job_data' => false,
        // REDIS spans for commands sent outside the cache events: locks, add(), increment(), rate limiter.
        // Enable only against a Seismo server that accepts the REDIS span type: an older one rejects the whole request.
        'redis_commands' => [
            'enabled' => (bool) env('SEISMO_REDIS_COMMANDS', false),
            'ignore_connections' => ['horizon'],
        ],
    ],

    'requests' => [
        'enabled' => (bool) env('SEISMO_REQUESTS_ENABLED', true),
        'timeline_sample_rate' => (float) env('SEISMO_TIMELINE_SAMPLE_RATE', 1.0),
        // Send the request body with the timeline (scrubbed with `scrub_fields`, max 8 KB).
        'body' => false,
        'redis_connection' => env('SEISMO_REDIS_CONNECTION'), // null = default Redis connection
        'buffer_max_items' => 50000,
        'batch_size' => 500,
        'headers_allowlist' => [
            'X-App-Version',
            'X-Platform',
        ],
        'ignore' => [
            // Route or path patterns to skip, e.g. '/up', '/health'.
        ],
    ],

    'commands' => [
        'enabled' => (bool) env('SEISMO_COMMANDS_ENABLED', true),
        'redis_connection' => env('SEISMO_REDIS_CONNECTION'), // null = default Redis connection
        'buffer_max_items' => 5000,
        'batch_size' => 100,
        'ignore' => [
            // Additional command patterns to skip (schedule:run, queue:*, horizon*, octane:*, seismo:* are always skipped).
        ],
    ],

    'jobs' => [
        'enabled' => (bool) env('SEISMO_JOBS_ENABLED', true),
        'redis_connection' => env('SEISMO_REDIS_CONNECTION'), // null = default Redis connection
        'buffer_max_items' => 50000,
        'batch_size' => 500,
        'ignore' => [
            // Job class patterns to skip (connection 'sync' is always skipped).
        ],
    ],
];
