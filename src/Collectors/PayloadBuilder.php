<?php

declare(strict_types=1);

namespace Verti\Seismo\Collectors;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Container\Container;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Str;
use Throwable;
use Verti\Seismo\Breadcrumbs\BreadcrumbBuffer;
use Verti\Seismo\Context\ContextTracker;
use Verti\Seismo\Data\BreadcrumbItem;
use Verti\Seismo\Data\EventPayload;
use Verti\Seismo\Data\SeismoConfig;
use Verti\Seismo\Support\Scrubber;

final class PayloadBuilder
{
    public function __construct(
        private readonly Application $app,
        private readonly ContextTracker $contextTracker,
        private readonly BreadcrumbBuffer $breadcrumbs,
        private readonly EnvironmentCollector $environmentCollector,
        private readonly ExceptionCollector $exceptionCollector,
        private readonly RequestCollector $requestCollector,
        private readonly Scrubber $scrubber,
    ) {}

    /**
     * @param  array<string, mixed>  $context
     */
    public function buildExceptionPayload(Throwable $exception, array $context, SeismoConfig $config): EventPayload
    {
        $source = $this->contextTracker->detectSource($this->currentApp());
        [$timezone, $utcOffset] = $this->resolveTimezone($config->serverTimezone);

        $breadcrumbs = $this->breadcrumbs->all();
        $breadcrumbs[] = new BreadcrumbItem(
            offsetMs: $this->breadcrumbs->currentOffsetMs(),
            type: 'THROW',
            message: $this->formatThrowMessage($exception, $config->queryBindings),
            durationMs: null,
        );

        return new EventPayload(
            eventId: Str::uuid7()->toString(),
            type: 'exception',
            source: $source,
            occurredAt: CarbonImmutable::now('UTC')->format('Y-m-d\TH:i:s.u\Z'),
            serverTimezone: $timezone,
            serverUtcOffset: $utcOffset,
            host: $this->resolveHost(),
            environment: $this->environmentCollector->collect($config, $source, includePeakMemory: true),
            context: $this->scrubber->scrubArray($context, $config),
            exception: $this->exceptionCollector->collect($exception, $config),
            breadcrumbs: $breadcrumbs,
            request: $this->requestCollector->collect($config, $source),
        );
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function buildLogPayload(string $level, string $message, array $context, SeismoConfig $config): EventPayload
    {
        $source = $this->contextTracker->detectSource($this->currentApp());
        [$timezone, $utcOffset] = $this->resolveTimezone($config->serverTimezone);

        return new EventPayload(
            eventId: Str::uuid7()->toString(),
            type: 'log',
            source: $source,
            occurredAt: CarbonImmutable::now('UTC')->format('Y-m-d\TH:i:s.u\Z'),
            serverTimezone: $timezone,
            serverUtcOffset: $utcOffset,
            host: $this->resolveHost(),
            environment: $this->environmentCollector->collect($config, $source, includePeakMemory: false),
            context: $this->scrubber->scrubArray($context, $config),
            level: $this->normalizeLogLevel($level),
            message: $this->scrubber->truncateString($message),
        );
    }

    public function normalizeLogLevel(string $level): string
    {
        return match (strtoupper(trim($level))) {
            'WARN', 'WARNING' => 'WARN',
            'ERROR' => 'ERROR',
            'CRITICAL' => 'CRITICAL',
            'ALERT' => 'ALERT',
            'EMERGENCY' => 'EMERGENCY',
            default => 'INFO',
        };
    }

    private function currentApp(): Application
    {
        $instance = Container::getInstance();

        return $instance instanceof Application ? $instance : $this->app;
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

    private function resolveHost(): string
    {
        $host = gethostname();

        return is_string($host) && $host !== '' ? $host : 'unknown';
    }

    private function formatThrowMessage(Throwable $exception, bool $includeQueryBindings): string
    {
        $shortClass = class_basename($exception::class);
        $message = trim(ExceptionCollector::sanitizeExceptionMessage($exception, $includeQueryBindings));

        if ($message === '') {
            return $shortClass;
        }

        return $this->scrubber->truncateString(sprintf('%s: %s', $shortClass, $message), 512);
    }
}
