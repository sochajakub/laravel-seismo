<?php

declare(strict_types=1);

namespace Verti\Seismo\Tests;

use Illuminate\Contracts\Queue\Job as QueueJob;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\JobReleasedAfterException;
use Illuminate\Queue\Queue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Mockery;
use RuntimeException;
use Verti\Seismo\Facades\Seismo;
use Verti\Seismo\Telemetry\RedisTelemetryBuffer;
use Verti\Seismo\Telemetry\TelemetryBuffer;
use Verti\Seismo\Tests\Support\InMemoryTelemetryBuffer;

final class JobTelemetryTest extends TestCase
{
    private InMemoryTelemetryBuffer $buffer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->buffer = new InMemoryTelemetryBuffer;
        $this->app->instance(TelemetryBuffer::class, $this->buffer);
    }

    public function test_processed_job_records_metadata_memory_wait_time_and_spans(): void
    {
        Http::fake(['https://api.example.test/notify' => Http::response(['ok' => true], 200)]);

        $queuedAt = microtime(true) - 0.15;
        $job = $this->mockJob(
            name: 'App\\Jobs\\SendPushNotificationJob',
            queue: 'notifications',
            attempts: 1,
            payload: ['seismo' => ['queued_at' => $queuedAt]],
        );

        event(new JobProcessing('redis', $job));

        Seismo::step('SendPush', static function (): void {
            DB::select('select 1');
            Cache::get('push:tokens:42');
            Http::post('https://api.example.test/notify', ['user_id' => 42]);
        });

        event(new JobProcessed('redis', $job));

        $events = $this->buffer->decoded(RedisTelemetryBuffer::jobsKey());
        $this->assertCount(1, $events);

        $ev = $events[0];
        $this->assertSame('App\\Jobs\\SendPushNotificationJob', $ev['job']);
        $this->assertSame('notifications', $ev['queue']);
        $this->assertSame('redis', $ev['connection']);
        $this->assertSame(1, $ev['attempts']);
        $this->assertSame('processed', $ev['status']);
        $this->assertGreaterThanOrEqual(100.0, $ev['queue_wait_ms']);
        $this->assertGreaterThanOrEqual(0.0, $ev['duration_ms']);
        $this->assertIsFloat($ev['memory_mb']);
        $this->assertSame(1, $ev['totals']['db_count']);
        $this->assertSame(1, $ev['totals']['cache_misses']);
        $this->assertSame(1, $ev['totals']['http_count']);

        $types = array_column($ev['spans'], 'type');
        $this->assertContains('STEP', $types);
        $this->assertContains('QUERY', $types);
        $this->assertContains('CACHE', $types);
        $this->assertContains('HTTP', $types);
    }

    public function test_failed_job_reports_failed_status(): void
    {
        $job = $this->mockJob(name: 'App\\Jobs\\UploadAvatarJob', queue: 'media', attempts: 3);

        event(new JobProcessing('redis', $job));
        DB::select('select 1');
        event(new JobFailed('redis', $job, new RuntimeException('CDN timeout')));

        $events = $this->buffer->decoded(RedisTelemetryBuffer::jobsKey());
        $this->assertCount(1, $events);
        $this->assertSame('failed', $events[0]['status']);
        $this->assertSame(3, $events[0]['attempts']);
        $this->assertSame(1, $events[0]['totals']['db_count']);
    }

    public function test_released_job_reports_released_status_once(): void
    {
        $releasedJob = $this->mockJob(name: 'App\\Jobs\\SettleOfferJob', queue: 'high', attempts: 2, released: true);

        event(new JobProcessing('redis', $releasedJob));
        event(new JobProcessed('redis', $releasedJob));

        $releasedAfterEx = $this->mockJob(name: 'App\\Jobs\\RetryableJob', queue: 'default', attempts: 2, released: true);
        event(new JobProcessing('redis', $releasedAfterEx));
        event(new JobReleasedAfterException('redis', $releasedAfterEx));
        event(new JobProcessed('redis', $releasedAfterEx));

        $events = $this->buffer->decoded(RedisTelemetryBuffer::jobsKey());
        $this->assertCount(2, $events);
        $this->assertSame('released', $events[0]['status']);
        $this->assertSame('released', $events[1]['status']);
    }

    public function test_sync_connection_is_skipped_and_keeps_spans_on_request(): void
    {
        $syncJob = $this->mockJob(name: 'App\\Jobs\\InlineJob', queue: 'sync', attempts: 1);

        Route::get('/api/v1/sync-job', static function () use ($syncJob): string {
            event(new JobProcessing('sync', $syncJob));
            DB::select('select 1');
            event(new JobProcessed('sync', $syncJob));

            return 'ok';
        });

        $this->get('/api/v1/sync-job')->assertOk();

        $this->assertSame([], $this->buffer->decoded(RedisTelemetryBuffer::jobsKey()));
        $requests = $this->buffer->decoded(RedisTelemetryBuffer::requestsKey());
        $this->assertCount(1, $requests);
        $this->assertSame(1, $requests[0]['totals']['db_count']);
    }

    public function test_request_trace_id_is_propagated_into_queue_payload_and_job_event(): void
    {
        $capturedPayload = [];

        Route::post('/api/v1/market/buy', static function () use (&$capturedPayload): string {
            $queue = new class extends Queue
            {
                /**
                 * @return array<string, mixed>
                 */
                public function buildPayload(): array
                {
                    return $this->createPayloadArray(new \stdClass, 'high');
                }
            };
            $queue->setConnectionName('redis');
            $capturedPayload = $queue->buildPayload();

            return 'ok';
        });

        $this->post('/api/v1/market/buy')->assertOk();

        $requests = $this->buffer->decoded(RedisTelemetryBuffer::requestsKey());
        $this->assertCount(1, $requests);
        $requestEventId = $requests[0]['event_id'];

        $this->assertSame($requestEventId, $capturedPayload['seismo']['trace_id'] ?? null);
        $this->assertSame('request', $capturedPayload['seismo']['parent_type'] ?? null);
        $this->assertIsFloat($capturedPayload['seismo']['queued_at'] ?? null);

        $job = $this->mockJob(
            name: 'App\\Jobs\\SettleOfferJob',
            queue: 'high',
            attempts: 1,
            payload: $capturedPayload,
        );

        event(new JobProcessing('redis', $job));
        event(new JobProcessed('redis', $job));

        $jobs = $this->buffer->decoded(RedisTelemetryBuffer::jobsKey());
        $this->assertCount(1, $jobs);
        $this->assertSame($requestEventId, $jobs[0]['trace_id']);
        $this->assertSame('request', $jobs[0]['parent_type']);
        $this->assertGreaterThanOrEqual(0.0, $jobs[0]['queue_wait_ms']);
    }

    public function test_ship_requests_command_ships_buffered_jobs_batch(): void
    {
        Http::fake(['https://seismo.example.com/api/v1/jobs' => Http::response(['accepted' => 1], 202)]);

        $job = $this->mockJob(name: 'App\\Jobs\\ShipMeJob', queue: 'default', attempts: 1);
        event(new JobProcessing('redis', $job));
        event(new JobProcessed('redis', $job));

        $this->artisan('seismo:ship-requests', ['--once' => true])->assertSuccessful();

        Http::assertSent(static function ($request): bool {
            return $request->url() === 'https://seismo.example.com/api/v1/jobs'
                && count($request->data()['jobs'] ?? []) === 1
                && ($request->data()['jobs'][0]['job'] ?? null) === 'App\\Jobs\\ShipMeJob';
        });
        $this->assertSame([], $this->buffer->decoded(RedisTelemetryBuffer::jobsKey()));
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function mockJob(
        string $name,
        string $queue,
        int $attempts,
        bool $released = false,
        array $payload = [],
    ): QueueJob {
        $job = Mockery::mock(QueueJob::class);
        $job->shouldReceive('resolveName')->andReturn($name);
        $job->shouldReceive('getQueue')->andReturn($queue);
        $job->shouldReceive('attempts')->andReturn($attempts);
        $job->shouldReceive('isReleased')->andReturn($released);
        $job->shouldReceive('payload')->andReturn($payload);

        return $job;
    }
}
