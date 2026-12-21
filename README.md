# sochajakub/laravel-seismo

Lightweight, resilient Laravel client package for **Verti Seismo** (error tracking & application logs).

Built for **Laravel Octane (FrankenPHP)**, **Horizon**, **PHP-FPM**, and **Laravel Cloud**:
- Zero-impact HTTPS delivery (`app()->terminating()` for `HTTP`, immediate for `QUEUE` and `CLI`)
- Cache-backed circuit breaker + MySQL outbox fallback (`php artisan seismo:flush`)
- Octane & Horizon-safe breadcrumbs ring buffer (routes, SQL templates without bindings, outgoing HTTP without query strings, logs)
- Automatic recursive payload scrubbing and flexible per-project environment metadata
- Strict PHP 8.4+ typed readonly DTOs

## Requirements

- PHP `^8.4`
- Laravel `11.x`, `12.x`, or `13.x`

## Installation

```bash
composer require sochajakub/laravel-seismo
```

Publish the configuration file and the `seismo_outbox` migration:

```bash
php artisan vendor:publish --tag=seismo-config
php artisan vendor:publish --tag=seismo-migrations
php artisan migrate
```

## Configuration

Add the following variables to your `.env`:

```env
SEISMO_ENABLED=true
SEISMO_ENDPOINT=https://seismo.example.com
SEISMO_API_KEY=your-target-api-key
```

Optional environment variables:

```env
SEISMO_VERSION_FILE=.deploy/current-version
SEISMO_SERVER_TIMEZONE=UTC
SEISMO_CACHE_STORE=
SEISMO_OUTBOX_CONNECTION=
SEISMO_REDIS_CONNECTION=
SEISMO_TELEMETRY_BUFFER=redis
SEISMO_REQUESTS_ENABLED=true
SEISMO_COMMANDS_ENABLED=true
SEISMO_REDIS_COMMANDS=true
```

### Extended Diagnostics (Opt-In)

By default, Seismo strips SQL bindings, omits HTTP request headers, and reports only the top-level exception. For private Seismo instances where full diagnostics are desired, enable these options in `config/seismo.php`:

```php
'privacy' => [
    // Include bound SQL values in QueryException messages, THROW breadcrumbs,
    // and QUERY breadcrumbs (long values are truncated).
    'query_bindings' => false,
],

'request' => [
    // Include incoming HTTP request headers on exception events.
    'headers' => false,
    // Case-insensitive header names always replaced with [REDACTED].
    // Remaining headers are also scrubbed using `scrub_fields`.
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
    // Include the getPrevious() exception chain (class, message, code, file, line).
    'include_previous' => false,
    'max_previous_depth' => 5,
],
```

## Usage

### Reporting Exceptions

Call `Seismo::report($e)` inside your application's exception handler (`bootstrap/app.php` or `app/Exceptions/Handler.php`):

```php
use Verti\Seismo\Facades\Seismo;

$exceptions->reportable(function (Throwable $e): void {
    Seismo::report($e);
});
```

### Application Logs

Send structured application logs from anywhere in your codebase:

```php
use Verti\Seismo\Facades\Seismo;

Seismo::info('Matchmaking finished', [
    'pairs_matched' => 412,
    'unmatched' => 3,
]);

Seismo::warning('Slow upstream response detected', ['duration_ms' => 4200]);
Seismo::error('Failed to parse external webhook', ['provider' => 'acme']);
Seismo::critical('Payment provider unreachable', ['provider' => 'acme']);
```

Levels sent to Seismo: `INFO`, `WARN`, `ERROR`, `CRITICAL`, `ALERT` and `EMERGENCY`. `WARNING` is sent as `WARN`; `DEBUG`, `NOTICE` and any unknown level are sent as `INFO`. `Seismo::alert()`, `Seismo::emergency()` and the matching `Log::critical()` / `Log::alert()` / `Log::emergency()` calls on the `seismo` channel keep their own level.

> **Note:** `CRITICAL`, `ALERT` and `EMERGENCY` (package v2.1.0+) require a Seismo server that accepts these levels (deployed 2026-12-11). Older servers reject them with HTTP 400. Package versions before v2.1.0 send them as `ERROR`.

You can also configure a Laravel log channel using the `seismo` driver in `config/logging.php`:

```php
'seismo' => [
    'driver' => 'seismo',
    'level' => env('LOG_LEVEL', 'warning'),
],
```

> **Note:** Do not include the `seismo` channel in your default `stack` channel if you also call `Seismo::report($e)` in the exception handler — otherwise unhandled exceptions will be reported twice. Avoid setting the `seismo` channel to `info`/`debug` inside high-throughput queue loops, as each log entry is delivered synchronously in `QUEUE`/`CLI` mode.

### Flushing the Outbox

Schedule the `seismo:flush` command every minute (in `routes/console.php` or `app/Console/Kernel.php`):

```php
$schedule->command('seismo:flush')
    ->everyMinute()
    ->onOneServer()
    ->withoutOverlapping(5);
```

### Shipping Request & Fallback Command Telemetry

Requests are buffered per-host in Redis (`seismo:requests:{host}`) at the very end of Laravel's terminate phase, after the response has been sent. Run `seismo:ship-requests` on each host (via Supervisor or the scheduler):

