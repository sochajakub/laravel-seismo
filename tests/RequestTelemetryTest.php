<?php

declare(strict_types=1);

namespace Verti\Seismo\Tests;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Verti\Seismo\Data\TelemetryTotals;
use Verti\Seismo\SeismoClient;
use Verti\Seismo\Telemetry\OctaneWorkerState;
use Verti\Seismo\Telemetry\RedisTelemetryBuffer;
use Verti\Seismo\Telemetry\SpanSampler;
use Verti\Seismo\Telemetry\TelemetryBuffer;
use Verti\Seismo\Telemetry\TelemetryBuilder;
use Verti\Seismo\Telemetry\TelemetrySession;
use Verti\Seismo\Telemetry\TelemetryTracker;
use Verti\Seismo\Tests\Support\InMemoryTelemetryBuffer;

final class RequestTelemetryTest extends TestCase
{
    private InMemoryTelemetryBuffer $buffer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->buffer = new InMemoryTelemetryBuffer;
        $this->app->instance(TelemetryBuffer::class, $this->buffer);
    }

    public function test_span_sampler_matches_spec_test_vectors_and_thresholds(): void
    {
        $emptyTotals = new TelemetryTotals;

        // Default sample rate is 1.0 (keep every request's timeline)
        $this->assertTrue(SpanSampler::shouldIncludeSpans('0193b7a2-5c1e-7d4a-9f00-000000000001', 200, 30.0, $emptyTotals));

        // Spec §5 test vectors at 0.1 (1 in 10)
        $this->assertTrue(SpanSampler::shouldIncludeSpans('0193b7a2-5c1e-7d4a-9f00-000000000014', 200, 30.0, $emptyTotals, 0.1));
        $this->assertFalse(SpanSampler::shouldIncludeSpans('0193b7a2-5c1e-7d4a-9f00-000000000001', 200, 30.0, $emptyTotals, 0.1));

        // Non-sampled event_id still sampled on threshold rules
        $unsampledId = '0193b7a2-5c1e-7d4a-9f00-000000000001';
        $this->assertTrue(SpanSampler::shouldIncludeSpans($unsampledId, 500, 30.0, $emptyTotals, 0.1));
        $this->assertTrue(SpanSampler::shouldIncludeSpans($unsampledId, 200, 1000.0, $emptyTotals, 0.1));
        $this->assertTrue(SpanSampler::shouldIncludeSpans($unsampledId, 200, 30.0, new TelemetryTotals(dbCount: 50), 0.1));
        $this->assertTrue(SpanSampler::shouldIncludeSpans($unsampledId, 200, 30.0, new TelemetryTotals(httpCount: 1, httpMs: 500.0), 0.1));
        $this->assertFalse(SpanSampler::shouldIncludeSpans($unsampledId, 200, 30.0, new TelemetryTotals(httpCount: 0, httpMs: 500.0), 0.1));
    }

    public function test_unsampled_200_request_omits_spans_request_environment_and_context(): void
    {
        config()->set('seismo.requests.timeline_sample_rate', 0.1);
        $builder = $this->app->make(TelemetryBuilder::class);
        $config = $this->app->make(SeismoClient::class)->config();
        $session = new TelemetrySession(microtime(true), TelemetryTracker::MAX_REQUEST_SPANS);
        $session->recordQuery('select * from users where id = ?', 1.5);

        $request = Request::create('/api/v1/market/12?page=2&token=super-secret', 'GET', [], [], [], [
            'REMOTE_ADDR' => '31.7.203.216',
            'HTTP_X_APP_VERSION' => '2.47.0',
        ]);
        $response = new Response('ok', 200);

        $payload = $builder->buildRequestEvent(
            request: $request,
            response: $response,
            session: $session,
            config: $config,
            durationMs: 30.0,
            eventId: '0193b7a2-5c1e-7d4a-9f00-000000000001',
        );

        $this->assertNotNull($payload);
        $data = $payload->toArray();

        $this->assertSame('0193b7a2-5c1e-7d4a-9f00-000000000001', $data['event_id']);
        $this->assertSame('GET', $data['method']);
        $this->assertSame('/api/v1/market/12?page=2&token=[REDACTED]', $data['url']);
        $this->assertSame('', $data['route']);
        $this->assertSame(200, $data['status']);
        $this->assertSame(30.0, $data['duration_ms']);
        $this->assertSame(1, $data['totals']['db_count']);
        $this->assertSame(1.5, $data['totals']['db_ms']);

        $this->assertArrayNotHasKey('spans', $data);
        $this->assertArrayNotHasKey('request', $data);
        $this->assertArrayNotHasKey('environment', $data);
        $this->assertArrayNotHasKey('context', $data);
        $this->assertArrayNotHasKey('user_id', $data);
    }

    public function test_http_request_collects_contract_fields_spans_and_filters_headers_and_sql_bindings(): void
    {
        config()->set('seismo.privacy.query_bindings', true);
        Http::fake([
            'https://api.example.com/*' => Http::response(['ok' => true], 201),
        ]);

        Route::get('/api/v1/market/{offer}', function (string $offer) {
            DB::select('select ? as val', ['secret-binding-value']);
            Cache::put('market:offer:12', 'data', 60);
            Cache::get('market:offer:12');
            Cache::get('market:missing:99');
            Cache::forget('market:offer:12');
            Http::get('https://api.example.com/items?api_key=leak-me');
            Log::info('Market checked');

            return response()->json(['offer' => $offer], 500);
        });

        $this->withHeaders([
            'X-App-Version' => '2.47.0',
            'X-Platform' => 'android',
            'Authorization' => 'Bearer top-secret',
            'Cookie' => 'session=abc',
            'X-Custom-Secret' => 'should-not-be-sent',
        ])->get('/api/v1/market/12?page=2&password=my-password')
            ->assertStatus(500);

        $events = $this->buffer->decoded(RedisTelemetryBuffer::requestsKey());
        $this->assertCount(1, $events);

        $event = $events[0];
        $this->assertSame('GET', $event['method']);
        $this->assertSame('/api/v1/market/12?page=2&password=[REDACTED]', $event['url']);
        $this->assertSame('/api/v1/market/{offer}', $event['route']);
        $this->assertSame(500, $event['status']);
        $this->assertIsFloat($event['duration_ms']);
        $this->assertGreaterThanOrEqual(0.0, $event['duration_ms']);
        $this->assertArrayHasKey('memory_mb', $event);
        $this->assertSame('Europe/Warsaw', $event['server_timezone']);
        $this->assertNotEmpty($event['server_utc_offset']);
        $this->assertNotEmpty($event['host']);

        // Totals
        $this->assertSame(1, $event['totals']['db_count']);
        $this->assertSame(1, $event['totals']['cache_hits']);
        $this->assertSame(1, $event['totals']['cache_misses']);
        $this->assertSame(1, $event['totals']['cache_writes']);
        $this->assertSame(1, $event['totals']['http_count']);

        // Spans
        $this->assertArrayHasKey('spans', $event);
        $types = array_column($event['spans'], 'type');
        $this->assertContains('QUERY', $types);
        $this->assertContains('CACHE', $types);
        $this->assertContains('HTTP', $types);
        $this->assertContains('LOG', $types);

        // SQL span MUST keep '?' and never include bound values
        $querySpans = array_values(array_filter($event['spans'], static fn (array $s): bool => $s['type'] === 'QUERY'));
        $this->assertCount(1, $querySpans);
        $this->assertSame('select ? as val', $querySpans[0]['label']);
        $this->assertStringNotContainsString('secret-binding-value', $querySpans[0]['label']);

        // HTTP span strips scheme & query string and records status
        $httpSpans = array_values(array_filter($event['spans'], static fn (array $s): bool => $s['type'] === 'HTTP'));
        $this->assertCount(1, $httpSpans);
        $this->assertSame('GET api.example.com/items', $httpSpans[0]['label']);
        $this->assertSame(201, $httpSpans[0]['status']);

        // Cache spans include hit, miss, write, delete
        $cacheResults = array_column(
            array_values(array_filter($event['spans'], static fn (array $s): bool => $s['type'] === 'CACHE')),
            'result',
        );
        $this->assertContains('write', $cacheResults);
        $this->assertContains('hit', $cacheResults);
        $this->assertContains('miss', $cacheResults);
        $this->assertContains('delete', $cacheResults);

        // Headers allowlist strictly enforced
        $this->assertSame([
            'X-App-Version' => '2.47.0',
            'X-Platform' => 'android',
        ], $event['request']['headers']);
        $this->assertArrayHasKey('ip', $event['request']);
        $this->assertArrayHasKey('environment', $event);
        $this->assertArrayHasKey('runtime', $event['environment']);
    }

    public function test_cache_span_label_names_the_store_it_went_to(): void
    {
        config()->set('cache.stores.aws', ['driver' => 'array']);

        Route::get('/api/v1/duel', function () {
            Cache::get('duel:1');
            Cache::store('aws')->put('duel:1', 'data', 60);

            return response()->json(['ok' => true]);
        });

        $this->get('/api/v1/duel')->assertOk();

        $cacheSpans = array_values(array_filter(
            $this->buffer->decoded(RedisTelemetryBuffer::requestsKey())[0]['spans'],
            static fn (array $s): bool => $s['type'] === 'CACHE',
        ));

        $this->assertSame(
            [[config('cache.default').' · duel:1', 'miss'], ['aws · duel:1', 'write']],
            array_map(static fn (array $s): array => [$s['label'], $s['result']], $cacheSpans),
        );
    }

    public function test_404_request_sets_empty_route(): void
    {
        $this->get('/does-not-exist-404')->assertStatus(404);

        $events = $this->buffer->decoded(RedisTelemetryBuffer::requestsKey());
        $this->assertCount(1, $events);
        $this->assertSame('', $events[0]['route']);
        $this->assertSame('/does-not-exist-404', $events[0]['url']);
        $this->assertSame(404, $events[0]['status']);
    }

    public function test_request_with_1500_queries_caps_spans_at_1000_and_reports_exact_db_count(): void
    {
        $builder = $this->app->make(TelemetryBuilder::class);
        $config = $this->app->make(SeismoClient::class)->config();
        $session = new TelemetrySession(microtime(true), TelemetryTracker::MAX_REQUEST_SPANS);

        for ($i = 0; $i < 1500; $i++) {
            $session->recordQuery('select 1', 0.1);
        }

        $payload = $builder->buildRequestEvent(
            request: Request::create('/heavy', 'GET'),
            response: new Response('ok', 200),
            session: $session,
            config: $config,
            durationMs: 250.0,
            eventId: '0193b7a2-5c1e-7d4a-9f00-000000000001',
        );

        $this->assertNotNull($payload);
        $data = $payload->toArray();

        $this->assertSame(1500, $data['totals']['db_count']);
        $this->assertCount(1000, $data['spans']);
    }

    public function test_broken_redis_and_dead_seismo_do_not_break_or_block_http_response(): void
    {
        Http::fake(static function (): never {
            throw new RuntimeException('HTTP must never be called during request terminating()');
        });

        $this->app->instance(TelemetryBuffer::class, new class implements TelemetryBuffer
        {
            public function push(string $key, string $jsonPayload, int $maxItems, ?string $connection = null): bool
            {
                throw new RuntimeException('Redis connection refused');
            }

            public function peek(string $key, int $limit, ?string $connection = null): array
            {
                return [];
            }

            public function trimLeft(string $key, int $count, ?string $connection = null): void {}
        });

        Route::get('/player/ping', static fn () => response()->json(['pong' => true], 200));

        $this->get('/player/ping')
            ->assertStatus(200)
            ->assertExactJson(['pong' => true]);

        Http::assertNothingSent();
    }

    public function test_ignored_request_paths_are_skipped(): void
    {
        config()->set('seismo.requests.ignore', ['/up', '/health*']);

        Route::get('/up', static fn () => response('ok', 200));
        Route::get('/health/live', static fn () => response('ok', 200));
        Route::get('/api/play', static fn () => response('ok', 200));

        $this->get('/up')->assertOk();
        $this->get('/health/live')->assertOk();
        $this->get('/api/play')->assertOk();

        $events = $this->buffer->decoded(RedisTelemetryBuffer::requestsKey());
        $this->assertCount(1, $events);
        $this->assertSame('/api/play', $events[0]['route']);
    }

    public function test_timeline_sample_rate_controls_span_inclusion(): void
    {
        $totals = new TelemetryTotals(dbCount: 1, dbMs: 5.0);

        // Unsampled under default 0.1 (fnv1a32 % 10 === 4), included when sample_rate is 1.0.
        $this->assertFalse(SpanSampler::shouldIncludeSpans('0193b7a2-5c1e-7d4a-9f00-000000000001', 200, 30.0, $totals, 0.1));
        $this->assertTrue(SpanSampler::shouldIncludeSpans('0193b7a2-5c1e-7d4a-9f00-000000000001', 200, 30.0, $totals, 1.0));

        // Sampled under default 0.1 (fnv1a32 % 10 === 0), excluded when sample_rate is 0.0 (forced rules still apply).
        $this->assertTrue(SpanSampler::shouldIncludeSpans('0193b7a2-5c1e-7d4a-9f00-000000000014', 200, 30.0, $totals, 0.1));
        $this->assertFalse(SpanSampler::shouldIncludeSpans('0193b7a2-5c1e-7d4a-9f00-000000000014', 200, 30.0, $totals, 0.0));
        $this->assertTrue(SpanSampler::shouldIncludeSpans('0193b7a2-5c1e-7d4a-9f00-000000000014', 500, 30.0, $totals, 0.0));
    }

    public function test_octane_request_reports_its_own_peak_memory_not_the_workers(): void
    {
        Route::get('/api/v1/light', static fn () => response()->json(['ok' => true]));

        $previousRequest = str_repeat('x', 64 * 1048576);
        unset($previousRequest);

        Event::dispatch('Laravel\Octane\Events\RequestReceived');
        $this->get('/api/v1/light')->assertOk();
        $this->app->terminate();

        $events = $this->buffer->decoded(RedisTelemetryBuffer::requestsKey());
        $this->assertCount(1, $events);
        $this->assertLessThan(round(memory_get_usage(true) / 1048576, 1) + 32.0, $events[0]['memory_mb']);
    }

    public function test_octane_requests_share_worker_id_and_increment_counter(): void
    {
        config()->set('seismo.requests.timeline_sample_rate', 0.0);
        Route::get('/api/v1/ping', static fn () => response()->json(['ok' => true]));

        Event::dispatch('Laravel\Octane\Events\RequestReceived');
        $this->get('/api/v1/ping')->assertOk();
        $this->app->terminate();
        Event::dispatch('Laravel\Octane\Events\RequestTerminated');

        Event::dispatch('Laravel\Octane\Events\RequestReceived');
        $this->get('/api/v1/ping')->assertOk();
        $this->app->terminate();
        Event::dispatch('Laravel\Octane\Events\RequestTerminated');

        $events = $this->buffer->decoded(RedisTelemetryBuffer::requestsKey());
        $this->assertCount(2, $events);
        $this->assertArrayNotHasKey('spans', $events[0]);
        $this->assertArrayNotHasKey('spans', $events[1]);

        $first = $events[0]['worker'] ?? null;
        $second = $events[1]['worker'] ?? null;
        $this->assertIsArray($first);
        $this->assertIsArray($second);

        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}$/', $first['id']);
        $this->assertSame($first['id'], $second['id']);
        $this->assertSame(1, $first['requests']);
        $this->assertSame(2, $second['requests']);

        foreach ([$first, $second] as $worker) {
            $this->assertIsNumeric($worker['memory_used_mb']);
            $this->assertIsNumeric($worker['memory_real_mb']);
            $this->assertGreaterThan(0, $worker['memory_used_mb']);
            $this->assertGreaterThanOrEqual($worker['memory_used_mb'], $worker['memory_real_mb']);
            $this->assertIsInt($worker['gc_runs']);
            $this->assertIsInt($worker['gc_collected']);
            $this->assertIsInt($worker['gc_roots']);
            $this->assertIsInt($worker['uptime_s']);
            $this->assertGreaterThanOrEqual(0, $worker['uptime_s']);
        }
    }

    public function test_non_octane_request_omits_worker_field(): void
    {
        Route::get('/api/v1/fpm', static fn () => response()->json(['ok' => true]));

        $this->get('/api/v1/fpm')->assertOk();
        $this->app->terminate();

        $events = $this->buffer->decoded(RedisTelemetryBuffer::requestsKey());
        $this->assertCount(1, $events);
        $this->assertArrayNotHasKey('worker', $events[0]);
    }

    public function test_octane_worker_counter_counts_ignored_requests(): void
    {
        config()->set('seismo.requests.ignore', ['/api/v1/health']);
        Route::get('/api/v1/ping', static fn () => response()->json(['ok' => true]));
        Route::get('/api/v1/health', static fn () => response()->json(['ok' => true]));

        foreach (['/api/v1/ping', '/api/v1/health', '/api/v1/ping'] as $path) {
            Event::dispatch('Laravel\Octane\Events\RequestReceived');
            $this->get($path)->assertOk();
            $this->app->terminate();
            Event::dispatch('Laravel\Octane\Events\RequestTerminated');
        }

        $events = $this->buffer->decoded(RedisTelemetryBuffer::requestsKey());
        $this->assertCount(2, $events);
        $this->assertSame(1, $events[0]['worker']['requests']);
        $this->assertSame(3, $events[1]['worker']['requests']);
        $this->assertSame($events[0]['worker']['id'], $events[1]['worker']['id']);
    }

    public function test_octane_worker_reports_request_limit_only_when_known(): void
    {
        $previous = $_ENV['MAX_REQUESTS'] ?? null;

        try {
            $_ENV['MAX_REQUESTS'] = '5000';
            $this->assertSame(5000, OctaneWorkerState::onRequestReceived()->toArray()['request_limit'] ?? null);

            OctaneWorkerState::reset();
            unset($_ENV['MAX_REQUESTS']);
            $this->assertArrayNotHasKey('request_limit', OctaneWorkerState::onRequestReceived()->toArray());
        } finally {
            if ($previous !== null) {
                $_ENV['MAX_REQUESTS'] = $previous;
            }
        }
    }

    public function test_memory_limit_parser_handles_php_ini_shorthands(): void
    {
        $this->assertSame(384, OctaneWorkerState::parseMemoryLimitMb('384M'));
        $this->assertSame(256, OctaneWorkerState::parseMemoryLimitMb('256m'));
        $this->assertSame(1024, OctaneWorkerState::parseMemoryLimitMb('1G'));
        $this->assertSame(256, OctaneWorkerState::parseMemoryLimitMb('268435456'));
        $this->assertSame(0, OctaneWorkerState::parseMemoryLimitMb('-1'));
        $this->assertSame(0, OctaneWorkerState::parseMemoryLimitMb(''));
    }

    public function test_query_offset_uses_tracker_start_time(): void
    {
        $tracker = new TelemetryTracker(microtime(true) - 0.15);
        $tracker->activeSession()->recordQuery('select 1', 50.0);

        $spans = $tracker->activeSession()->spans();
        $this->assertCount(1, $spans);
        $this->assertGreaterThan(50.0, $spans[0]->offsetMs);
        $this->assertLessThan(150.0, $spans[0]->offsetMs);
    }
}
