<?php

declare(strict_types=1);

namespace Verti\Seismo\Tests;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\Response;
use Verti\Seismo\Facades\Seismo;
use Verti\Seismo\Telemetry\RedisTelemetryBuffer;
use Verti\Seismo\Telemetry\TelemetryBuffer;
use Verti\Seismo\Tests\Support\InMemoryTelemetryBuffer;

final class TerminatePhaseTest extends TestCase
{
    private InMemoryTelemetryBuffer $buffer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->buffer = new InMemoryTelemetryBuffer;
        $this->app->instance(TelemetryBuffer::class, $this->buffer);
    }

    public function test_span_from_terminating_has_the_terminate_phase_and_stays_out_of_duration_and_totals(): void
    {
        Route::get('/play', function () {
            DB::select('select 1 as before_response');

            $this->app->terminating(function (): void {
                usleep(150_000);
                DB::select('select 2 as after_response');
            });

            return response()->json(['ok' => true]);
        });

        $this->get('/play')->assertOk();

        $event = $this->onlyEvent();
        [$before, $after] = $event['spans'];

        $this->assertCount(2, $event['spans']);
        $this->assertSame('select 1 as before_response', $before['label']);
        $this->assertArrayNotHasKey('phase', $before);
        $this->assertSame('select 2 as after_response', $after['label']);
        $this->assertSame('terminate', $after['phase']);

        $this->assertIsFloat($event['terminate_ms']);
        $this->assertLessThan(150.0, $event['duration_ms']);
        $this->assertGreaterThanOrEqual(150.0, $event['terminate_ms']);
        $this->assertGreaterThanOrEqual($event['duration_ms'] + 150.0, $after['offset_ms'] + $after['duration_ms'] + 0.1);
        $this->assertLessThanOrEqual($event['duration_ms'] + $event['terminate_ms'] + 0.1, $after['offset_ms'] + $after['duration_ms']);
        $this->assertSame(1, $event['totals']['db_count']);
    }

    public function test_occurred_at_stays_the_time_of_the_response(): void
    {
        Route::get('/play', function () {
            $this->app->terminating(static fn () => usleep(150_000));

            return response()->json(['ok' => true]);
        });

        $this->get('/play')->assertOk();

        $sinceResponse = CarbonImmutable::parse($this->onlyEvent()['occurred_at'])->diffInMilliseconds(CarbonImmutable::now());
        $this->assertGreaterThanOrEqual(150.0, $sinceResponse);
    }

    public function test_every_way_of_running_code_after_the_response_is_collected(): void
    {
        Route::get('/play', static function () {
            AfterResponseJob::dispatch()->afterResponse();

            return response()->json(['ok' => true]);
        })->middleware(TerminableMiddleware::class);

        $this->get('/play')->assertOk();

        $event = $this->onlyEvent();

        $this->assertSame(
            ["select 'middleware'", "select 'job'", "select 'registered in terminate()'", "select 'registered in a callback'", 'Outer', 'Outer › Inner'],
            array_column($event['spans'], 'label'),
        );
        $this->assertSame(['terminate'], array_values(array_unique(array_column($event['spans'], 'phase'))));
        $this->assertSame(0, $event['totals']['db_count']);
    }

    public function test_octane_request_is_sent_once_and_does_not_leak_its_terminate_phase(): void
    {
        Route::get('/first', function () {
            $this->app->terminating(static function (): void {
                static $ran = false;

                if (! $ran) {
                    $ran = true;
                    DB::select('select 1 as after_first');
                }
            });

            return response()->json(['ok' => true]);
        });
        Route::get('/second', static fn () => response()->json(['ok' => true]));

        foreach (['/first', '/second'] as $path) {
            Event::dispatch('Laravel\Octane\Events\RequestReceived');
            $this->get($path)->assertOk();
            Event::dispatch('Laravel\Octane\Events\RequestTerminated');
        }

        $events = $this->buffer->decoded(RedisTelemetryBuffer::requestsKey());

        $this->assertSame(['/first', '/second'], array_column($events, 'route'));
        $this->assertSame(['select 1 as after_first'], array_column($events[0]['spans'], 'label'));
        $this->assertSame('terminate', $events[0]['spans'][0]['phase']);
        $this->assertSame([], $events[1]['spans']);
    }

    public function test_octane_request_is_sent_on_request_terminated_when_the_kernel_did_not_finish_it(): void
    {
        Route::get('/play', static fn () => response()->json(['ok' => true]));

        Event::dispatch('Laravel\Octane\Events\RequestReceived');
        $this->app->make(Kernel::class)->handle(Request::create('/play'));
        DB::select('select 1 as after_response');
        $this->assertSame([], $this->buffer->decoded(RedisTelemetryBuffer::requestsKey()));
        Event::dispatch('Laravel\Octane\Events\RequestTerminated');

        $event = $this->onlyEvent();
        $this->assertSame('terminate', $event['spans'][0]['phase']);
        $this->assertArrayHasKey('terminate_ms', $event);
    }

    public function test_request_handled_inside_another_one_does_not_take_its_spans(): void
    {
        Route::get('/inner', static fn () => response()->json(['ok' => true]));
        Route::get('/outer', function () {
            $this->app->make(Kernel::class)->handle(Request::create('/inner'));
            DB::select('select 1 as outer_before_response');
            $this->app->terminating(static fn () => DB::select('select 2 as outer_after_response'));

            return response()->json(['ok' => true]);
        });

        $this->get('/outer')->assertOk();

        [$inner, $outer] = $this->buffer->decoded(RedisTelemetryBuffer::requestsKey());

        $this->assertSame('/inner', $inner['route']);
        $this->assertSame([], $inner['spans']);
        $this->assertArrayNotHasKey('terminate_ms', $inner);
        $this->assertSame('/outer', $outer['route']);
        $this->assertSame(
            [['select 1 as outer_before_response', null], ['select 2 as outer_after_response', 'terminate']],
            array_map(static fn (array $span): array => [$span['label'], $span['phase'] ?? null], $outer['spans']),
        );
    }

    public function test_both_phases_share_the_limit_of_1000_spans(): void
    {
        Route::get('/heavy', function () {
            for ($i = 0; $i < 900; $i++) {
                DB::select('select 1');
            }

            $this->app->terminating(static function (): void {
                for ($i = 0; $i < 200; $i++) {
                    DB::select('select 2');
                }
            });

            return response()->json(['ok' => true]);
        });

        $this->get('/heavy')->assertOk();

        $event = $this->onlyEvent();
        $this->assertCount(1000, $event['spans']);
        $this->assertCount(100, array_filter($event['spans'], static fn (array $span): bool => isset($span['phase'])));
    }

    /**
     * @return array<string, mixed>
     */
    private function onlyEvent(): array
    {
        $events = $this->buffer->decoded(RedisTelemetryBuffer::requestsKey());
        $this->assertCount(1, $events);

        return $events[0];
    }
}

final class AfterResponseJob
{
    use Dispatchable;

    public function handle(): void
    {
        DB::select("select 'job'");
    }
}

final class TerminableMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        return $next($request);
    }

    public function terminate(): void
    {
        DB::select("select 'middleware'");

        app()->terminating(static function (): void {
            DB::select("select 'registered in terminate()'");

            app()->terminating(static function (): void {
                DB::select("select 'registered in a callback'");
                Seismo::step('Outer', static fn () => Seismo::step('Inner', static fn () => null));
            });
        });
    }
}
