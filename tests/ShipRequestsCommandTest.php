<?php

declare(strict_types=1);

namespace Verti\Seismo\Tests;

use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Verti\Seismo\Telemetry\RedisTelemetryBuffer;
use Verti\Seismo\Telemetry\TelemetryBuffer;
use Verti\Seismo\Tests\Support\InMemoryTelemetryBuffer;

final class ShipRequestsCommandTest extends TestCase
{
    private InMemoryTelemetryBuffer $buffer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->buffer = new InMemoryTelemetryBuffer;
        $this->app->instance(TelemetryBuffer::class, $this->buffer);
    }

    public function test_202_removes_batch_from_buffer(): void
    {
        Http::fake([
            'https://seismo.example.com/api/v1/requests' => Http::response(['accepted' => 2], 202),
        ]);

        $key = RedisTelemetryBuffer::requestsKey();
        $this->buffer->push($key, '{"event_id":"req-1"}', 50000);
        $this->buffer->push($key, '{"event_id":"req-2"}', 50000);

        $this->artisan('seismo:ship-requests', ['--once' => true])->assertExitCode(0);

        $this->assertSame([], $this->buffer->peek($key, 10));
        Http::assertSentCount(1);
    }

    public function test_503_leaves_batch_in_buffer(): void
    {
        Http::fake([
            'https://seismo.example.com/api/v1/requests' => Http::response(['error' => 'buffer full'], 503),
        ]);

        $key = RedisTelemetryBuffer::requestsKey();
        $this->buffer->push($key, '{"event_id":"req-1"}', 50000);
        $this->buffer->push($key, '{"event_id":"req-2"}', 50000);

        $this->artisan('seismo:ship-requests', ['--once' => true])->assertExitCode(0);

        $this->assertCount(2, $this->buffer->peek($key, 10));
    }

    public function test_400_removes_batch_and_logs_seismo_error_message(): void
    {
        Log::spy();

        Http::fake([
            'https://seismo.example.com/api/v1/requests' => Http::response([
                'error' => 'requests[17]: status must be 100-599',
            ], 400),
        ]);

        $key = RedisTelemetryBuffer::requestsKey();
        $this->buffer->push($key, '{"event_id":"bad-1"}', 50000);

        $this->artisan('seismo:ship-requests', ['--once' => true])->assertExitCode(0);

        $this->assertSame([], $this->buffer->peek($key, 10));

        Log::shouldHaveReceived('warning')->withArgs(
            static fn (string $message): bool => str_contains($message, 'requests[17]: status must be 100-599'),
        );
    }

    public function test_413_splits_batch_in_half_and_ships_all_items(): void
    {
        $sentBatchSizes = [];

        Http::fake(function (HttpClientRequest $request) use (&$sentBatchSizes) {
            $body = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
            $count = count($body['requests']);
            $sentBatchSizes[] = $count;

            if ($count > 2) {
                return Http::response(['error' => 'too large'], 413);
            }

            return Http::response(['accepted' => $count], 202);
        });

        $key = RedisTelemetryBuffer::requestsKey();
        for ($i = 1; $i <= 4; $i++) {
            $this->buffer->push($key, sprintf('{"event_id":"req-%d"}', $i), 50000);
        }

        $this->artisan('seismo:ship-requests', ['--once' => true])->assertExitCode(0);

        $this->assertSame([4, 2, 2], $sentBatchSizes);
        $this->assertSame([], $this->buffer->peek($key, 10));
    }

    public function test_413_on_single_oversized_item_drops_it(): void
    {
        Log::spy();

        Http::fake([
            'https://seismo.example.com/api/v1/requests' => Http::response(['error' => 'payload too large'], 413),
        ]);

        $key = RedisTelemetryBuffer::requestsKey();
        $this->buffer->push($key, '{"event_id":"huge-1"}', 50000);

        $this->artisan('seismo:ship-requests', ['--once' => true])->assertExitCode(0);

        $this->assertSame([], $this->buffer->peek($key, 10));
        Log::shouldHaveReceived('warning')->withArgs(
            static fn (string $message): bool => str_contains($message, 'oversized'),
        );
    }

    public function test_ship_requests_also_ships_buffered_fallback_commands(): void
    {
        Http::fake([
            'https://seismo.example.com/api/v1/commands' => Http::response(['accepted' => 2], 202),
        ]);

        $commandsKey = RedisTelemetryBuffer::commandsKey();
        $this->buffer->push($commandsKey, '{"event_id":"cmd-1"}', 5000);
        $this->buffer->push($commandsKey, '{"event_id":"cmd-2"}', 5000);

        $this->artisan('seismo:ship-requests', ['--once' => true])->assertExitCode(0);

        $this->assertSame([], $this->buffer->peek($commandsKey, 10));
        Http::assertSent(static fn (HttpClientRequest $r): bool => $r->url() === 'https://seismo.example.com/api/v1/commands');
    }
}
