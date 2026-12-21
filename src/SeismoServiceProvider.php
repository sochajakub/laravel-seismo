<?php

declare(strict_types=1);

namespace Verti\Seismo;

use BackedEnum;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use GuzzleHttp\ClientInterface;
use Illuminate\Cache\Events\CacheHit;
use Illuminate\Cache\Events\CacheMissed;
use Illuminate\Cache\Events\ForgettingKey;
use Illuminate\Cache\Events\KeyForgotten;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Cache\Events\RetrievingKey;
use Illuminate\Cache\Events\RetrievingManyKeys;
use Illuminate\Cache\Events\WritingKey;
use Illuminate\Cache\Events\WritingManyKeys;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Http\Kernel as HttpKernelContract;
use Illuminate\Contracts\Queue\Job as QueueJob;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Foundation\Http\Kernel as HttpKernel;
use Illuminate\Http\Client\Events\ConnectionFailed;
use Illuminate\Http\Client\Events\RequestSending;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Http\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\JobQueued;
use Illuminate\Queue\Events\JobReleasedAfterException;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\Queue;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;
use Monolog\Logger;
use Stringable;
use Symfony\Component\HttpFoundation\Response;
use Throwable;
use Verti\Seismo\Breadcrumbs\BreadcrumbBuffer;
use Verti\Seismo\Collectors\EnvironmentCollector;
use Verti\Seismo\Collectors\ExceptionCollector;
use Verti\Seismo\Collectors\JobDataCollector;
use Verti\Seismo\Collectors\PayloadBuilder;
use Verti\Seismo\Collectors\RequestCollector;
use Verti\Seismo\Console\FlushOutboxCommand;
use Verti\Seismo\Console\ShipRequestsCommand;
use Verti\Seismo\Context\ContextTracker;
use Verti\Seismo\Logging\SeismoLogHandler;
use Verti\Seismo\Outbox\OutboxRepository;
use Verti\Seismo\Support\Scrubber;
use Verti\Seismo\Telemetry\DatabaseTelemetryBuffer;
use Verti\Seismo\Telemetry\GuzzleTelemetryMiddleware;
use Verti\Seismo\Telemetry\HandledRequest;
use Verti\Seismo\Telemetry\OctaneWorkerState;
use Verti\Seismo\Telemetry\OutgoingHttp;
use Verti\Seismo\Telemetry\RedisCommandLabel;
use Verti\Seismo\Telemetry\RedisTelemetryBuffer;
use Verti\Seismo\Telemetry\TelemetryBuffer;
use Verti\Seismo\Telemetry\TelemetryBuilder;
use Verti\Seismo\Telemetry\TelemetryGate;
use Verti\Seismo\Telemetry\TelemetrySession;
use Verti\Seismo\Telemetry\TelemetryTracker;
use Verti\Seismo\Transport\CircuitBreaker;
use Verti\Seismo\Transport\SeismoHttpClient;

