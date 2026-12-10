<?php

declare(strict_types=1);

namespace Verti\Seismo\Telemetry;

final class TelemetryTracker
{
    public const int MAX_REQUEST_SPANS = 1000;

    public const int MAX_COMMAND_SPANS = 5000;

    private TelemetrySession $requestSession;

    private bool $requestStartedExplicitly = false;

    /** @var list<TelemetrySession> */
    private array $commandStack = [];

    public function __construct(?float $startedAt = null)
    {
        $this->requestSession = new TelemetrySession(
            startedAt: $startedAt ?? microtime(true),
            maxSpans: self::MAX_REQUEST_SPANS,
        );
    }

    public function resetRequest(?float $startedAt = null, bool $explicit = true): void
    {
        $this->requestStartedExplicitly = $explicit;
        $this->requestSession = new TelemetrySession(
            startedAt: $startedAt ?? microtime(true),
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

    public function activeSession(): TelemetrySession
    {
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
