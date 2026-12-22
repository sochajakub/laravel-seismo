# sochajakub/laravel-seismo

Lightweight, resilient Laravel client package for **Verti Seismo** (error tracking, application logs, and request, command & queued job telemetry).

Built for **Laravel Octane (FrankenPHP)**, **Horizon**, **PHP-FPM**, and **Laravel Cloud**:
- Zero-impact HTTPS delivery (`app()->terminating()` for `HTTP`, immediate for `QUEUE` and `CLI`)
- Cache-backed circuit breaker + database outbox fallback (`php artisan seismo:flush`)
- Octane & Horizon-safe breadcrumbs ring buffer (routes, SQL templates without bindings, outgoing HTTP without query strings, logs)
- Timelines of requests, Artisan commands and queued jobs, buffered in Redis or the database (`php artisan seismo:ship-requests`)
- Automatic recursive payload scrubbing and flexible per-project environment metadata
- Strict PHP 8.4+ typed readonly DTOs

## Requirements

- PHP `^8.4`
- Laravel `11.x`, `12.x`, or `13.x`

## Installation

```bash
composer require sochajakub/laravel-seismo
```

Publish the configuration file and the migrations (`seismo_outbox` and `seismo_telemetry`):

```bash
php artisan vendor:publish --tag=seismo-config
php artisan vendor:publish --tag=seismo-migrations
php artisan migrate
```

