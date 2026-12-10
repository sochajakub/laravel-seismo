<?php

declare(strict_types=1);

namespace Verti\Seismo\Tests;

use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Event;
use RuntimeException;
use Verti\Seismo\Context\ContextTracker;

final class SourceDetectionTest extends TestCase
{
    public function test_detects_cli_queue_and_http_sources_deterministically(): void
    {
        $tracker = $this->app->make(ContextTracker::class);
        $job = $this->createStub(Job::class);

        // Default in PHPUnit console runtime -> CLI
        $this->assertSame('CLI', $tracker->detectSource($this->app));

        // During JobProcessing -> QUEUE
        Event::dispatch(new JobProcessing('redis', $job));
        $this->assertSame('QUEUE', $tracker->detectSource($this->app));

        // After JobProcessed -> back to CLI
        Event::dispatch(new JobProcessed('redis', $job));
        $this->assertSame('CLI', $tracker->detectSource($this->app));

        // JobFailed fires before Worker::runJob() calls report(), so source must stay QUEUE
        // until Looping (or the next JobProcessing) resets it.
        Event::dispatch(new JobProcessing('redis', $job));
        $this->assertSame('QUEUE', $tracker->detectSource($this->app));
        Event::dispatch(new JobFailed('redis', $job, new RuntimeException('boom')));
        $this->assertSame('QUEUE', $tracker->detectSource($this->app));
        Event::dispatch(new Looping('redis', 'default'));
        $this->assertSame('CLI', $tracker->detectSource($this->app));

        // During Octane HTTP request -> HTTP, after RequestTerminated -> back to CLI
        Event::dispatch('Laravel\Octane\Events\RequestReceived');
        $this->assertSame('HTTP', $tracker->detectSource($this->app));
        Event::dispatch('Laravel\Octane\Events\RequestTerminated');
        $this->assertSame('CLI', $tracker->detectSource($this->app));
    }
}
