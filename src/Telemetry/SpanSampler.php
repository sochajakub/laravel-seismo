<?php

declare(strict_types=1);

namespace Verti\Seismo\Telemetry;

use Verti\Seismo\Data\TelemetryTotals;

final class SpanSampler
{
    public const int SLOW_REQUEST_MS = 1000;

    public const int HIGH_DB_COUNT = 50;

    public const int SLOW_HTTP_MS = 500;

    public const int SAMPLE_MODULO = 10;

    public static function shouldIncludeSpans(
        string $eventId,
        int $status,
        float $durationMs,
        TelemetryTotals $totals,
        float $sampleRate = 1.0,
    ): bool {
        if ($status >= 500) {
            return true;
        }

        if ($durationMs >= self::SLOW_REQUEST_MS) {
            return true;
        }

        if ($totals->dbCount >= self::HIGH_DB_COUNT) {
            return true;
        }

        if ($totals->httpCount > 0 && $totals->httpMs >= self::SLOW_HTTP_MS) {
            return true;
        }

        if ($sampleRate >= 1.0) {
            return true;
        }

        if ($sampleRate <= 0.0) {
            return false;
        }

        $stride = max(1, min(255, (int) round(1.0 / $sampleRate)));

        return ((int) hexdec(hash('fnv1a32', $eventId))) % $stride === 0;
    }
}