```php
$schedule->command('seismo:ship-requests --max-seconds=55')
    ->everyMinute()
    ->withoutOverlapping();
```

Apps without Redis can buffer the same telemetry in the database instead: set `SEISMO_TELEMETRY_BUFFER=database`, publish the migrations again (`seismo_telemetry` table, created on `SEISMO_OUTBOX_CONNECTION`) and run `seismo:ship-requests` the same way. Each request then costs one `INSERT`, so keep Redis for high-traffic apps.

A `CACHE` span is labelled with the cache store and the key, e.g. `aws · duel:1`, so reads from different stores of one key stay apart. Calls that skip the cache events stay off the timeline: `Cache::lock()`, `add()` with a TTL on stores that implement it (Redis), and commands sent straight to a Redis connection.

Work done after the response (a middleware's `terminate()`, `app()->terminating()`, `dispatch(...)->afterResponse()`) is on the same timeline, under PHP-FPM and Octane alike. Its spans carry `"phase": "terminate"` and `terminate_ms` is the time from the response to the end of that work. `duration_ms` and `totals` cover only the time up to the response, and both phases share the limit of 1000 spans. If code in this phase throws or the process is killed, that request is not reported.

Both `requests` and `commands` telemetry are enabled by default when `SEISMO_ENABLED=true` and can be toggled independently via `SEISMO_REQUESTS_ENABLED=false` and `SEISMO_COMMANDS_ENABLED=false`.

### Request Bodies & Job Data (Opt-In)

Both are off by default. Enable them in `config/seismo.php`:

```php
'telemetry' => [
    'job_data' => true, // constructor arguments of queued jobs, as `meta` of JOB spans
],

'requests' => [
    'body' => true, // request body, as `request.payload`, sent together with the timeline
],
```

- Both go through `scrub_fields`, which matches field names only: a secret inside free text or under an unlisted name is sent as is.
- A body is cut to 8 KB and the data of one job to 2 KB, with `_truncated: true`. After 64 KB of job data in one request or command, further `JOB` spans carry only their label.
- The query string stays in `url`. Uploaded files are sent as their name and type, never their content.
- Eloquent models in jobs are reduced to their class and id. Jobs implementing `ShouldBeEncrypted` never send data.

### Timing Steps

Wrap a stage you want to see on the request or command timeline in `Seismo::step()`. It returns what the callback returns and closes the step in `finally`, so an exception or an early `return` never leaves it open:

```php
public function handle(Request $request, Closure $next): mixed
{
    $user = Seismo::step('MustBeLogged', fn () => $this->auth->user($request));

    return $next($request);
}
```

- Each call adds one `STEP` span from the step's start to its end, so it contains the queries, cache calls and HTTP calls made inside it. Steps stay out of `totals`.
- A step inside a step is labelled `Parent › Child`.
- Wrap only the work of the stage itself. In a middleware that means the code before `$next($request)`: wrapping `$next` puts the whole controller inside the step.
- Steps follow the same rules as other spans: none in queued jobs, none when request or command telemetry is off, at most 1000 spans per request and 5000 per command run.

> **Note:** `STEP` spans (package v2.4.0+) require a Seismo server that accepts them. Older servers reject the whole batch with HTTP 400, so deploy the server first.

## Redis commands outside the cache events

Laravel sends no cache event for `Cache::lock()`, `Cache::add()` with a TTL, `increment()`/`decrement()`, the Redis rate limiter or commands on a `Redis::connection()`. Each such command becomes a `REDIS` span labelled `<connection> · <command> <key>`; values are never sent.

- A command sent by a cache read, write or delete stays inside that operation's `CACHE` span.
- The time is added to `totals.cache_ms`; the hit, miss and write counters do not change.
- Connections in `telemetry.redis_commands.ignore_connections` (default `horizon`) are skipped.
- Turn it off with `SEISMO_REDIS_COMMANDS=false`.
- Not covered: commands inside `pipeline()` and `transaction()`, and a raw phpredis client taken with `->client()`.

> **Note:** `REDIS` spans (package v3.4.0+) require a Seismo server that accepts them. Older servers reject the whole batch with HTTP 400, so deploy the server first.

## Outgoing HTTP calls

`HTTP` spans and breadcrumbs cover:

- Laravel's `Http::` client,
- every `GuzzleHttp\Client` resolved from the container (constructor injection, `app(Client::class)`, `app(Client::class, ['config' => [...]])`),
- every `Google\Client` resolved from the container.

A client created with `new Client()` is invisible, because Guzzle has no global hook. Resolve it from the container, or add the middleware by hand where an SDK builds its own client, e.g. Firebase:

```php
use Verti\Seismo\Telemetry\GuzzleTelemetryMiddleware;

$factory->withHttpClientOptions(
    HttpClientOptions::default()->withGuzzleMiddleware(new GuzzleTelemetryMiddleware, GuzzleTelemetryMiddleware::NAME)
);
```

`totals.http_ms` is the time with at least one call in flight, so parallel calls are not added up. `totals.http_count` counts every call.

## Testing & Code Style

```bash
./vendor/bin/phpunit
./vendor/bin/pint
```

## License

MIT — see [LICENSE](LICENSE).
