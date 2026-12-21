<?php

declare(strict_types=1);

namespace Verti\Seismo\Telemetry;

use Illuminate\Support\Str;
use Verti\Seismo\Data\SpanItem;
use Verti\Seismo\Data\TelemetryTotals;

final class TelemetrySession
{
    /** Keeps one run far below the 2 MB batch limit, above which the whole item is dropped. */
    private const int MAX_JOB_DATA_BYTES = 65536;

    private int $jobDataBytes = 0;

    public int $dbCount = 0;

    public float $dbMs = 0.0;

    public int $cacheHits = 0;

    public int $cacheMisses = 0;

    public int $cacheWrites = 0;

    public float $cacheMs = 0.0;

    public int $httpCount = 0;

    public float $httpMs = 0.0;

    /** @var list<SpanItem> */
    private array $spans = [];

    /** @var array<string, list<float>> */
    private array $pendingCache = [];

    private bool $cacheBatchOpen = false;

    /** @var array<int, float> */
    private array $pendingHttp = [];

    /** @var list<array{float, float}> */
    private array $httpIntervals = [];

    /** @var array<int, float> */
    private array $pendingMail = [];

    /** @var list<array{index: ?int, startedAt: float, label: string}> */
    private array $openSteps = [];

    /** @var array<string, mixed> */
    private array $context = [];

    public readonly string $eventId;

    public function __construct(
        public float $startedAt,
        private readonly int $maxSpans,
        public readonly ?string $command = null,
        public readonly ?string $line = null,
        public readonly bool $ignored = false,
        public readonly string $kind = 'request',
        ?string $eventId = null,
        public readonly ?string $traceId = null,
        public readonly ?string $parentType = null,
        public readonly ?float $queueWaitMs = null,
    ) {
        $this->eventId = $eventId ?? Str::uuid7()->toString();
    }

    public function recordQuery(string $sql, float $durationMs): void
    {
        if ($this->ignored) {
            return;
        }

        $duration = max(0.0, $durationMs);
        $this->dbCount++;
        $this->dbMs += $duration;

        $offsetMs = max(0.0, ((microtime(true) - $this->startedAt) * 1000.0) - $duration);
        $this->appendSpan(new SpanItem(
            type: 'QUERY',
            offsetMs: $offsetMs,
            durationMs: $duration,
            label: $sql,
        ));
    }

    public function startCacheOperation(string $op, string $key, ?string $storeName = null): void
    {
        if ($this->ignored) {
            return;
        }

        $bucket = $this->cacheBucket($op, $key, $storeName);
        $this->pendingCache[$bucket][] = microtime(true);
    }

    public function finishCacheOperation(string $op, string $result, string $key, ?string $storeName = null): void
    {
        if ($this->ignored) {
            return;
        }

        $this->cacheBatchOpen = false;

        $now = microtime(true);
        $start = $this->popCacheStart($op, $key, $storeName);
        $durationMs = $start !== null ? max(0.0, ($now - $start) * 1000.0) : 0.0;
        $offsetMs = $start !== null
            ? max(0.0, ($start - $this->startedAt) * 1000.0)
            : max(0.0, ($now - $this->startedAt) * 1000.0);

        match ($result) {
            'hit' => (function () use ($durationMs): void {
                $this->cacheHits++;
                $this->cacheMs += $durationMs;
            })(),
            'miss' => (function () use ($durationMs): void {
                $this->cacheMisses++;
                $this->cacheMs += $durationMs;
            })(),
            'write' => (function () use ($durationMs): void {
                $this->cacheWrites++;
                $this->cacheMs += $durationMs;
            })(),
            default => null, // 'delete' (KeyForgotten) is recorded as a span only.
        };

        $this->appendSpan(new SpanItem(
            type: 'CACHE',
            offsetMs: $offsetMs,
            durationMs: $durationMs,
            label: $storeName !== null && $storeName !== '' ? $storeName.' · '.$key : $key,
            result: $result,
        ));
    }

    /**
     * many() and putMany() announce the whole batch once and then report each key without a start.
     */
    public function startCacheBatch(): void
    {
        if (! $this->ignored) {
            $this->cacheBatchOpen = true;
        }
    }

    /**
     * A command sent while a cache operation is open belongs to that operation's CACHE span.
     */
    public function recordRedisCommand(string $label, float $durationMs): void
    {
        if ($this->ignored || $this->cacheBatchOpen || $this->pendingCache !== []) {
            return;
        }

        $duration = max(0.0, $durationMs);
        $this->cacheMs += $duration;

        $this->appendSpan(new SpanItem(
            type: 'REDIS',
            offsetMs: max(0.0, ((microtime(true) - $this->startedAt) * 1000.0) - $duration),
            durationMs: $duration,
            label: $label,
        ));
    }

    public function startHttp(int $objectId): void
    {
        if ($this->ignored) {
            return;
        }

        $this->pendingHttp[$objectId] = microtime(true);
    }

    public function finishHttp(int $objectId, string $label, ?int $status): void
    {
        $startedAt = $this->pendingHttp[$objectId] ?? microtime(true);
        unset($this->pendingHttp[$objectId]);

        $this->recordHttp($startedAt, $label, $status);
    }

    public function recordHttp(float $startedAt, string $label, ?int $status): void
    {
        if ($this->ignored) {
            return;
        }

        $now = microtime(true);

        $this->httpCount++;
        $this->addHttpTime($startedAt, $now);

        $this->appendSpan(new SpanItem(
            type: 'HTTP',
            offsetMs: max(0.0, ($startedAt - $this->startedAt) * 1000.0),
            durationMs: max(0.0, ($now - $startedAt) * 1000.0),
            label: $label,
            status: $status,
        ));
    }

