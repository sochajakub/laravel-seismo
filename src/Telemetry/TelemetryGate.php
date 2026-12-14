<?php

declare(strict_types=1);

namespace Verti\Seismo\Telemetry;

use Illuminate\Container\Container;
use Illuminate\Contracts\Foundation\Application;
use Verti\Seismo\Context\ContextTracker;

final class TelemetryGate
{
    /**
     * Whether a span recorded now belongs to a request or command run that Seismo keeps.
     */
    public static function allows(Container $container, Application $fallbackApp): bool
    {
        $config = $container->make('config');

        if (! (bool) $config->get('seismo.enabled', false)) {
            return false;
        }

        $tracker = $container->make(TelemetryTracker::class);

        if ($tracker->isTrackingJob()) {
            return (bool) $config->get('seismo.jobs.enabled', true) && ! $tracker->activeSession()->ignored;
        }

        if ($container->make(ContextTracker::class)->isInQueueJob()) {
            return false;
        }

        if ($tracker->isTrackingCommand()) {
            return (bool) $config->get('seismo.commands.enabled', true) && ! $tracker->activeSession()->ignored;
        }

        $app = $container instanceof Application ? $container : $fallbackApp;

        if ($app->runningInConsole() && ! $container->make(ContextTracker::class)->isInHttpRequest()) {
            return false;
        }

        return (bool) $config->get('seismo.requests.enabled', true);
    }
}
