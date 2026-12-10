<?php

declare(strict_types=1);

namespace Verti\Seismo\Tests;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Verti\Seismo\Outbox\OutboxRepository;
use Verti\Seismo\SeismoClient;

final class FlushOutboxCommandTest extends TestCase
{
    public function test_flushes_pending_events_in_batches_of_50_and_deletes_sent_rows(): void
    {
        $batchSizes = [];

        Http::fake([
            'https://seismo.example.com/api/v1/ingest/batch' => function ($request) use (&$batchSizes) {
                $this->assertSame('test-seismo-api-key', $request->header('X-Seismo-Key')[0] ?? null);
                $decoded = json_decode($request->body(), true, 512, JSON_THROW_ON_ERROR);
                $batchSizes[] = count($decoded['events']);

                return Http::response(['status' => 'accepted'], 202);
            },
        ]);

        $this->seedOutboxRows(120);

        $this->artisan('seismo:flush')->assertExitCode(0);

        $this->assertSame([50, 50, 20], $batchSizes);

        $client = $this->app->make(SeismoClient::class);
        $outbox = $this->app->make(OutboxRepository::class);
        $this->assertSame(0, $outbox->count($client->config()));
    }

    public function test_prunes_expired_ttl_and_enforces_max_rows_before_sending(): void
    {
        $receivedIds = [];

        Http::fake([
            'https://seismo.example.com/api/v1/ingest/batch' => function ($request) use (&$receivedIds) {
                $decoded = json_decode($request->body(), true, 512, JSON_THROW_ON_ERROR);

                foreach ($decoded['events'] as $event) {
                    $receivedIds[] = $event['event_id'];
                }

                return Http::response([], 202);
            },
        ]);

        config()->set('seismo.outbox.ttl_hours', 24);
        config()->set('seismo.outbox.max_rows', 3);

        // 2 expired rows (> 24h old)
        $this->seedOutboxRows(2, createdAt: CarbonImmutable::now('UTC')->subHours(25));
        // 5 fresh rows -> max_rows=3 should keep only the 3 newest
        $freshIds = $this->seedOutboxRows(5, createdAt: CarbonImmutable::now('UTC')->subMinutes(5));

        $this->artisan('seismo:flush')->assertExitCode(0);

        $this->assertCount(3, $receivedIds);
        $this->assertSame(array_slice($freshIds, -3), $receivedIds);
    }

    public function test_aborts_immediately_on_api_outage_without_looping_remaining_rows(): void
    {
        $calls = 0;

        Http::fake([
            'https://seismo.example.com/api/v1/ingest/batch' => function () use (&$calls) {
                $calls++;

                throw new ConnectionException('API unreachable');
            },
        ]);

        $this->seedOutboxRows(120);

        $this->artisan('seismo:flush')->assertExitCode(0);

        $this->assertSame(1, $calls);

        $client = $this->app->make(SeismoClient::class);
        $outbox = $this->app->make(OutboxRepository::class);
        $this->assertSame(120, $outbox->count($client->config()));

        // Retryable API outages must not burn attempts so ttl_hours (24h) governs retention.
        $incrementedCount = DB::table('seismo_outbox')->where('attempts', '>', 0)->count();
        $this->assertSame(0, $incrementedCount);
    }

    public function test_handles_database_outage_gracefully_without_throwing(): void
    {
        Http::fake();
        config()->set('seismo.outbox.table', 'non_existent_outbox_table');

        $this->artisan('seismo:flush')->assertExitCode(0);
        $this->assertCount(0, Http::recorded());
    }

