<?php

declare(strict_types=1);

namespace Verti\Seismo;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Client\Events\ConnectionFailed;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;
use Monolog\Logger;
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

        $this->app->singleton(ContextTracker::class);
        $this->app->singleton(Scrubber::class);

        $this->app->singleton(BreadcrumbBuffer::class, function ($app): BreadcrumbBuffer {
            $maxItems = (int) $app['config']->get('seismo.breadcrumbs.max_items', 30);

            return new BreadcrumbBuffer($maxItems);
        });

        $this->app->singleton(EnvironmentCollector::class);
        $this->app->singleton(ExceptionCollector::class);
        $this->app->singleton(RequestCollector::class);
        $this->app->singleton(PayloadBuilder::class);
        $this->app->singleton(CircuitBreaker::class);
        $this->app->singleton(OutboxRepository::class);
        $this->app->singleton(SeismoHttpClient::class);
        $this->app->singleton(SeismoClient::class);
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
                client: $app->make(SeismoClient::class),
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
        $events->listen('Laravel\Octane\Events\RequestReceived', function (): void {
            $this->app->make(BreadcrumbBuffer::class)->reset();
            $this->app->make(ContextTracker::class)->enterHttpRequest();
        });

        $events->listen('Laravel\Octane\Events\RequestTerminated', function (): void {
            $this->app->make(BreadcrumbBuffer::class)->reset();
            $this->app->make(ContextTracker::class)->leaveHttpRequest();
        });

        $events->listen(JobProcessing::class, function (): void {
            $this->app->make(BreadcrumbBuffer::class)->reset();
            $this->app->make(ContextTracker::class)->enterQueueJob();
        });

        $events->listen(JobProcessed::class, function (): void {
            $this->app->make(BreadcrumbBuffer::class)->reset();
            $this->app->make(ContextTracker::class)->leaveQueueJob();
        });

        $events->listen(JobFailed::class, function (): void {
            $this->app->make(BreadcrumbBuffer::class)->reset();
            $this->app->make(ContextTracker::class)->leaveQueueJob();
        });
    }

    private function registerBreadcrumbListeners(): void
    {
        /** @var Dispatcher $events */
        $events = $this->app->make(Dispatcher::class);

        $events->listen(RouteMatched::class, function (RouteMatched $event): void {
            $tracker = $this->app->make(ContextTracker::class);

            if (! $tracker->isInQueueJob()) {
                $tracker->enterHttpRequest();
            }

            if (! (bool) $this->app['config']->get('seismo.breadcrumbs.enabled', true)) {
                return;
            }

            $method = strtoupper($event->request->method());
            $path = '/'.ltrim($event->request->path(), '/');

            $this->app->make(BreadcrumbBuffer::class)->record('ROUTE', sprintf('%s %s', $method, $path));
        });

        DB::listen(function (QueryExecuted $query): void {
            try {
                $config = $this->app['config'];

                if (! (bool) $config->get('seismo.breadcrumbs.enabled', true) || ! (bool) $config->get('seismo.breadcrumbs.queries', true)) {
                    return;
                }

                $source = $this->app->make(ContextTracker::class)->detectSource($this->app);

                if ($source === 'CLI' && ! (bool) $config->get('seismo.breadcrumbs.queries_in_cli', false)) {
                    return;
                }

                $outboxTable = (string) $config->get('seismo.outbox.table', 'seismo_outbox');

                if ($outboxTable !== '' && str_contains($query->sql, $outboxTable)) {
                    return;
                }

                // Record only the SQL template with placeholders; never interpolate bindings.
                $this->app->make(BreadcrumbBuffer::class)->record('QUERY', $query->sql, $query->time);
            } catch (Throwable) {
                // Never interfere with database queries.
            }
        });

        $events->listen(ResponseReceived::class, function (ResponseReceived $event): void {
            try {
                $config = $this->app['config'];

                if (! (bool) $config->get('seismo.breadcrumbs.enabled', true) || ! (bool) $config->get('seismo.breadcrumbs.http_client', true)) {
                    return;
                }

                $url = $event->request->url();

                if ($this->isSeismoEndpointUrl($url, (string) $config->get('seismo.endpoint', ''))) {
                    return;
                }

                $cleanUrl = $this->app->make(Scrubber::class)->stripQueryString($url);
                $method = strtoupper($event->request->method());
                $status = $event->response->status();

                $this->app->make(BreadcrumbBuffer::class)->record('HTTP', sprintf('%s %s -> %d', $method, $cleanUrl, $status));
            } catch (Throwable) {
                // Never interfere with outgoing HTTP calls.
            }
        });

        $events->listen(ConnectionFailed::class, function (ConnectionFailed $event): void {
            try {
                $config = $this->app['config'];

                if (! (bool) $config->get('seismo.breadcrumbs.enabled', true) || ! (bool) $config->get('seismo.breadcrumbs.http_client', true)) {
                    return;
                }

                $url = $event->request->url();

                if ($this->isSeismoEndpointUrl($url, (string) $config->get('seismo.endpoint', ''))) {
                    return;
                }

                $cleanUrl = $this->app->make(Scrubber::class)->stripQueryString($url);
                $method = strtoupper($event->request->method());

                $this->app->make(BreadcrumbBuffer::class)->record('HTTP', sprintf('%s %s -> CONNECTION_FAILED', $method, $cleanUrl));
            } catch (Throwable) {
                // Never interfere with outgoing HTTP calls.
            }
        });

        $events->listen(MessageLogged::class, function (MessageLogged $event): void {
            try {
                if ($this->app->make(SeismoClient::class)->isLoggingInternal()) {
                    return;
                }

                $config = $this->app['config'];

                if (! (bool) $config->get('seismo.breadcrumbs.enabled', true) || ! (bool) $config->get('seismo.breadcrumbs.logs', true)) {
                    return;
                }

                $message = $this->app->make(Scrubber::class)->truncateString($event->message, 256);
                $this->app->make(BreadcrumbBuffer::class)->record('LOG', sprintf('[%s] %s', strtoupper($event->level), $message));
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
}