Then set up the two background commands: [`seismo:flush`](#flushing-the-outbox) in the scheduler and [`seismo:ship-requests`](#shipping-telemetry) under Supervisor. Without the second one, request and job telemetry never leaves the buffer.

After upgrading the package, compare your published `config/seismo.php` with the one in the package. A section you have published replaces the package's whole section, so an option added to it later, and its environment variable, has no effect until you copy it.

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
SEISMO_JOBS_ENABLED=true
SEISMO_TIMELINE_SAMPLE_RATE=1.0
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

### Breadcrumbs

Routes, queries, outgoing HTTP calls and logs are recorded automatically and sent with each event (queries outside HTTP and queue only with `breadcrumbs.queries_in_cli`). Add your own with `Seismo::addBreadcrumb('LOG', 'Payment started')`.

### Flushing the Outbox

Schedule the `seismo:flush` command every minute (in `routes/console.php` or `app/Console/Kernel.php`):

```php
$schedule->command('seismo:flush')
    ->everyMinute()
    ->onOneServer()
    ->withoutOverlapping(5);
```

### Shipping Telemetry

| Telemetry | Delivery | Redis key |
|---|---|---|
| Requests | always through the buffer, written at the end of the terminate phase, after the response | `seismo:requests:{host}` |
| Queued jobs | always through the buffer, written when the job ends | `seismo:jobs:{host}` |
| Artisan commands | sent directly when the command ends; the buffer is only a fallback for when Seismo is unavailable | `seismo:commands:{host}` |

`seismo:ship-requests` sends all three buffers. Each host has its own, so run the command on every host that serves requests, runs queue workers or runs commands.

On your own servers, keep it running under Supervisor. It ships continuously and needs no lock:

```ini
[program:seismo-shipper]
process_name=%(program_name)s
command=php /path/to/app/artisan seismo:ship-requests
autostart=true
autorestart=true
stopasgroup=true
killasgroup=true
user=www-data
redirect_stderr=true
stdout_logfile=/var/log/supervisor/seismo-shipper.log
stopwaitsecs=30
```

Restart it on every deploy (`supervisorctl restart seismo-shipper`), because a running process keeps the old code and config. Install it only where Seismo is enabled and configured: otherwise the command exits at once, and Supervisor keeps restarting it or marks it `FATAL`.

Where you cannot run a permanent process (e.g. shared hosting), use the scheduler instead:

```php
$schedule->command('seismo:ship-requests --max-seconds=55')
    ->everyMinute()
    ->runInBackground()
    ->withoutOverlapping(2)
    ->createMutexNameUsing(fn () => 'seismo-ship-requests-'.gethostname());
```

Keep the host in the mutex name when servers share one cache: with the default name only one host ships per minute and the buffers of the others fill up. The 2-minute expiry keeps a killed process from blocking shipping for the default 24 hours.

Apps without Redis can buffer the same telemetry in the database instead: set `SEISMO_TELEMETRY_BUFFER=database` and run `seismo:ship-requests` the same way. The `seismo_telemetry` table is created on `SEISMO_OUTBOX_CONNECTION`; if you installed the package before it existed, publish the migrations again. Each request and job then costs at least one `INSERT`, so keep Redis for high-traffic apps.

### Request, Command & Job Timelines

All three are enabled by default when `SEISMO_ENABLED=true`. Turn them off separately with `SEISMO_REQUESTS_ENABLED=false`, `SEISMO_COMMANDS_ENABLED=false` and `SEISMO_JOBS_ENABLED=false`. Skip single routes, commands or job classes with the `ignore` patterns in the matching section of `config/seismo.php`. `schedule:run`, `schedule:work`, `queue:*`, `horizon*`, `octane:*` and `seismo:*` commands are always skipped.

A timeline holds `QUERY`, `CACHE`, `REDIS`, `HTTP`, `JOB`, `MAIL`, `LOG` and `STEP` spans: at most 1000 per request and 5000 per command or job.

**Sampling.** `SEISMO_TIMELINE_SAMPLE_RATE` (default `1.0`) is the share of requests sent with their timeline. The others are sent without spans, request and response details, environment and context. A request with a 5xx status, at least 1000 ms, at least 50 queries or at least 500 ms of outgoing HTTP always keeps its timeline. Commands and jobs are not sampled.

**Queued jobs** (package v3.0.0+, needs a Seismo server with `/api/v1/jobs`). Each attempt is one event with its status (`processed`, `released` or `failed`), queue, attempt number, duration and time spent waiting in the queue. A job dispatched from a tracked request, command or job carries its `trace_id`, so Seismo can link the two. Jobs on the `sync` connection are not reported separately; their spans stay on the timeline of the caller.

**Error responses.** A 4xx or 5xx response sent with its timeline includes its body, cut to 8 KB. JSON goes through `scrub_fields`; any other body is sent as is. Streamed and file responses are left out.

**Octane.** Each request also carries its worker's id, request count, uptime and memory before the request, which helps to find memory leaks.

A `CACHE` span is labelled with the cache store and the key, e.g. `aws · duel:1`, so reads from different stores of one key stay apart. Calls that skip the cache events are recorded as [`REDIS` spans](#redis-commands-outside-the-cache-events).

Work done after the response (a middleware's `terminate()`, `app()->terminating()`, `dispatch(...)->afterResponse()`) is on the same timeline, under PHP-FPM and Octane alike. Its spans carry `"phase": "terminate"` and `terminate_ms` is the time from the response to the end of that work. `duration_ms` and `totals` cover only the time up to the response, and both phases share the limit of 1000 spans. If code in this phase throws or the process is killed, that request is not reported.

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
- A body is cut to 8 KB and the data of one job to 2 KB, with `_truncated: true`. After 64 KB of job data in one request, command or job, further `JOB` spans carry only their label.
- The query string stays in `url`. Uploaded files are sent as their name and type, never their content.
- Eloquent models in jobs are reduced to their class and id. Jobs implementing `ShouldBeEncrypted` never send data.

### Adding Context

Attach your own data to the current request, command or job, e.g. the summary of a command run:

```php
Seismo::addContext(['processed' => 120, 'skipped' => 3]);
```

Later calls add to the earlier ones and overwrite repeated keys. The data goes through `scrub_fields`. For requests it is sent only together with the timeline. This is separate from the `$context` argument of `Seismo::report()` and of the log methods.

### Timing Steps

Wrap a stage you want to see on the request, command or job timeline in `Seismo::step()`. It returns what the callback returns and closes the step in `finally`, so an exception or an early `return` never leaves it open:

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
- Steps follow the same rules as other spans: none when telemetry of that kind is off or the run is ignored, and the same span limits.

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
