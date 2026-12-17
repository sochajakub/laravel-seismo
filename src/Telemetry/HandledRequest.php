<?php

declare(strict_types=1);

namespace Verti\Seismo\Telemetry;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Verti\Seismo\Data\SeismoConfig;
use Verti\Seismo\Data\WorkerData;

/**
 * A request whose response is ready; its event waits for the end of the terminate phase.
 */
final readonly class HandledRequest
{
    public function __construct(
        public Request $request,
        public Response $response,
        public TelemetrySession $session,
        public SeismoConfig $config,
        public float $durationMs,
        public CarbonImmutable $respondedAt,
        public ?WorkerData $worker = null,
    ) {}
}