final class SeismoServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/seismo.php', 'seismo');

        $this->app->singleton(Scrubber::class);
        $this->app->singleton(EnvironmentCollector::class);
        $this->app->singleton(ExceptionCollector::class);
        $this->app->singleton(CircuitBreaker::class);
        $this->app->singleton(OutboxRepository::class);
        $this->app->singleton(SeismoHttpClient::class);
        $this->app->singleton(TelemetryBuilder::class);
        $this->app->singleton(TelemetryBuffer::class, static fn ($app): TelemetryBuffer => $app['config']->get('seismo.telemetry.buffer') === 'database'
            ? $app->make(DatabaseTelemetryBuffer::class)
            : $app->make(RedisTelemetryBuffer::class));

        // Request/job-scoped services ensure Octane's cloned $sandbox never shares mutable state.
        $this->app->scoped(ContextTracker::class);
        $this->app->scoped(TelemetryTracker::class, static function ($app): TelemetryTracker {
            // Outside Octane the tracker is resolved lazily on the first span; anchor it to LARAVEL_START
            // so span offsets match the request duration instead of clamping to 0.0 ms.
            $startedAt = defined('LARAVEL_START') && ! $app->runningUnitTests()
                ? (float) LARAVEL_START
                : null;

            return new TelemetryTracker($startedAt);
        });

        $this->app->scoped(BreadcrumbBuffer::class, function ($app): BreadcrumbBuffer {
            $maxItems = (int) $app['config']->get('seismo.breadcrumbs.max_items', 30);

            return new BreadcrumbBuffer($maxItems);
        });

        $this->app->scoped(RequestCollector::class);
        $this->app->scoped(PayloadBuilder::class);
        $this->app->scoped(SeismoClient::class);

        $this->registerGuzzleTelemetry();
    }

    public function boot(): void
    {
        $this->registerPublishing();
        $this->registerCommands();
        $this->registerLogDriver();
        $this->registerLifecycleListeners();
        $this->registerBreadcrumbListeners();
        $this->registerTelemetryListeners();
    }

    private function registerGuzzleTelemetry(): void
    {
        $this->app->afterResolving(ClientInterface::class, static function (ClientInterface $client): void {
            GuzzleTelemetryMiddleware::attachTo($client);
        });

        // The Google SDK builds its Guzzle client itself. Listen by class name so it stays an optional dependency.
        $this->app->afterResolving('Google\Client', static function (object $google): void {
            try {
                GuzzleTelemetryMiddleware::attachTo($google->getHttpClient());
            } catch (Throwable) {
                // Never interfere with the Google SDK.
            }
        });
    }

    private function registerPublishing(): void
    {
        if (! $this->app->runningInConsole()) {
            return;
        }

        $this->publishes([
            __DIR__.'/../config/seismo.php' => config_path('seismo.php'),
        ], 'seismo-config');

        $this->publishes([
            __DIR__.'/../database/migrations/2026_01_01_000000_create_seismo_outbox_table.php' => database_path('migrations/2026_01_01_000000_create_seismo_outbox_table.php'),
            __DIR__.'/../database/migrations/2026_12_11_000000_create_seismo_telemetry_table.php' => database_path('migrations/2026_12_11_000000_create_seismo_telemetry_table.php'),
        ], 'seismo-migrations');
    }

    private function registerCommands(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([
                FlushOutboxCommand::class,
                ShipRequestsCommand::class,
            ]);
        }
    }

    private function registerLogDriver(): void
    {
        Log::extend('seismo', function ($app, array $config): Logger {
            $handler = new SeismoLogHandler(
                fallbackClient: $app->make(SeismoClient::class),
                level: $config['level'] ?? 'info',
            );

            return new Logger('seismo', [$handler]);
        });
    }

    private function registerLifecycleListeners(): void
    {
        /** @var Dispatcher $events */
        $events = $this->app->make(Dispatcher::class);

        // Listen by class name so laravel/octane stays an optional dependency.
        // Always resolve from Container::getInstance() so Octane's cloned $sandbox is targeted.
        $events->listen('Laravel\Octane\Events\RequestReceived', function (): void {
            // Snapshot worker baseline before resetting peak or allocating request-scoped services.
            OctaneWorkerState::onRequestReceived();
            memory_reset_peak_usage();
            $container = Container::getInstance();
            $container->make(BreadcrumbBuffer::class)->reset();
            $container->make(ContextTracker::class)->enterHttpRequest();
            $container->make(TelemetryTracker::class)->resetRequest(microtime(true), explicit: true);
        });

        $events->listen('Laravel\Octane\Events\RequestTerminated', function (): void {
            $this->finishHandledRequests();
            OctaneWorkerState::clearCurrent();
            $container = Container::getInstance();
            $container->make(BreadcrumbBuffer::class)->reset();
            $container->make(ContextTracker::class)->leaveHttpRequest();
            $container->make(TelemetryTracker::class)->resetRequest(microtime(true), explicit: false);
        });

        $events->listen(JobProcessing::class, function (JobProcessing $event): void {
            if ($event->connectionName === 'sync') {
                return;
            }

            $container = Container::getInstance();
            $container->make(BreadcrumbBuffer::class)->reset();
            $container->make(ContextTracker::class)->enterQueueJob();
        });

        $events->listen(JobProcessed::class, function (JobProcessed $event): void {
            if ($event->connectionName === 'sync') {
                return;
            }

            $container = Container::getInstance();
            $container->make(BreadcrumbBuffer::class)->reset();
            $container->make(ContextTracker::class)->leaveQueueJob();
        });

        // Do NOT reset on JobFailed: Laravel dispatches JobFailed inside Job::fail()
        // before Worker::runJob() calls Handler::report($e). Reset on Looping instead.
        $events->listen(Looping::class, function (): void {
            $container = Container::getInstance();
            $container->make(BreadcrumbBuffer::class)->reset();
            $container->make(ContextTracker::class)->leaveQueueJob();
            $container->make(TelemetryTracker::class)->clearJobs();
        });
    }

    private function registerBreadcrumbListeners(): void
    {
        /** @var Dispatcher $events */
        $events = $this->app->make(Dispatcher::class);

        $events->listen(RouteMatched::class, function (RouteMatched $event): void {
            $container = Container::getInstance();
            $tracker = $container->make(ContextTracker::class);

            if (! $tracker->isInQueueJob()) {
                $tracker->enterHttpRequest();
            }

            if (! (bool) $container->make('config')->get('seismo.breadcrumbs.enabled', true)) {
                return;
            }

            $method = strtoupper($event->request->method());
            $routeUri = $event->route->uri();
            $path = '/'.ltrim($routeUri !== '' ? $routeUri : $event->request->path(), '/');

            $container->make(BreadcrumbBuffer::class)->record('ROUTE', sprintf('%s %s', $method, $path));
        });

        DB::listen(function (QueryExecuted $query): void {
            try {
                $container = Container::getInstance();
                $config = $container->make('config');
                $outboxTable = (string) $config->get('seismo.outbox.table', 'seismo_outbox');
                $telemetryTable = (string) $config->get('seismo.telemetry.table', 'seismo_telemetry');

                if (($outboxTable !== '' && str_contains($query->sql, $outboxTable))
                    || ($telemetryTable !== '' && str_contains($query->sql, $telemetryTable))) {
                    return;
                }

                if ($this->shouldRecordTelemetry($container)) {
                    $container->make(TelemetryTracker::class)->activeSession()->recordQuery($query->sql, (float) $query->time);
                }

                if (! (bool) $config->get('seismo.breadcrumbs.enabled', true) || ! (bool) $config->get('seismo.breadcrumbs.queries', true)) {
                    return;
                }

                $app = $container instanceof Application ? $container : $this->app;
                $source = $container->make(ContextTracker::class)->detectSource($app);

                if ($source === 'CLI' && ! (bool) $config->get('seismo.breadcrumbs.queries_in_cli', false)) {
                    return;
                }

                $sql = (bool) $config->get('seismo.privacy.query_bindings', false) && $query->bindings !== []
                    ? $this->formatQuerySql($query->sql, $query->bindings, $container->make(Scrubber::class))
                    : $query->sql;

                $container->make(BreadcrumbBuffer::class)->record('QUERY', $sql, $query->time);
            } catch (Throwable) {
                // Never interfere with database queries.
            }
        });

        $events->listen(RequestSending::class, function (RequestSending $event): void {
            try {
                $container = Container::getInstance();

                if (OutgoingHttp::isSeismoEndpoint($container, $event->request->url())) {
                    return;
                }

                if ($this->shouldRecordTelemetry($container)) {
                    $container->make(TelemetryTracker::class)->activeSession()->startHttp(spl_object_id($event->request));
                }
            } catch (Throwable) {
                // Never interfere with outgoing HTTP calls.
            }
        });

        $events->listen(ResponseReceived::class, function (ResponseReceived $event): void {
            $this->finishHttpCall($event->request, $event->response->status());
        });

        $events->listen(ConnectionFailed::class, function (ConnectionFailed $event): void {
            $this->finishHttpCall($event->request, null);
        });

        $events->listen(MessageLogged::class, function (MessageLogged $event): void {
            try {
                $container = Container::getInstance();

                if ($container->make(SeismoClient::class)->isLoggingInternal()) {
                    return;
                }

                $config = $container->make('config');
                $message = $container->make(Scrubber::class)->truncateString($event->message, 256);
                $formatted = sprintf('[%s] %s', strtoupper($event->level), $message);

                if ($this->shouldRecordTelemetry($container)) {
                    $container->make(TelemetryTracker::class)->activeSession()->recordLog($formatted);
                }

                if (! (bool) $config->get('seismo.breadcrumbs.enabled', true) || ! (bool) $config->get('seismo.breadcrumbs.logs', true)) {
                    return;
                }

                $container->make(BreadcrumbBuffer::class)->record('LOG', $formatted);
            } catch (Throwable) {
                // Never interfere with logging.
            }
        });
    }

    private function registerTelemetryListeners(): void
    {
        /** @var Dispatcher $events */
        $events = $this->app->make(Dispatcher::class);

        $events->listen(RequestHandled::class, function (RequestHandled $event): void {
            try {
                $container = Container::getInstance();
                $tracker = $container->make(TelemetryTracker::class);
                $session = $tracker->requestSession();
                $explicitStart = $tracker->hasExplicitRequestStart();
                $endedAt = microtime(true);
                $tracker->startAfterResponse($endedAt, $session->eventId);

                if (! $event->request instanceof Request || ! $event->response instanceof Response) {
                    return;
                }

                $config = $container->make(SeismoClient::class)->config();

                if (! $config->isRequestsConfigured()) {
                    return;
                }

                $targetApp = $container instanceof Application ? $container : $this->app;
                $startedAt = $explicitStart
                    ? $session->startedAt
                    : (defined('LARAVEL_START') && ! $targetApp->runningUnitTests()
                        ? (float) LARAVEL_START
                        : $session->startedAt);

                $tracker->addHandledRequest(new HandledRequest(
                    request: $event->request,
                    response: $event->response,
                    session: $session,
                    config: $config,
                    durationMs: max(0.0, ($endedAt - $startedAt) * 1000.0),
                    respondedAt: CarbonImmutable::now('UTC'),
                    worker: OctaneWorkerState::current(),
                ));
            } catch (Throwable) {
                // Never interfere with HTTP responses.
            }
        });

        // The kernel runs these handlers last. A terminating() callback would miss the ones registered after it,
        // e.g. by a middleware's terminate(). The threshold is never reached from below, so the handler always runs.
        $this->callAfterResolving(HttpKernelContract::class, function (object $kernel): void {
            if ($kernel instanceof HttpKernel) {
                $kernel->whenRequestLifecycleIsLongerThan(PHP_INT_MIN, $this->finishHandledRequests(...));
            }
        });

        $events->listen(CommandStarting::class, function (CommandStarting $event): void {
            try {
                $container = Container::getInstance();
                $config = $container->make(SeismoClient::class)->config();
                $builder = $container->make(TelemetryBuilder::class);
                $ignored = ! $config->isCommandsConfigured() || $builder->shouldIgnoreCommand($event->command, $config);

                $container->make(TelemetryTracker::class)->pushCommand(
                    command: $event->command,
                    line: trim((string) $event->input),
                    ignored: $ignored,
                    startedAt: microtime(true),
                );
            } catch (Throwable) {
                // Never interfere with Artisan commands.
            }
        });

        $events->listen(CommandFinished::class, function (CommandFinished $event): void {
            try {
                $container = Container::getInstance();
                $session = $container->make(TelemetryTracker::class)->popCommand();

                if (! $session instanceof TelemetrySession || $session->ignored) {
                    return;
                }

                $client = $container->make(SeismoClient::class);
                $config = $client->config();

                if (! $config->isCommandsConfigured()) {
                    return;
                }

                $durationMs = max(0.0, (microtime(true) - $session->startedAt) * 1000.0);
                $builder = $container->make(TelemetryBuilder::class);
                $payload = $builder->buildCommandEvent(
                    command: $event->command,
                    line: $session->line ?? $event->command,
                    exitCode: $event->exitCode,
                    session: $session,
                    config: $config,
                    durationMs: $durationMs,
                );

                $json = $payload->toJson();
                $circuitBreaker = $container->make(CircuitBreaker::class);
                $buffer = $container->make(TelemetryBuffer::class);

                if ($circuitBreaker->isOpen($config)) {
                    $buffer->push(
                        RedisTelemetryBuffer::commandsKey(),
                        $json,
                        $config->commandsBufferMaxItems,
                        $config->commandsRedisConnection,
                    );

                    return;
                }

                $result = $container->make(SeismoHttpClient::class)->sendCommandsBatch([$json], $config, $config->timeout);

                if ($result->isSuccess()) {
                    $circuitBreaker->recordSuccess($config);

                    return;
                }

                if ($result->isRetryable()) {
                    $circuitBreaker->recordFailure($config);
                    $buffer->push(
                        RedisTelemetryBuffer::commandsKey(),
                        $json,
                        $config->commandsBufferMaxItems,
                        $config->commandsRedisConnection,
                    );

                    return;
                }

                $client->logInternalWarning(sprintf(
                    'Seismo rejected command event %s permanently (HTTP %s): %s',
                    $payload->eventId,
                    $result->httpStatus ?? 'unknown',
                    $result->error ?? 'permanent failure',
                ));
            } catch (Throwable $e) {
                try {
                    Container::getInstance()->make(SeismoClient::class)
                        ->logInternalWarning('Failed to report command event to Seismo: '.$e->getMessage());
                } catch (Throwable) {
                    // Never interfere with Artisan command exit.
                }
            }
        });

        $events->listen(RetrievingKey::class, function (RetrievingKey $event): void {
            $this->handleCacheTelemetry(fn (TelemetrySession $session) => $session->startCacheOperation('get', $event->key, $event->storeName), $event->key);
        });

        $events->listen(CacheHit::class, function (CacheHit $event): void {
            $this->handleCacheTelemetry(fn (TelemetrySession $session) => $session->finishCacheOperation('get', 'hit', $event->key, $event->storeName), $event->key);
        });

        $events->listen(CacheMissed::class, function (CacheMissed $event): void {
            $this->handleCacheTelemetry(fn (TelemetrySession $session) => $session->finishCacheOperation('get', 'miss', $event->key, $event->storeName), $event->key);
        });

        $events->listen(WritingKey::class, function (WritingKey $event): void {
            $this->handleCacheTelemetry(fn (TelemetrySession $session) => $session->startCacheOperation('write', $event->key, $event->storeName), $event->key);
        });

        $events->listen(KeyWritten::class, function (KeyWritten $event): void {
            $this->handleCacheTelemetry(fn (TelemetrySession $session) => $session->finishCacheOperation('write', 'write', $event->key, $event->storeName), $event->key);
        });

        $events->listen(ForgettingKey::class, function (ForgettingKey $event): void {
            $this->handleCacheTelemetry(fn (TelemetrySession $session) => $session->startCacheOperation('delete', $event->key, $event->storeName), $event->key);
        });

        $events->listen(KeyForgotten::class, function (KeyForgotten $event): void {
            $this->handleCacheTelemetry(fn (TelemetrySession $session) => $session->finishCacheOperation('delete', 'delete', $event->key, $event->storeName), $event->key);
        });

        $events->listen([RetrievingManyKeys::class, WritingManyKeys::class], function (): void {
            $this->handleCacheTelemetry(fn (TelemetrySession $session) => $session->startCacheBatch(), '');
        });

        $this->registerRedisCommandTelemetry($events);

        $events->listen(JobQueued::class, function (JobQueued $event): void {
            try {
                $container = Container::getInstance();

                if (! $this->shouldRecordTelemetry($container)) {
                    return;
                }

                $label = $this->formatJobLabel($event);
                $session = $container->make(TelemetryTracker::class)->activeSession();
                $session->recordJobQueued($label, $this->collectJobData($event, $session, $container));
            } catch (Throwable) {
                // Never interfere with job dispatching.
            }
        });

        // Listen by class name so illuminate/mail stays an optional dependency.
        $events->listen('Illuminate\Mail\Events\MessageSending', function (object $event): void {
            try {
                $container = Container::getInstance();

                if (! $this->shouldRecordTelemetry($container) || ! isset($event->message) || ! is_object($event->message)) {
                    return;
                }

                $container->make(TelemetryTracker::class)->activeSession()->startMail(spl_object_id($event->message));
            } catch (Throwable) {
                // Never interfere with mail sending.
            }
        });

        $events->listen('Illuminate\Mail\Events\MessageSent', function (object $event): void {
            try {
                $container = Container::getInstance();

                if (! $this->shouldRecordTelemetry($container)) {
                    return;
                }

                $objectId = isset($event->message) && is_object($event->message) ? spl_object_id($event->message) : 0;
                $label = 'Mail';

                if (isset($event->data) && is_array($event->data) && is_string($event->data['__laravel_mailable'] ?? null) && $event->data['__laravel_mailable'] !== '') {
                    $label = $event->data['__laravel_mailable'];
                } elseif (isset($event->message) && is_object($event->message) && method_exists($event->message, 'getSubject')) {
                    $subject = $event->message->getSubject();

                    if (is_string($subject) && trim($subject) !== '') {
                        $label = trim($subject);
                    }
                }

                $container->make(TelemetryTracker::class)->activeSession()->finishMail($objectId, $label);
            } catch (Throwable) {
                // Never interfere with mail sending.
            }
        });

        $this->registerQueueJobTelemetry($events);
    }

    /**
     * Locks, add(), increment() and the Redis rate limiter never reach the cache events above.
     * Event and manager are named by string, so illuminate/redis stays an optional dependency.
     */
    private function registerRedisCommandTelemetry(Dispatcher $events): void
    {
        $config = $this->app->make('config');

        if (! (bool) $config->get('seismo.telemetry.redis_commands.enabled', false)) {
            return;
        }

        $ignored = array_fill_keys(array_filter(
            (array) $config->get('seismo.telemetry.redis_commands.ignore_connections', ['horizon']),
            is_string(...),
        ), true);

        $this->callAfterResolving('redis', static function (object $redis) use ($events): void {
            if (! method_exists($redis, 'enableEvents') || ! method_exists($redis, 'connections')) {
                return;
            }

            $redis->enableEvents();

            // Connections opened before this point were configured without a dispatcher.
            foreach ($redis->connections() ?? [] as $connection) {
                $connection->setEventDispatcher($events);
            }
        });

        $events->listen('Illuminate\Redis\Events\CommandExecuted', function (object $event) use ($ignored): void {
            try {
                $connection = (string) ($event->connectionName ?? '');

                if (isset($ignored[$connection])) {
                    return;
                }

                $label = RedisCommandLabel::make($connection, (string) $event->command, (array) $event->parameters);

                if (str_contains($label, 'seismo:')) {
                    return;
                }

                $container = Container::getInstance();

                if (! $this->shouldRecordTelemetry($container)) {
                    return;
                }

                $container->make(TelemetryTracker::class)->activeSession()->recordRedisCommand($label, (float) ($event->time ?? 0.0));
            } catch (Throwable) {
                // Never interfere with Redis commands.
            }
        });
    }

    private function registerQueueJobTelemetry(Dispatcher $events): void
    {
        Queue::createPayloadUsing(static function (?string $connection, ?string $queue, array $payload): array {
            if ($connection === 'sync' || isset($payload['seismo'])) {
                return [];
            }

            try {
                $container = Container::getInstance();

                if (! $container->bound(SeismoClient::class)) {
                    return [];
                }

                $config = $container->make(SeismoClient::class)->config();

                if (! $config->isJobsConfigured()) {
                    return [];
                }

                $meta = ['queued_at' => microtime(true)];
                $app = $container instanceof Application ? $container : null;

                if ($app !== null && TelemetryGate::allows($container, $app)) {
                    $session = $container->make(TelemetryTracker::class)->activeSession();

                    if (! $session->ignored) {
                        $meta['trace_id'] = $session->eventId;
                        $meta['parent_type'] = $session->kind;
                    }
                }

                return ['seismo' => $meta];
            } catch (Throwable) {
                return [];
            }
        });

        $events->listen(JobProcessing::class, function (JobProcessing $event): void {
            if ($event->connectionName === 'sync') {
                return;
            }

            try {
                $container = Container::getInstance();
                $config = $container->make(SeismoClient::class)->config();

                if (! $config->isJobsConfigured()) {
                    return;
                }

                $now = microtime(true);
                $builder = $container->make(TelemetryBuilder::class);
                $ignored = $builder->shouldIgnoreJob($event->job->resolveName(), $config);

                $traceId = null;
                $parentType = null;
                $queueWaitMs = null;

                $payload = $event->job->payload();
                $seismo = is_array($payload['seismo'] ?? null) ? $payload['seismo'] : [];

                if (is_string($seismo['trace_id'] ?? null) && $seismo['trace_id'] !== '') {
                    $traceId = $seismo['trace_id'];
                }

                if (is_string($seismo['parent_type'] ?? null) && $seismo['parent_type'] !== '') {
                    $parentType = $seismo['parent_type'];
                }

                if (is_int($seismo['queued_at'] ?? null) || is_float($seismo['queued_at'] ?? null)) {
                    $queueWaitMs = max(0.0, ($now - (float) $seismo['queued_at']) * 1000.0);
                }

                if (! $ignored) {
                    // Horizon workers are long-lived, so reset peak memory at the start of every job.
                    memory_reset_peak_usage();
                }

                $container->make(TelemetryTracker::class)->pushJob(
                    ignored: $ignored,
                    startedAt: $now,
                    traceId: $traceId,
                    parentType: $parentType,
                    queueWaitMs: $queueWaitMs,
                );
            } catch (Throwable) {
                // Never interfere with queue workers.
            }
        });

        $events->listen(JobProcessed::class, function (JobProcessed $event): void {
            if ($event->connectionName === 'sync') {
                return;
            }

            $status = $event->job->isReleased() ? 'released' : 'processed';
            $this->finishJobTelemetry($event->job, $event->connectionName, $status);
        });

        $events->listen(JobFailed::class, function (JobFailed $event): void {
            if ($event->connectionName === 'sync') {
                return;
            }

            $this->finishJobTelemetry($event->job, $event->connectionName, 'failed');
        });

        if (class_exists(JobReleasedAfterException::class)) {
            $events->listen(JobReleasedAfterException::class, function (JobReleasedAfterException $event): void {
                if ($event->connectionName === 'sync') {
                    return;
                }

                $this->finishJobTelemetry($event->job, $event->connectionName, 'released');
            });
        }
    }

    private function finishJobTelemetry(QueueJob $job, string $connectionName, string $status): void
    {
        try {
            $container = Container::getInstance();
            $session = $container->make(TelemetryTracker::class)->popJob();

            if (! $session instanceof TelemetrySession || $session->ignored) {
                return;
            }

            $config = $container->make(SeismoClient::class)->config();

            if (! $config->isJobsConfigured()) {
                return;
            }

            $durationMs = max(0.0, (microtime(true) - $session->startedAt) * 1000.0);
            $payload = $container->make(TelemetryBuilder::class)->buildJobEvent(
                jobClass: $job->resolveName(),
                queue: (string) ($job->getQueue() ?? 'default'),
                connection: $connectionName,
                attempts: $job->attempts(),
                status: $status,
                session: $session,
                config: $config,
                durationMs: $durationMs,
                queueWaitMs: $session->queueWaitMs,
                traceId: $session->traceId,
                parentType: $session->parentType,
            );

            $container->make(TelemetryBuffer::class)->push(
                RedisTelemetryBuffer::jobsKey(),
                $payload->toJson(),
                $config->jobsBufferMaxItems,
                $config->jobsRedisConnection,
            );
        } catch (Throwable) {
            // Never interfere with queue workers.
        }
    }

    /**
     * Sends the handled requests to the buffer. Only the last one owns the terminate phase: the ones before it
     * were handled inside it.
     */
    private function finishHandledRequests(): void
    {
        try {
            $finishedAt = microtime(true);
            $container = Container::getInstance();
            $tracker = $container->make(TelemetryTracker::class);
            $handledRequests = $tracker->takeHandledRequests();

            if ($handledRequests === []) {
                return;
            }

            $afterResponse = $tracker->requestSession();
            $tracker->resetRequest($finishedAt, explicit: false);
            $last = array_key_last($handledRequests);
            $handledRequests[$last]->session->appendTerminatePhase($afterResponse, $handledRequests[$last]->durationMs);
        } catch (Throwable) {
            // Never break the end of a request.
            return;
        }

        foreach ($handledRequests as $index => $handled) {
            try {
                $payload = $container->make(TelemetryBuilder::class)->buildRequestEvent(
                    $handled->request,
                    $handled->response,
                    $handled->session,
                    $handled->config,
                    $handled->durationMs,
                    respondedAt: $handled->respondedAt,
                    terminateMs: $index === $last ? ($finishedAt - $afterResponse->startedAt) * 1000.0 : null,
                    worker: $handled->worker,
                );

                if ($payload === null) {
                    continue;
                }

                $container->make(TelemetryBuffer::class)->push(
                    RedisTelemetryBuffer::requestsKey(),
                    $payload->toJson(),
                    $handled->config->requestsBufferMaxItems,
                    $handled->config->requestsRedisConnection,
                );
            } catch (Throwable) {
                // Never break the end of a request.
            }
        }
    }

    /**
     * @param  callable(TelemetrySession): void  $callback
     */
    private function handleCacheTelemetry(callable $callback, string $key): void
    {
        try {
            if (str_contains($key, 'seismo:')) {
                return;
            }

            $container = Container::getInstance();

            if (! $this->shouldRecordTelemetry($container)) {
                return;
            }

            $callback($container->make(TelemetryTracker::class)->activeSession());
        } catch (Throwable) {
            // Never interfere with cache operations.
        }
    }

    private function shouldRecordTelemetry(Container $container): bool
    {
        return TelemetryGate::allows($container, $this->app);
    }

    /**
     * @return array<string, mixed>
     */
    private function collectJobData(JobQueued $event, TelemetrySession $session, Container $container): array
    {
        if (! is_object($event->job) || ! $session->acceptsJobData()) {
            return [];
        }

        try {
            $config = $container->make(SeismoClient::class)->config();

            return $config->jobData ? $container->make(JobDataCollector::class)->collect($event->job, $config) : [];
        } catch (Throwable) {
            // The span itself still has to be recorded.
            return [];
        }
    }

    private function formatJobLabel(JobQueued $event): string
    {
        $jobName = 'Closure';

        if (is_object($event->job)) {
            $jobName = $event->job::class;
        } elseif (is_string($event->job) && $event->job !== '') {
            $jobName = $event->job;
        }

        if ($jobName === 'Closure') {
            try {
                $payload = $event->payload();

                if (is_string($payload['displayName'] ?? null) && $payload['displayName'] !== '') {
                    $jobName = $payload['displayName'];
                }
            } catch (Throwable) {
                // Keep Closure label.
            }
        }

        if (is_int($event->delay) && $event->delay > 0) {
            return sprintf('%s (delay %ds)', $jobName, $event->delay);
        }

        return $jobName;
    }

    private function finishHttpCall(HttpClientRequest $request, ?int $status): void
    {
        try {
            $container = Container::getInstance();
            $url = $request->url();

            if (OutgoingHttp::isSeismoEndpoint($container, $url)) {
                return;
            }

            if ($this->shouldRecordTelemetry($container)) {
                $container->make(TelemetryTracker::class)->activeSession()->finishHttp(
                    spl_object_id($request),
                    TelemetryTracker::formatHttpLabel($request->method(), $url),
                    $status,
                );
            }

            OutgoingHttp::recordBreadcrumb($container, $request->method(), $url, $status);
        } catch (Throwable) {
            // Never interfere with outgoing HTTP calls.
        }
    }

    /**
     * @param  array<int|string, mixed>  $bindings
     */
    private function formatQuerySql(string $sql, array $bindings, Scrubber $scrubber): string
    {
        if (array_is_list($bindings)) {
            $index = 0;
            $interpolated = preg_replace_callback(
                '/\?/',
                function () use ($bindings, &$index, $scrubber): string {
                    if (! array_key_exists($index, $bindings)) {
                        return '?';
                    }

                    return $this->formatBindingValue($bindings[$index++], $scrubber);
                },
                $sql,
            );

            return is_string($interpolated) ? $interpolated : $sql;
        }

        $named = [];

        foreach ($bindings as $key => $value) {
            $name = str_starts_with((string) $key, ':') ? (string) $key : ':'.$key;
            $named[$name] = $value;
        }

        uksort($named, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        $pattern = '/('.implode('|', array_map(
            static fn (string $name): string => preg_quote($name, '/'),
            array_keys($named),
        )).')\b/';

        $interpolated = preg_replace_callback(
            $pattern,
            fn (array $matches): string => $this->formatBindingValue($named[$matches[1]], $scrubber),
            $sql,
        );

        return is_string($interpolated) ? $interpolated : $sql;
    }

    private function formatBindingValue(mixed $value, Scrubber $scrubber): string
    {
        if ($value instanceof BackedEnum) {
            $value = $value->value;
        }

        if ($value === null) {
            return 'NULL';
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        if ($value instanceof DateTimeInterface) {
            return "'".$value->format('Y-m-d H:i:s')."'";
        }

        if (is_string($value) || $value instanceof Stringable) {
            $truncated = $scrubber->truncateString((string) $value, 256);

            return "'".str_replace("'", "''", $truncated)."'";
        }

        return '[UNSERIALIZABLE]';
    }
}
