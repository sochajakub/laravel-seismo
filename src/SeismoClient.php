<?php

declare(strict_types=1);

namespace Verti\Seismo;

use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Log;
use Symfony\Component\ErrorHandler\Error\FatalError;
use Throwable;
use Verti\Seismo\Breadcrumbs\BreadcrumbBuffer;
use Verti\Seismo\Collectors\PayloadBuilder;
use Verti\Seismo\Data\EventPayload;
use Verti\Seismo\Data\SeismoConfig;
use Verti\Seismo\Outbox\OutboxRepository;
use Verti\Seismo\Telemetry\TelemetryGate;
use Verti\Seismo\Telemetry\TelemetryTracker;
use Verti\Seismo\Transport\CircuitBreaker;
use Verti\Seismo\Transport\SeismoHttpClient;

final class SeismoClient
{
    private bool $loggingInternal = false;

    public function __construct(
        private readonly Application $app,
        private readonly ConfigRepository $configRepository,
        private readonly PayloadBuilder $payloadBuilder,
        private readonly BreadcrumbBuffer $breadcrumbs,
        private readonly CircuitBreaker $circuitBreaker,
        private readonly SeismoHttpClient $httpClient,
        private readonly OutboxRepository $outbox,
    ) {}

    /**
     * @param  array<string, mixed>  $context
     */
    public function report(Throwable $exception, array $context = []): void
    {
        try {
            $config = $this->config();

            if (! $this->shouldReport($exception, $config)) {
                return;
            }

            $payload = $this->payloadBuilder->buildExceptionPayload($exception, $context, $config);

            // FatalError (OOM / max execution time) runs in handleShutdown() without terminate().
            $this->dispatch($payload, $config, immediate: $exception instanceof FatalError);
        } catch (Throwable $internal) {
            $this->logInternalWarning('Failed to report exception to Seismo: '.$internal->getMessage());
        }
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function log(string $level, string $message, array $context = []): void
    {
        if ($this->loggingInternal) {
            return;
        }

        try {
            $config = $this->config();

            if (! $config->isConfigured()) {
                return;
            }

            $payload = $this->payloadBuilder->buildLogPayload($level, $message, $context, $config);

            $this->dispatch($payload, $config);
        } catch (Throwable $internal) {
            $this->logInternalWarning('Failed to send log event to Seismo: '.$internal->getMessage());
        }
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function info(string $message, array $context = []): void
    {
        $this->log('INFO', $message, $context);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function warning(string $message, array $context = []): void
    {
        $this->log('WARN', $message, $context);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function error(string $message, array $context = []): void
    {
        $this->log('ERROR', $message, $context);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function critical(string $message, array $context = []): void
    {
        $this->log('CRITICAL', $message, $context);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function alert(string $message, array $context = []): void
    {
        $this->log('ALERT', $message, $context);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function emergency(string $message, array $context = []): void
    {
        $this->log('EMERGENCY', $message, $context);
    }

    public function addBreadcrumb(string $type, string $message, ?float $durationMs = null): void
    {
        try {
            $config = $this->config();

            if (! $config->breadcrumbsEnabled) {
                return;
            }

            $this->breadcrumbs->setMaxItems($config->breadcrumbsMaxItems);
            $this->breadcrumbs->record($type, $message, $durationMs);
        } catch (Throwable) {
            // Never fail application logic from breadcrumb recording.
        }
    }

    /**
     * Times the callback as a STEP span of the current request or command; a step inside a step is labelled `Parent › Child`.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public function step(string $label, callable $callback): mixed
    {
        $session = null;

        try {
            $container = Container::getInstance();

            if (TelemetryGate::allows($container, $this->app)) {
                $session = $container->make(TelemetryTracker::class)->activeSession();
                $session->startStep($label);
            }
        } catch (Throwable) {
            // Never fail application logic from step recording.
        }

        try {
            return $callback();
        } finally {
            $session?->finishStep();
        }
    }

    /**
     * Attaches structured context (e.g. a command's run summary) to the active request, command, or job telemetry event.
     *
     * @param  array<string, mixed>  $context
     */
    public function addContext(array $context): void
    {
        if ($context === []) {
            return;
        }

        try {
            $container = Container::getInstance();

            if (TelemetryGate::allows($container, $this->app)) {
                $container->make(TelemetryTracker::class)->activeSession()->addContext($context);
            }
        } catch (Throwable) {
            // Never fail application logic from context recording.
        }
    }

    public function config(): SeismoConfig
    {
        $raw = $this->configRepository->get('seismo', []);
        $fallbackTimezone = (string) $this->configRepository->get('app.timezone', 'UTC');

        return SeismoConfig::fromArray(is_array($raw) ? $raw : [], $fallbackTimezone);
    }

    public function shouldReport(Throwable $exception, ?SeismoConfig $config = null): bool
    {
        $config ??= $this->config();

        if (! $config->isConfigured()) {
            return false;
        }

        foreach ($config->dontReport as $ignoredClass) {
            if ($exception instanceof $ignoredClass) {
                return false;
            }
        }

        return true;
    }

    public function isLoggingInternal(): bool
    {
        return $this->loggingInternal;
    }

    public function deliver(EventPayload $payload, SeismoConfig $config): void
    {
        try {
            if ($this->circuitBreaker->isOpen($config)) {
                $this->storeInOutbox($payload, $config);

                return;
            }

            $result = $this->httpClient->sendSingle($payload, $config);

            if ($result->isSuccess()) {
                $this->circuitBreaker->recordSuccess($config);

                return;
            }

            if ($result->isRetryable()) {
                $this->circuitBreaker->recordFailure($config);
                $this->storeInOutbox($payload, $config);

                return;
            }

            $this->logInternalWarning(sprintf(
                'Seismo rejected event %s permanently (HTTP %s): %s',
                $payload->eventId,
                $result->httpStatus ?? 'unknown',
                $result->error ?? 'permanent failure',
            ));
        } catch (Throwable $internal) {
            $this->logInternalWarning('Unexpected error delivering Seismo event: '.$internal->getMessage());
        }
    }

    private function dispatch(EventPayload $payload, SeismoConfig $config, bool $immediate = false): void
    {
        // HTTP delivers after the response is sent; QUEUE/CLI and FatalError deliver immediately.
        if (! $immediate && $payload->source === 'HTTP') {
            $delivered = false;
            // Resolve active container so Octane's per-request $sandbox runs terminating().
            $container = Container::getInstance();
            $targetApp = $container instanceof Application ? $container : $this->app;

            $targetApp->terminating(function () use (&$delivered, $payload, $config): void {
                if ($delivered) {
                    return;
                }

                $delivered = true;
                $this->deliver($payload, $config);
            });

            return;
        }

        $this->deliver($payload, $config);
    }

    private function storeInOutbox(EventPayload $payload, SeismoConfig $config): void
    {
        if (! $config->outboxEnabled) {
            return;
        }

        try {
            $this->outbox->store($payload, $config);
        } catch (Throwable $e) {
            $this->logInternalWarning(sprintf(
                'Seismo outbox fallback failed for event %s: %s',
                $payload->eventId,
                $e->getMessage(),
            ));
        }
    }

    public function logInternalWarning(string $message): void
    {
        if ($this->loggingInternal) {
            return;
        }

        $this->loggingInternal = true;

        try {
            Log::warning('[Seismo] '.$message);
        } catch (Throwable) {
            @error_log('[Seismo] '.$message);
        } finally {
            $this->loggingInternal = false;
        }
    }
}
