<?php

declare(strict_types=1);

namespace Verti\Seismo\Tests;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use RuntimeException;
use Verti\Seismo\Facades\Seismo;
use Verti\Seismo\Telemetry\RedisTelemetryBuffer;
use Verti\Seismo\Telemetry\TelemetryBuffer;
use Verti\Seismo\Telemetry\TelemetrySession;
use Verti\Seismo\Tests\Support\InMemoryTelemetryBuffer;

final class StepTelemetryTest extends TestCase
{
    private InMemoryTelemetryBuffer $buffer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->buffer = new InMemoryTelemetryBuffer;
        $this->app->instance(TelemetryBuffer::class, $this->buffer);
    }

    public function test_steps_are_sent_in_start_order_with_nested_labels_and_cover_their_queries(): void
    {
        Route::get('/api/v1/steps', function () {
            $user = Seismo::step('Auth', function () {
                DB::select('select 1');

                return Seismo::step('UserFetching', function () {
                    usleep(2_000);
                    DB::select('select 2');

                    return 'player';
                });
            });

            DB::select('select 3');

            return response()->json(['user' => $user]);
        });

        $this->get('/api/v1/steps')->assertOk()->assertJson(['user' => 'player']);

        $spans = $this->buffer->decoded(RedisTelemetryBuffer::requestsKey())[0]['spans'];

        $this->assertSame(
            [['STEP', 'Auth'], ['QUERY', 'select 1'], ['STEP', 'Auth › UserFetching'], ['QUERY', 'select 2'], ['QUERY', 'select 3']],
            array_map(static fn (array $s): array => [$s['type'], $s['label']], $spans),
        );

        [$auth, , $fetching, $inner, $outer] = $spans;
        $this->assertGreaterThanOrEqual(2.0, $fetching['duration_ms']);
        $this->assertGreaterThanOrEqual($fetching['duration_ms'], $auth['duration_ms']);
        $this->assertLessThanOrEqual($inner['offset_ms'], $fetching['offset_ms']);
        $this->assertLessThanOrEqual($outer['offset_ms'], round($auth['offset_ms'] + $auth['duration_ms'], 2));
        $this->assertArrayNotHasKey('result', $auth);
    }

    public function test_step_is_closed_when_the_callback_throws(): void
    {
        Route::get('/api/v1/locked', function () {
            try {
                Seismo::step('Locker', static function (): never {
                    usleep(1_000);

                    throw new RuntimeException('lock timeout');
                });
            } catch (RuntimeException) {
            }

            return response()->json(Seismo::step('After', static fn (): array => ['ok' => true]), 423);
        });

        $this->get('/api/v1/locked')->assertStatus(423);

        $spans = $this->buffer->decoded(RedisTelemetryBuffer::requestsKey())[0]['spans'];
        $this->assertSame(['Locker', 'After'], array_column($spans, 'label'));
        $this->assertGreaterThanOrEqual(1.0, $spans[0]['duration_ms']);
    }

    public function test_step_runs_the_callback_without_a_span_when_telemetry_is_off(): void
    {
        $this->app['config']->set('seismo.enabled', false);

        Route::get('/api/v1/off', static fn () => response(Seismo::step('Auth', static fn (): string => 'ran')));

        $this->get('/api/v1/off')->assertOk()->assertSee('ran');
        $this->assertSame([], $this->buffer->decoded(RedisTelemetryBuffer::requestsKey()));
    }

    public function test_steps_past_the_span_limit_are_dropped_without_breaking_the_open_step(): void
    {
        $session = new TelemetrySession(microtime(true), maxSpans: 1);
        $session->startStep('Outer');
        $session->startStep('Inner');
        $session->finishStep();
        $session->finishStep();

        $this->assertSame(['Outer'], array_map(static fn ($s): string => $s->label, $session->spans()));
    }
}
