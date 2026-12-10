<?php

declare(strict_types=1);

namespace Verti\Seismo;

use BackedEnum;
use DateTimeInterface;
use Illuminate\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Client\Events\ConnectionFailed;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\Looping;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;
use Monolog\Logger;
use Stringable;
use Throwable;
use Verti\Seismo\Breadcrumbs\BreadcrumbBuffer;
use Verti\Seismo\Collectors\EnvironmentCollector;
use Verti\Seismo\Collectors\ExceptionCollector;
use Verti\Seismo\Collectors\PayloadBuilder;
use Verti\Seismo\Collectors\RequestCollector;
use Verti\Seismo\Console\FlushOutboxCommand;
use Verti\Seismo\Context\ContextTracker;
use Verti\Seismo\Logging\SeismoLogHandler;
use Verti\Seismo\Outbox\OutboxRepository;
use Verti\Seismo\Support\Scrubber;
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

        // Request/job-scoped services ensure Octane's cloned $sandbox never shares mutable state.
        $this->app->scoped(ContextTracker::class);

        $this->app->scoped(BreadcrumbBuffer::class, function ($app): BreadcrumbBuffer {
            $maxItems = (int) $app['config']->get('seismo.breadcrumbs.max_items', 30);

            return new BreadcrumbBuffer($maxItems);
        });

        $this->app->scoped(RequestCollector::class);
        $this->app->scoped(PayloadBuilder::class);
        $this->app->scoped(SeismoClient::class);
    }

    public function boot(): void
    {
        $this->registerPublishing();
        $this->registerCommands();
        $this->registerLogDriver();
        $this->registerLifecycleListeners();
        $this->registerBreadcrumbListeners();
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
        ], 'seismo-migrations');
    }

    private function registerCommands(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([
                FlushOutboxCommand::class,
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
            $container = Container::getInstance();
            $container->make(BreadcrumbBuffer::class)->reset();
            $container->make(ContextTracker::class)->enterHttpRequest();
        });

        $events->listen('Laravel\Octane\Events\RequestTerminated', function (): void {
            $container = Container::getInstance();
            $container->make(BreadcrumbBuffer::class)->reset();
            $container->make(ContextTracker::class)->leaveHttpRequest();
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

                if (! (bool) $config->get('seismo.breadcrumbs.enabled', true) || ! (bool) $config->get('seismo.breadcrumbs.queries', true)) {
                    return;
                }

                $app = $container instanceof Application ? $container : $this->app;
                $source = $container->make(ContextTracker::class)->detectSource($app);

                if ($source === 'CLI' && ! (bool) $config->get('seismo.breadcrumbs.queries_in_cli', false)) {
                    return;
                }

                $outboxTable = (string) $config->get('seismo.outbox.table', 'seismo_outbox');

                if ($outboxTable !== '' && str_contains($query->sql, $outboxTable)) {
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

        $events->listen(ResponseReceived::class, function (ResponseReceived $event): void {
            try {
                $container = Container::getInstance();
                $config = $container->make('config');

                if (! (bool) $config->get('seismo.breadcrumbs.enabled', true) || ! (bool) $config->get('seismo.breadcrumbs.http_client', true)) {
                    return;
                }

                $url = $event->request->url();

                if ($this->isSeismoEndpointUrl($url, (string) $config->get('seismo.endpoint', ''))) {
                    return;
                }

                $cleanUrl = $container->make(Scrubber::class)->stripQueryString($url);
                $method = strtoupper($event->request->method());
                $status = $event->response->status();

                $container->make(BreadcrumbBuffer::class)->record('HTTP', sprintf('%s %s -> %d', $method, $cleanUrl, $status));
            } catch (Throwable) {
                // Never interfere with outgoing HTTP calls.
            }
        });

        $events->listen(ConnectionFailed::class, function (ConnectionFailed $event): void {
            try {
                $container = Container::getInstance();
                $config = $container->make('config');

                if (! (bool) $config->get('seismo.breadcrumbs.enabled', true) || ! (bool) $config->get('seismo.breadcrumbs.http_client', true)) {
                    return;
                }

                $url = $event->request->url();

                if ($this->isSeismoEndpointUrl($url, (string) $config->get('seismo.endpoint', ''))) {
                    return;
                }

                $cleanUrl = $container->make(Scrubber::class)->stripQueryString($url);
                $method = strtoupper($event->request->method());

                $container->make(BreadcrumbBuffer::class)->record('HTTP', sprintf('%s %s -> CONNECTION_FAILED', $method, $cleanUrl));
            } catch (Throwable) {
                // Never interfere with outgoing HTTP calls.
            }
        });

        $events->listen(MessageLogged::class, function (MessageLogged $event): void {
            try {
                $container = Container::getInstance();

                if ($container->make(SeismoClient::class)->isLoggingInternal()) {
                    return;
                }

                $config = $container->make('config');

                if (! (bool) $config->get('seismo.breadcrumbs.enabled', true) || ! (bool) $config->get('seismo.breadcrumbs.logs', true)) {
                    return;
                }

                $message = $container->make(Scrubber::class)->truncateString($event->message, 256);
                $container->make(BreadcrumbBuffer::class)->record('LOG', sprintf('[%s] %s', strtoupper($event->level), $message));
            } catch (Throwable) {
                // Never interfere with logging.
            }
        });
    }

    private function isSeismoEndpointUrl(string $url, string $endpoint): bool
    {
        if ($endpoint === '') {
            return false;
        }

        return str_starts_with($url, rtrim($endpoint, '/').'/api/v1/ingest');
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