    /**
     * Parallel calls count once, so the total never exceeds the time the run waited for them.
     * Calls are added in the order they end, so a new one can overlap only the latest intervals.
     */
    private function addHttpTime(float $startedAt, float $endedAt): void
    {
        while ($this->httpIntervals !== [] && $this->httpIntervals[array_key_last($this->httpIntervals)][1] >= $startedAt) {
            [$start, $end] = array_pop($this->httpIntervals);
            $this->httpMs -= ($end - $start) * 1000.0;
            $startedAt = min($startedAt, $start);
        }

        $this->httpIntervals[] = [$startedAt, $endedAt];
        $this->httpMs += max(0.0, ($endedAt - $startedAt) * 1000.0);
    }

    public function acceptsJobData(): bool
    {
        return ! $this->ignored
            && $this->jobDataBytes < self::MAX_JOB_DATA_BYTES
            && count($this->spans) < $this->maxSpans;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function recordJobQueued(string $label, array $data = []): void
    {
        if ($this->ignored) {
            return;
        }

        if ($data !== []) {
            $this->jobDataBytes += strlen((string) json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE));
        }

        $this->appendSpan(new SpanItem(
            type: 'JOB',
            offsetMs: max(0.0, (microtime(true) - $this->startedAt) * 1000.0),
            durationMs: 0.0,
            label: $label,
            meta: $data,
        ));
    }

    public function startMail(int $objectId): void
    {
        if ($this->ignored) {
            return;
        }

        $this->pendingMail[$objectId] = microtime(true);
    }

    public function finishMail(int $objectId, string $label): void
    {
        if ($this->ignored) {
            return;
        }

        $now = microtime(true);
        $start = $this->pendingMail[$objectId] ?? null;
        unset($this->pendingMail[$objectId]);

        $durationMs = $start !== null ? max(0.0, ($now - $start) * 1000.0) : 0.0;
        $offsetMs = $start !== null
            ? max(0.0, ($start - $this->startedAt) * 1000.0)
            : max(0.0, ($now - $this->startedAt) * 1000.0);

        $this->appendSpan(new SpanItem(
            type: 'MAIL',
            offsetMs: $offsetMs,
            durationMs: $durationMs,
            label: $label,
        ));
    }

    public function recordLog(string $label): void
    {
        if ($this->ignored) {
            return;
        }

        $this->appendSpan(new SpanItem(
            type: 'LOG',
            offsetMs: max(0.0, (microtime(true) - $this->startedAt) * 1000.0),
            durationMs: 0.0,
            label: $label,
        ));
    }

    /**
     * Reserves the span slot at the start, so the list stays in start order although the step ends after its queries.
     */
    public function startStep(string $label): void
    {
        if ($this->ignored) {
            return;
        }

        if ($this->openSteps !== []) {
            $label = $this->openSteps[array_key_last($this->openSteps)]['label'].' › '.$label;
        }

        $now = microtime(true);
        $index = null;

        if (count($this->spans) < $this->maxSpans) {
            $index = count($this->spans);
            $this->spans[] = $this->stepSpan($label, $now, $now);
        }

        $this->openSteps[] = ['index' => $index, 'startedAt' => $now, 'label' => $label];
    }

    public function finishStep(): void
    {
        if ($this->ignored || $this->openSteps === []) {
            return;
        }

        $step = array_pop($this->openSteps);

        if ($step['index'] !== null) {
            $this->spans[$step['index']] = $this->stepSpan($step['label'], $step['startedAt'], microtime(true));
        }
    }

    public function totals(): TelemetryTotals
    {
        return new TelemetryTotals(
            dbCount: $this->dbCount,
            dbMs: $this->dbMs,
            cacheHits: $this->cacheHits,
            cacheMisses: $this->cacheMisses,
            cacheWrites: $this->cacheWrites,
            cacheMs: $this->cacheMs,
            httpCount: $this->httpCount,
            httpMs: $this->httpMs,
        );
    }

    /**
     * @return list<SpanItem>
     */
    public function spans(): array
    {
        return $this->spans;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function addContext(array $context): void
    {
        if ($this->ignored || $context === []) {
            return;
        }

        $this->context = array_merge($this->context, $context);
    }

    /**
     * @return array<string, mixed>
     */
    public function context(): array
    {
        return $this->context;
    }

    /**
     * Adds only the spans: the totals describe the time up to the response, like duration_ms.
     */
    public function appendTerminatePhase(self $afterResponse, float $responseOffsetMs): void
    {
        foreach ($afterResponse->spans as $span) {
            $this->appendSpan($span->inTerminatePhase($responseOffsetMs));
        }

        $this->addContext($afterResponse->context);
    }

    private function appendSpan(SpanItem $span): void
    {
        if (count($this->spans) >= $this->maxSpans) {
            return;
        }

        $this->spans[] = $span;
    }

    private function stepSpan(string $label, float $startedAt, float $finishedAt): SpanItem
    {
        return new SpanItem(
            type: 'STEP',
            offsetMs: max(0.0, ($startedAt - $this->startedAt) * 1000.0),
            durationMs: max(0.0, ($finishedAt - $startedAt) * 1000.0),
            label: $label,
        );
    }

    private function cacheBucket(string $op, string $key, ?string $storeName): string
    {
        return $op.':'.($storeName ?? '').':'.$key;
    }

    private function popCacheStart(string $op, string $key, ?string $storeName): ?float
    {
        $bucket = $this->cacheBucket($op, $key, $storeName);

        if (empty($this->pendingCache[$bucket])) {
            return null;
        }

        $start = array_shift($this->pendingCache[$bucket]);

        if ($this->pendingCache[$bucket] === []) {
            unset($this->pendingCache[$bucket]);
        }

        return $start;
    }
}
