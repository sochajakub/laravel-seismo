<?php

declare(strict_types=1);

namespace Verti\Seismo\Tests;

use Closure;
use Illuminate\Cache\Events\RetrievingKey;
use Illuminate\Cache\Events\RetrievingManyKeys;
use Illuminate\Redis\Connections\Connection;
use Illuminate\Redis\Events\CommandExecuted;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use ReflectionProperty;
use Verti\Seismo\Telemetry\RedisCommandLabel;
use Verti\Seismo\Telemetry\RedisTelemetryBuffer;
use Verti\Seismo\Telemetry\TelemetryBuffer;
use Verti\Seismo\Tests\Support\InMemoryTelemetryBuffer;

final class RedisCommandTelemetryTest extends TestCase
{
    private InMemoryTelemetryBuffer $buffer;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        if ($this->name() === 'test_commands_are_not_recorded_when_disabled') {
            $app['config']->set('seismo.telemetry.redis_commands.enabled', false);
        }
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->buffer = new InMemoryTelemetryBuffer;
        $this->app->instance(TelemetryBuffer::class, $this->buffer);
    }

    public function test_lock_commands_become_redis_spans_without_values(): void
    {
        Route::post('/api/v1/locked', function () {
            $this->command('set', ['atomic_lock_request:7', 'owner-secret', 'EX', 35, 'NX'], 0.4);
            $this->command('set', ['atomic_lock_request:7', 'owner-secret', 'EX', 35, 'NX'], 0.3);
            $this->command('eval', ['return redis.call("del", KEYS[1])', ['atomic_lock_request:7', 'owner-secret'], 1], 0.2);

            return response()->json(['ok' => true]);
        });

        $this->post('/api/v1/locked')->assertOk();

        $request = $this->buffer->decoded(RedisTelemetryBuffer::requestsKey())[0];

        $this->assertSame(
            [
                ['type' => 'REDIS', 'label' => 'default · set atomic_lock_request:7', 'duration_ms' => 0.4],
                ['type' => 'REDIS', 'label' => 'default · set atomic_lock_request:7', 'duration_ms' => 0.3],
                ['type' => 'REDIS', 'label' => 'default · eval atomic_lock_request:7', 'duration_ms' => 0.2],
            ],
            array_map(static fn (array $s): array => ['type' => $s['type'], 'label' => $s['label'], 'duration_ms' => $s['duration_ms']], $request['spans']),
        );

        foreach ($request['spans'] as $span) {
            $this->assertArrayNotHasKey('result', $span);
            $this->assertGreaterThanOrEqual(0.0, $span['offset_ms']);
        }

        $this->assertStringNotContainsString('owner-secret', json_encode($request, JSON_THROW_ON_ERROR));
        $this->assertSame(0.9, $request['totals']['cache_ms']);
        $this->assertSame(0, $request['totals']['cache_hits'] + $request['totals']['cache_misses'] + $request['totals']['cache_writes']);
    }

    public function test_command_sent_by_a_cache_read_stays_inside_its_cache_span(): void
    {
        Cache::put('settings', 'value', 60);

        Event::listen(RetrievingKey::class, fn () => $this->command('get', ['settings'], 0.2));
        Event::listen(RetrievingManyKeys::class, fn () => $this->command('mget', [['a', 'b']], 0.2));

        Route::get('/api/v1/cached', function () {
            Cache::get('settings');
            Cache::many(['a', 'b']);
            $this->command('incrby', ['version:7', 1], 0.1);

            return response()->json(['ok' => true]);
        });

        $this->get('/api/v1/cached')->assertOk();

        $spans = $this->buffer->decoded(RedisTelemetryBuffer::requestsKey())[0]['spans'];

        $this->assertSame(
            [['CACHE', 'hit'], ['CACHE', 'miss'], ['CACHE', 'miss'], ['REDIS', null]],
            array_map(static fn (array $s): array => [$s['type'], $s['result'] ?? null], $spans),
        );
        $this->assertSame('default · incrby version:7', $spans[3]['label']);
    }

    public function test_ignored_connections_and_own_keys_are_skipped(): void
    {
        Route::get('/api/v1/quiet', function () {
            $this->command('zadd', ['recent_jobs', 1, 'x'], 0.1, 'horizon');
            $this->command('rpush', ['seismo:requests', '{}'], 0.1);
            $this->command('eval', ['script', ['seismo:requests', '{}'], 1], 0.1);

            return response()->json(['ok' => true]);
        });

        $this->get('/api/v1/quiet')->assertOk();

        $this->assertSame([], $this->buffer->decoded(RedisTelemetryBuffer::requestsKey())[0]['spans'] ?? []);
    }

    public function test_commands_are_not_recorded_when_disabled(): void
    {
        Route::get('/api/v1/off', function () {
            $this->command('set', ['atomic_lock_request:7', 'owner', 'EX', 35, 'NX'], 0.4);

            return response()->json(['ok' => true]);
        });

        $this->get('/api/v1/off')->assertOk();

        $this->assertSame([], $this->buffer->decoded(RedisTelemetryBuffer::requestsKey())[0]['spans'] ?? []);
        $this->assertFalse((new ReflectionProperty($this->app->make('redis'), 'events'))->getValue($this->app->make('redis')));
    }

    public function test_redis_manager_dispatches_command_events_by_default(): void
    {
        $manager = $this->app->make('redis');

        $this->assertTrue((new ReflectionProperty($manager, 'events'))->getValue($manager));
    }

    public function test_label_holds_the_command_and_key_only(): void
    {
        $this->assertSame('cache · set user:1', RedisCommandLabel::make('cache', 'SET', ['user:1', 'token-value', 'EX', 60]));
        $this->assertSame('cache · del a (+2)', RedisCommandLabel::make('cache', 'del', [['a', 'b', 'c']]));
        $this->assertSame('cache · eval lock:1', RedisCommandLabel::make('cache', 'eval', ['script', ['lock:1', 'owner'], 1]));
        $this->assertSame('cache · eval', RedisCommandLabel::make('cache', 'eval', ['script', ['argument'], 0]));
        $this->assertSame('cache · auth', RedisCommandLabel::make('cache', 'auth', ['password']));
        $this->assertSame('ping', RedisCommandLabel::make('', 'ping', []));
        $this->assertSame(204, mb_strlen(RedisCommandLabel::make('', 'get', [str_repeat('k', 500)])));
    }

    /**
     * @param  list<mixed>  $parameters
     */
    private function command(string $command, array $parameters, float $timeMs, string $connection = 'default'): void
    {
        $fake = new class(null) extends Connection
        {
            public function createSubscription($channels, Closure $callback, $method = 'subscribe'): void {}
        };

        Event::dispatch(new CommandExecuted($command, $parameters, $timeMs, $fake->setName($connection)));
    }
}
