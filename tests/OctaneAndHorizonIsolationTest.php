<?php

declare(strict_types=1);

namespace Verti\Seismo\Tests;

use Illuminate\Container\Container;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Symfony\Component\ErrorHandler\Error\FatalError;
use Verti\Seismo\Breadcrumbs\BreadcrumbBuffer;
use Verti\Seismo\Context\ContextTracker;
use Verti\Seismo\Facades\Seismo;
use Verti\Seismo\SeismoClient;

final class OctaneAndHorizonIsolationTest extends TestCase
{
    public function test_octane_requests_do_not_leak_breadcrumbs_or_offset_clock(): void
    {
        Http::fake([
            'https://seismo.example.com/api/v1/ingest' => Http::response([], 202),
        ]);

        // Simulate Octane Request #1
        Event::dispatch('Laravel\Octane\Events\RequestReceived');
        Seismo::addBreadcrumb('ROUTE', 'GET /request-one');
        usleep(15_000); // 15 ms elapsed in request 1
        Seismo::report(new RuntimeException('Error in request 1'));

        // HTTP delivery must wait for app()->terminating(), not happen synchronously in report().
        $this->assertCount(0, Http::recorded());

        // Even if Octane resets breadcrumbs on RequestTerminated before terminating() runs,
        // the snapshot captured in report() must preserve request 1's breadcrumbs.
        Event::dispatch('Laravel\Octane\Events\RequestTerminated');
        $this->app->terminate();

        // Simulate Octane Request #2
        Event::dispatch('Laravel\Octane\Events\RequestReceived');
        Seismo::addBreadcrumb('ROUTE', 'GET /request-two');
        Seismo::report(new RuntimeException('Error in request 2'));
        Event::dispatch('Laravel\Octane\Events\RequestTerminated');
        $this->app->terminate();

        $recorded = Http::recorded();
        $this->assertCount(2, $recorded);

        $firstBody = json_decode($recorded[0][0]->body(), true, 512, JSON_THROW_ON_ERROR);
        $secondBody = json_decode($recorded[1][0]->body(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame('HTTP', $firstBody['source']);
        $this->assertSame('HTTP', $secondBody['source']);

        $firstMessages = array_column($firstBody['breadcrumbs'], 'message');
        $secondMessages = array_column($secondBody['breadcrumbs'], 'message');

        $this->assertContains('GET /request-one', $firstMessages);
        $this->assertNotContains('GET /request-two', $firstMessages);

        $this->assertContains('GET /request-two', $secondMessages);
        $this->assertNotContains('GET /request-one', $secondMessages);

        // Request 2 clock was reset on RequestReceived, so its first breadcrumb offset is near 0 ms,
        // significantly smaller than the 15 ms sleep in Request 1.
        $this->assertLessThan(10.0, $secondBody['breadcrumbs'][0]['offset_ms']);
    }

    public function test_horizon_jobs_deliver_immediately_and_isolate_breadcrumbs_and_clock(): void
    {
        Http::fake([
            'https://seismo.example.com/api/v1/ingest' => Http::response([], 202),
        ]);

        $job = $this->createStub(Job::class);

        // Job #1 fails
        Event::dispatch(new JobProcessing('redis', $job));
        Seismo::addBreadcrumb('LOG', 'Job 1 started');
        usleep(15_000);
        Seismo::report(new RuntimeException('Job 1 failed'));

        // QUEUE events must be delivered immediately without waiting for app()->terminating().
        $this->assertCount(1, Http::recorded());
        Event::dispatch(new JobFailed('redis', $job, new RuntimeException('Job 1 failed')));

        // Job #2 processes
        Event::dispatch(new JobProcessing('redis', $job));
        Seismo::addBreadcrumb('LOG', 'Job 2 started');
        Seismo::report(new RuntimeException('Job 2 warning'));
        $this->assertCount(2, Http::recorded());
        Event::dispatch(new JobProcessed('redis', $job));

        $firstBody = json_decode(Http::recorded()[0][0]->body(), true, 512, JSON_THROW_ON_ERROR);
        $secondBody = json_decode(Http::recorded()[1][0]->body(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame('QUEUE', $firstBody['source']);
        $this->assertSame('QUEUE', $secondBody['source']);

        $secondMessages = array_column($secondBody['breadcrumbs'], 'message');
        $this->assertContains('Job 2 started', $secondMessages);
        $this->assertNotContains('Job 1 started', $secondMessages);
        $this->assertLessThan(10.0, $secondBody['breadcrumbs'][0]['offset_ms']);
    }

    public function test_breadcrumb_ring_buffer_keeps_only_last_30_items(): void
    {
        $buffer = $this->app->make(BreadcrumbBuffer::class);
        $buffer->reset();

        for ($i = 1; $i <= 100; $i++) {
            $buffer->record('LOG', "Entry {$i}");
        }

        $items = $buffer->all();
        $this->assertCount(30, $items);
        $this->assertSame('Entry 71', $items[0]->message);
        $this->assertSame('Entry 100', $items[29]->message);
    }

    public function test_octane_cloned_sandbox_receives_terminating_callback_and_fresh_request(): void
    {
        Http::fake([
            'https://seismo.example.com/api/v1/ingest' => Http::response([], 202),
        ]);

        // Resolve singleton client before Octane clones the sandbox container.
        $baseApp = $this->app;
        $baseApp->instance('request', Request::create('/stale-base-endpoint', 'GET'));
        $sandbox = clone $baseApp;

        try {
            Container::setInstance($sandbox);
            $sandbox->instance('request', Request::create('/api/v1/sandbox-endpoint', 'POST', ['offer_id' => 7]));

            Event::dispatch('Laravel\Octane\Events\RequestReceived');
            Seismo::report(new RuntimeException('Sandbox failure'));

            $this->assertCount(0, Http::recorded());

            // Terminating the cloned sandbox (not the base app) must deliver the event.
            $sandbox->terminate();

            $recorded = Http::recorded();
            $this->assertCount(1, $recorded);

            $body = json_decode($recorded[0][0]->body(), true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame('HTTP', $body['source']);
            $this->assertSame('POST', $body['request']['method']);
            $this->assertSame('/api/v1/sandbox-endpoint', $body['request']['endpoint']);
            $this->assertSame(['offer_id' => 7], $body['request']['payload']);
        } finally {
            Event::dispatch('Laravel\Octane\Events\RequestTerminated');
            Container::setInstance($baseApp);
        }
    }

    public function test_octane_scoped_sandboxes_deliver_on_first_request_and_isolate_db_breadcrumbs(): void
    {
        Http::fake([
            'https://seismo.example.com/api/v1/ingest' => Http::response([], 202),
        ]);

        $baseApp = $this->app;

        // Sandbox #1
        $sandbox1 = clone $baseApp;
        $sandbox1->forgetScopedInstances();

        try {
            Container::setInstance($sandbox1);
            $sandbox1->instance('request', Request::create('/api/v1/first', 'POST', ['step' => 1]));

            Event::dispatch('Laravel\Octane\Events\RequestReceived');
            DB::select('select 1 as first_query');
            $sandbox1->make(SeismoClient::class)->report(new RuntimeException('First sandbox error'));

            $this->assertCount(0, Http::recorded());
            $sandbox1->terminate();

            // Must deliver immediately on sandbox1->terminate(), not wait for request #2.
            $this->assertCount(1, Http::recorded());

            // Sandbox #2
            $sandbox2 = clone $baseApp;
            $sandbox2->forgetScopedInstances();
            Container::setInstance($sandbox2);
            $sandbox2->instance('request', Request::create('/api/v1/second', 'POST', ['step' => 2]));

            Event::dispatch('Laravel\Octane\Events\RequestReceived');
            DB::select('select 2 as second_query');
            $sandbox2->make(SeismoClient::class)->report(new RuntimeException('Second sandbox error'));
            $sandbox2->terminate();

            $this->assertCount(2, Http::recorded());

            $firstBody = json_decode(Http::recorded()[0][0]->body(), true, 512, JSON_THROW_ON_ERROR);
            $secondBody = json_decode(Http::recorded()[1][0]->body(), true, 512, JSON_THROW_ON_ERROR);

            $this->assertSame('/api/v1/first', $firstBody['request']['endpoint']);
            $this->assertSame('/api/v1/second', $secondBody['request']['endpoint']);

            $firstQueries = array_column($firstBody['breadcrumbs'], 'message');
            $secondQueries = array_column($secondBody['breadcrumbs'], 'message');

            $this->assertContains('select 1 as first_query', $firstQueries);
            $this->assertNotContains('select 2 as second_query', $firstQueries);
            $this->assertContains('select 2 as second_query', $secondQueries);
            $this->assertNotContains('select 1 as first_query', $secondQueries);
        } finally {
            Container::setInstance($baseApp);
        }
    }

    public function test_job_failed_preserves_queue_source_and_breadcrumbs_for_report_then_resets_on_looping(): void
    {
        Http::fake([
            'https://seismo.example.com/api/v1/ingest' => Http::response([], 202),
        ]);

        $job = $this->createStub(Job::class);
        $exception = new RuntimeException('Final attempt failed');

        // Exact Laravel Worker order: JobProcessing -> work -> JobFailed (in Job::fail) -> report($e) -> Looping
        Event::dispatch(new JobProcessing('redis', $job));
        Seismo::addBreadcrumb('LOG', 'Inside failing job');
        Event::dispatch(new JobFailed('redis', $job, $exception));

        Seismo::report($exception);

        $this->assertCount(1, Http::recorded());
        $body = json_decode(Http::recorded()[0][0]->body(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame('QUEUE', $body['source']);
        $this->assertContains('Inside failing job', array_column($body['breadcrumbs'], 'message'));

        Event::dispatch(new Looping('redis', 'default'));

        $this->assertSame('CLI', $this->app->make(ContextTracker::class)->detectSource($this->app));
        $this->assertSame(0, $this->app->make(BreadcrumbBuffer::class)->count());
    }

    public function test_fatal_error_in_http_request_is_delivered_immediately_without_terminating(): void
    {
        Http::fake([
            'https://seismo.example.com/api/v1/ingest' => Http::response([], 202),
        ]);

        Event::dispatch('Laravel\Octane\Events\RequestReceived');

        $fatal = new FatalError('Allowed memory size exhausted', 0, [
            'type' => E_ERROR,
            'message' => 'Allowed memory size exhausted',
            'file' => __FILE__,
            'line' => __LINE__,
        ]);

        Seismo::report($fatal);

        // FatalError runs during handleShutdown() without terminate(), so it must deliver right away.
        $this->assertCount(1, Http::recorded());

        $body = json_decode(Http::recorded()[0][0]->body(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('HTTP', $body['source']);
        $this->assertSame(FatalError::class, $body['exception']['class']);

        Event::dispatch('Laravel\Octane\Events\RequestTerminated');
    }

    public function test_sync_queue_job_inside_http_request_preserves_http_breadcrumbs_and_source(): void
    {
        Http::fake([
            'https://seismo.example.com/api/v1/ingest' => Http::response([], 202),
        ]);

        $job = $this->createStub(Job::class);

        Event::dispatch('Laravel\Octane\Events\RequestReceived');
        Seismo::addBreadcrumb('ROUTE', 'POST /api/v1/checkout');

        // dispatchSync() dispatches JobProcessing/JobProcessed with connectionName === 'sync'.
        Event::dispatch(new JobProcessing('sync', $job));
        Event::dispatch(new JobProcessed('sync', $job));

        Seismo::report(new RuntimeException('Post-sync HTTP error'));

        // Must still defer to terminating() as HTTP and keep earlier HTTP breadcrumbs.
        $this->assertCount(0, Http::recorded());
        $this->app->terminate();

        $this->assertCount(1, Http::recorded());
        $body = json_decode(Http::recorded()[0][0]->body(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('HTTP', $body['source']);
        $this->assertContains('POST /api/v1/checkout', array_column($body['breadcrumbs'], 'message'));

        Event::dispatch('Laravel\Octane\Events\RequestTerminated');
    }
}
