<?php

declare(strict_types=1);

namespace Verti\Seismo\Tests;

use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Verti\Seismo\Telemetry\DatabaseTelemetryBuffer;
use Verti\Seismo\Telemetry\RedisTelemetryBuffer;
use Verti\Seismo\Telemetry\TelemetryBuffer;

final class DatabaseTelemetryBufferTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('seismo.telemetry.buffer', 'database');
    }

    public function test_database_setting_binds_database_buffer(): void
    {
        $this->assertInstanceOf(DatabaseTelemetryBuffer::class, $this->app->make(TelemetryBuffer::class));
    }

    public function test_default_setting_keeps_redis_buffer(): void
    {
        $this->app['config']->set('seismo.telemetry.buffer', 'redis');
        $this->app->forgetInstance(TelemetryBuffer::class);

        $this->assertInstanceOf(RedisTelemetryBuffer::class, $this->app->make(TelemetryBuffer::class));
    }

    public function test_peek_and_trim_left_are_fifo_per_key(): void
    {
        $buffer = $this->app->make(TelemetryBuffer::class);

        $this->assertTrue($buffer->push('seismo:requests:host-a', '{"n":1}', 100));
        $this->assertTrue($buffer->push('seismo:requests:host-b', '{"n":"b"}', 100));
        $this->assertTrue($buffer->push('seismo:requests:host-a', '{"n":2}', 100));
        $this->assertTrue($buffer->push('seismo:requests:host-a', '{"n":3}', 100));

        $this->assertSame(['{"n":1}', '{"n":2}'], $buffer->peek('seismo:requests:host-a', 2));

        $buffer->trimLeft('seismo:requests:host-a', 2);

        $this->assertSame(['{"n":3}'], $buffer->peek('seismo:requests:host-a', 10));
        $this->assertSame(['{"n":"b"}'], $buffer->peek('seismo:requests:host-b', 10));
    }

    public function test_push_keeps_only_newest_max_items_per_key(): void
    {
        $buffer = $this->app->make(TelemetryBuffer::class);

        for ($i = 1; $i <= 5; $i++) {
            $buffer->push('seismo:requests:host-a', '{"n":'.$i.'}', 3);
        }

        $buffer->push('seismo:requests:host-b', '{"n":"b"}', 3);

        $this->assertSame(['{"n":3}', '{"n":4}', '{"n":5}'], $buffer->peek('seismo:requests:host-a', 10));
        $this->assertSame(1, DB::table('seismo_telemetry')->where('buffer_key', 'seismo:requests:host-b')->count());
    }

    public function test_http_request_is_buffered_in_database_and_shipped(): void
    {
        Http::fake([
            'https://seismo.example.com/api/v1/requests' => Http::response(['accepted' => 1], 202),
        ]);

        Route::get('/player/ping', static fn () => response()->json(['pong' => true]));

        $this->get('/player/ping')->assertOk();

        $rows = DB::table('seismo_telemetry')->get();
        $this->assertCount(1, $rows);
        $this->assertSame(RedisTelemetryBuffer::requestsKey(), $rows[0]->buffer_key);
        $this->assertSame('/player/ping', json_decode($rows[0]->payload, true, flags: JSON_THROW_ON_ERROR)['url']);

        $this->artisan('seismo:ship-requests', ['--once' => true])->assertExitCode(0);

        Http::assertSent(static function (HttpClientRequest $request): bool {
            $body = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);

            return $request->url() === 'https://seismo.example.com/api/v1/requests'
                && count($body['requests']) === 1
                && $body['requests'][0]['url'] === '/player/ping';
        });
        $this->assertSame(0, DB::table('seismo_telemetry')->count());
    }

    public function test_command_rejected_with_503_falls_back_to_database_buffer(): void
    {
        $this->app->make(ConsoleKernel::class)->rerouteSymfonyCommandEvents();

        Http::fake([
            'https://seismo.example.com/api/v1/commands' => Http::response(['error' => 'busy'], 503),
        ]);

        Artisan::command('league:sync', fn (): int => 0);

        $this->artisan('league:sync')->assertExitCode(0);

        $rows = DB::table('seismo_telemetry')->where('buffer_key', RedisTelemetryBuffer::commandsKey())->get();
        $this->assertCount(1, $rows);
        $this->assertSame('league:sync', json_decode($rows[0]->payload, true, flags: JSON_THROW_ON_ERROR)['command']);
    }
}
