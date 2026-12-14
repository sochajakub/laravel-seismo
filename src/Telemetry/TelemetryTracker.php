<?php

declare(strict_types=1);

namespace Verti\Seismo\Telemetry;

final class TelemetryTracker
{
    public const int MAX_REQUEST_SPANS = 1000;

    public const int MAX_COMMAND_SPANS = 5000;

    public const int MAX_JOB_SPANS = 5000;

    private TelemetrySession $requestSession;

    private bool $requestStartedExplicitly = false;

    /** @var list<HandledRequest> */
    private array $handledRequests = [];

    /** @var list<TelemetrySession> */
    private array $commandStack = [];

    /** @var list<TelemetrySession> */
    private array $jobStack = [];

    public function __construct(?float $startedAt = null)
    {
        $this->requestSession = new TelemetrySession(
            startedAt: $startedAt ?? microtime(true),
            maxSpans: self::MAX_REQUEST_SPANS,
        );
    }

    public function resetRequest(?float $startedAt = null, bool $explicit = true): void
    {
        $this->handledRequests = [];
        $this->startRequestSession($startedAt ?? microtime(true), $explicit);
    }

    /**
     * Opens a session of its own for what runs after the response. A request handled inside another one ends here
     * too, and then this session belongs to the outer request, so its spans are assigned only once terminate ends.
     */
    public function startAfterResponse(float $respondedAt, ?string $parentEventId = null): void
    {
        $this->requestStartedExplicitly = false;
        $this->requestSession = new TelemetrySession(
            startedAt: $respondedAt,
            maxSpans: self::MAX_REQUEST_SPANS,
            kind: 'request',
            eventId: $parentEventId,
        );
    }

    public function addHandledRequest(HandledRequest $handled): void
    {
        $this->handledRequests[] = $handled;
    }

    /**
     * @return list<HandledRequest>
     */
    public function takeHandledRequests(): array
    {
        $handled = $this->handledRequests;
        $this->handledRequests = [];

        return $handled;
    }

    private function startRequestSession(float $startedAt, bool $explicit): void
    {
        $this->requestStartedExplicitly = $explicit;
        $this->requestSession = new TelemetrySession(
            startedAt: $startedAt,
            maxSpans: self::MAX_REQUEST_SPANS,
        );
    }

    public function hasExplicitRequestStart(): bool
    {
        return $this->requestStartedExplicitly;
    }

    public function requestSession(): TelemetrySession
    {
        return $this->requestSession;
    }

    public function pushCommand(string $command, string $line, bool $ignored = false, ?float $startedAt = null): void
    {
        $this->commandStack[] = new TelemetrySession(
            startedAt: $startedAt ?? microtime(true),
            maxSpans: self::MAX_COMMAND_SPANS,
            command: $command,
            line: $line,
            ignored: $ignored,
            kind: 'command',
        );
    }

    public function popCommand(): ?TelemetrySession
    {
        if ($this->commandStack === []) {
            return null;
        }

        return array_pop($this->commandStack);
    }

    public function isTrackingCommand(): bool
    {
        return $this->commandStack !== [];
    }

    public function pushJob(
        bool $ignored = false,
        ?float $startedAt = null,
        ?string $traceId = null,
        ?string $parentType = null,
        ?float $queueWaitMs = null,
    ): void {
        $this->jobStack[] = new TelemetrySession(
            startedAt: $startedAt ?? microtime(true),
            maxSpans: self::MAX_JOB_SPANS,
            ignored: $ignored,
            kind: 'job',
            traceId: $traceId,
            parentType: $parentType,
            queueWaitMs: $queueWaitMs,
        );
    }

    public function popJob(): ?TelemetrySession
    {
        if ($this->jobStack === []) {
            return null;
        }

        return array_pop($this->jobStack);
    }

    public function isTrackingJob(): bool
    {
        return $this->jobStack !== [];
    }

    public function clearJobs(): void
    {
        $this->jobStack = [];
    }

    public function activeSession(): TelemetrySession
    {
        if ($this->jobStack !== []) {
            return $this->jobStack[array_key_last($this->jobStack)];
        }

        if ($this->commandStack !== []) {
            return $this->commandStack[array_key_last($this->commandStack)];
        }

        return $this->requestSession;
    }

    public static function formatHttpLabel(string $method, string $url): string
    {
        $method = strtoupper($method);
        $parts = parse_url($url);

        if ($parts === false || ! isset($parts['host'])) {
            $pos = strcspn($url, '?#');

            return sprintf('%s %s', $method, substr($url, 0, $pos));
        }

        $target = $parts['host'];

        if (isset($parts['port'])) {
            $target .= ':'.$parts['port'];
        }

        if (isset($parts['path'])) {
            $target .= $parts['path'];
        }

        return sprintf('%s %s', $method, $target);
    }
}
