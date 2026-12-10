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

        $incrementedCount = DB::table('seismo_outbox')->where('attempts', 1)->count();
        $this->assertSame(50, $incrementedCount);
    }

    public function test_handles_database_outage_gracefully_without_throwing(): void
    {
        Http::fake();
        config()->set('seismo.outbox.table', 'non_existent_outbox_table');

        $this->artisan('seismo:flush')->assertExitCode(0);
        $this->assertCount(0, Http::recorded());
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
