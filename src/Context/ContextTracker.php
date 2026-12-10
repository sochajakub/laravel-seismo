<?php

declare(strict_types=1);

namespace Verti\Seismo\Context;

use Illuminate\Contracts\Foundation\Application;

final class ContextTracker
{
    private bool $inQueueJob = false;

    private bool $inHttpRequest = false;

    public function enterQueueJob(): void
    {
        $this->inQueueJob = true;
    }

    public function leaveQueueJob(): void
    {
        $this->inQueueJob = false;
    }

    public function isInQueueJob(): bool
    {
        return $this->inQueueJob;
    }

    public function enterHttpRequest(): void
    {
        $this->inHttpRequest = true;
    }

    public function leaveHttpRequest(): void
    {
        $this->inHttpRequest = false;
    }

    public function isInHttpRequest(): bool
    {
        return $this->inHttpRequest;
    }

    public function detectSource(Application $app): string
    {
        if ($this->inQueueJob) {
            return 'QUEUE';
        }

        if ($this->inHttpRequest) {
            return 'HTTP';
        }

        if ($app->runningInConsole()) {
            return 'CLI';
        }

        return 'HTTP';
    }

    public function reset(): void
    {
        $this->inQueueJob = false;
        $this->inHttpRequest = false;
    }
}