    public function test_splits_batch_on_permanent_error_and_drops_only_the_bad_event(): void
    {
        $deliveredIds = [];

        Http::fake([
            'https://seismo.example.com/api/v1/ingest/batch' => Http::response(['error' => 'invalid event in batch'], 400),
            'https://seismo.example.com/api/v1/ingest' => function ($request) use (&$deliveredIds) {
                $decoded = json_decode($request->body(), true, 512, JSON_THROW_ON_ERROR);

                if (($decoded['message'] ?? '') === 'BAD_EVENT') {
                    return Http::response(['error' => 'invalid event'], 400);
                }

                $deliveredIds[] = $decoded['event_id'];

                return Http::response(['status' => 'accepted'], 202);
            },
        ]);

        $goodIds = $this->seedOutboxRows(2);
        $badId = Str::uuid7()->toString();

        DB::table('seismo_outbox')->insert([
            'event_id' => $badId,
            'payload' => json_encode([
                'event_id' => $badId,
                'type' => 'log',
                'level' => 'INFO',
                'source' => 'CLI',
                'occurred_at' => CarbonImmutable::now('UTC')->format('Y-m-d\TH:i:s.u\Z'),
                'server_timezone' => 'UTC',
                'server_utc_offset' => '+00:00',
                'host' => 'test-host',
                'message' => 'BAD_EVENT',
                'context' => (object) [],
                'environment' => ['runtime' => 'PHP 8.5 · CLI'],
            ], JSON_THROW_ON_ERROR),
            'attempts' => 0,
            'created_at' => CarbonImmutable::now('UTC')->format('Y-m-d H:i:s'),
        ]);

        $this->artisan('seismo:flush')->assertExitCode(0);

        $this->assertSame($goodIds, $deliveredIds);

        $client = $this->app->make(SeismoClient::class);
        $outbox = $this->app->make(OutboxRepository::class);
        $this->assertSame(0, $outbox->count($client->config()));
    }

    public function test_internal_flush_warning_does_not_loop_back_into_seismo_log_channel(): void
    {
        Http::fake();

        config()->set('logging.channels.seismo', [
            'driver' => 'seismo',
            'level' => 'warning',
        ]);
        config()->set('logging.default', 'seismo');
        config()->set('seismo.outbox.table', 'non_existent_outbox_table');

        $this->artisan('seismo:flush')->assertExitCode(0);

        $this->assertCount(0, Http::recorded());
    }

    public function test_full_outbox_drops_warning_logs_to_preserve_exceptions(): void
    {
        Http::fake([
            'https://seismo.example.com/api/v1/ingest' => static function (): never {
                throw new ConnectionException('Seismo down');
            },
        ]);

        config()->set('seismo.outbox.max_rows', 2);

        $client = $this->app->make(SeismoClient::class);
        $outbox = $this->app->make(OutboxRepository::class);

        $client->report(new \RuntimeException('Critical exception 1'));
        $client->report(new \RuntimeException('Critical exception 2'));
        $client->warning('Warning log that must not evict exceptions');

        $this->assertSame(2, $outbox->count($client->config()));

        $types = DB::table('seismo_outbox')
            ->pluck('payload')
            ->map(static fn (string $json): string => json_decode($json, true, 512, JSON_THROW_ON_ERROR)['type'])
            ->all();

        $this->assertSame(['exception', 'exception'], $types);
    }

    /**
     * @return list<string>
     */
    private function seedOutboxRows(int $count, ?CarbonImmutable $createdAt = null): array
    {
        $timestamp = ($createdAt ?? CarbonImmutable::now('UTC'))->format('Y-m-d H:i:s');
        $eventIds = [];

        for ($i = 0; $i < $count; $i++) {
            $eventId = Str::uuid7()->toString();
            $eventIds[] = $eventId;

            DB::table('seismo_outbox')->insert([
                'event_id' => $eventId,
                'payload' => json_encode([
                    'event_id' => $eventId,
                    'type' => 'log',
                    'level' => 'INFO',
                    'source' => 'CLI',
                    'occurred_at' => CarbonImmutable::now('UTC')->format('Y-m-d\TH:i:s.u\Z'),
                    'server_timezone' => 'UTC',
                    'server_utc_offset' => '+00:00',
                    'host' => 'test-host',
                    'message' => "Queued event {$i}",
                    'context' => (object) [],
                    'environment' => ['runtime' => 'PHP 8.5 · CLI'],
                ], JSON_THROW_ON_ERROR),
                'attempts' => 0,
                'created_at' => $timestamp,
            ]);
        }

        return $eventIds;
    }
}
