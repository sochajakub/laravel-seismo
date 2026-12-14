<?php

declare(strict_types=1);

namespace Verti\Seismo\Tests;

use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Verti\Seismo\Telemetry\RedisTelemetryBuffer;
use Verti\Seismo\Telemetry\TelemetryBuffer;
use Verti\Seismo\Tests\Support\InMemoryTelemetryBuffer;

final class ErrorResponseBodyTest extends TestCase
{
    private InMemoryTelemetryBuffer $buffer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->buffer = new InMemoryTelemetryBuffer;
        $this->app->instance(TelemetryBuffer::class, $this->buffer);
    }

    public function test_400_403_and_500_json_responses_are_attached_and_scrubbed(): void
    {
        Route::get('/api/v1/err-400', fn () => response()->json(['message' => 'Invalid offer', 'token' => 'secret-123'], 400));
        Route::get('/api/v1/err-403', fn () => response()->json(['message' => 'Admin access required'], 403));
        Route::get('/api/v1/err-500', fn () => response()->json(['message' => 'Server exploded', 'password' => 'hunter2'], 500));

        $e400 = $this->send(fn () => $this->get('/api/v1/err-400'));
        $e403 = $this->send(fn () => $this->get('/api/v1/err-403'));
        $e500 = $this->send(fn () => $this->get('/api/v1/err-500'));

        $this->assertSame(['body' => ['message' => 'Invalid offer', 'token' => '[REDACTED]']], $e400['response']);
        $this->assertSame(['body' => ['message' => 'Admin access required']], $e403['response']);
        $this->assertSame(['body' => ['message' => 'Server exploded', 'password' => '[REDACTED]']], $e500['response']);
    }

    public function test_plain_text_error_response_is_attached_and_truncated_to_8_kb(): void
    {
        Route::get('/api/v1/err-text', fn () => response('Forbidden: IP not allowed', 403, ['Content-Type' => 'text/plain']));
        Route::get('/api/v1/err-long', fn () => response(str_repeat('x', 12_000), 500, ['Content-Type' => 'text/html']));

        $textEvent = $this->send(fn () => $this->get('/api/v1/err-text'));
        $longEvent = $this->send(fn () => $this->get('/api/v1/err-long'));

        $this->assertSame(['body' => 'Forbidden: IP not allowed'], $textEvent['response']);
        $this->assertStringEndsWith('... [TRUNCATED]', $longEvent['response']['body']);
        $this->assertLessThanOrEqual(8192 + strlen('... [TRUNCATED]'), strlen($longEvent['response']['body']));
    }

    public function test_success_empty_and_streamed_responses_do_not_attach_response(): void
    {
        Route::get('/api/v1/ok-200', fn () => response()->json(['ok' => true], 200));
        Route::get('/api/v1/err-empty', fn () => response('', 403));
        Route::get('/api/v1/err-stream', fn () => new StreamedResponse(static function (): void {}, 500));

        $this->assertArrayNotHasKey('response', $this->send(fn () => $this->get('/api/v1/ok-200')));
        $this->assertArrayNotHasKey('response', $this->send(fn () => $this->get('/api/v1/err-empty')));
        $this->assertArrayNotHasKey('response', $this->send(fn () => $this->get('/api/v1/err-stream')));
    }

    public function test_4xx_follows_timeline_sample_rate_while_5xx_always_keeps_response(): void
    {
        config()->set('seismo.requests.timeline_sample_rate', 0.0);

        Route::get('/api/v1/sampled-403', fn () => response()->json(['message' => 'Forbidden'], 403));
        Route::get('/api/v1/forced-500', fn () => response()->json(['message' => 'Boom'], 500));

        $e403 = $this->send(fn () => $this->get('/api/v1/sampled-403'));
        $e500 = $this->send(fn () => $this->get('/api/v1/forced-500'));

        $this->assertArrayNotHasKey('spans', $e403);
        $this->assertArrayNotHasKey('response', $e403);
        $this->assertSame(['body' => ['message' => 'Boom']], $e500['response']);
    }

    /**
     * @param  callable(): mixed  $call
     * @return array<string, mixed>
     */
    private function send(callable $call): array
    {
        $before = count($this->buffer->decoded(RedisTelemetryBuffer::requestsKey()));
        $call();

        $events = $this->buffer->decoded(RedisTelemetryBuffer::requestsKey());
        $this->assertCount($before + 1, $events);

        return end($events);
    }
}
