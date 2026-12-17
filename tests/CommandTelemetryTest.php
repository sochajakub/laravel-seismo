<?php

declare(strict_types=1);

namespace Verti\Seismo\Tests;

use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Symfony\Component\Console\Input\StringInput;
use Symfony\Component\Console\Output\NullOutput;
use Verti\Seismo\Facades\Seismo;
use Verti\Seismo\Telemetry\RedisTelemetryBuffer;
use Verti\Seismo\Telemetry\TelemetryBuffer;
use Verti\Seismo\Tests\Support\InMemoryTelemetryBuffer;

final class CommandTelemetryTest extends TestCase
{
    private InMemoryTelemetryBuffer $buffer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->buffer = new InMemoryTelemetryBuffer;
        $this->app->instance(TelemetryBuffer::class, $this->buffer);
        $this->app->make(ConsoleKernel::class)->rerouteSymfonyCommandEvents();
    }

    public function test_command_sends_valid_payload_immediately_to_commands_endpoint(): void
    {
        Http::fake([
            'https://seismo.example.com/api/v1/commands' => Http::response(['accepted' => 1], 202),
        ]);

        Artisan::command('league:close-day {--force}', function (): int {
            DB::select('select ? as day', [42]);

            return 0;
        });

        $this->artisan('league:close-day', ['--force' => true])->assertExitCode(0);

        Http::assertSent(function (HttpClientRequest $request): bool {
            if ($request->url() !== 'https://seismo.example.com/api/v1/commands') {
                return false;
            }

            if ($request->header('X-Seismo-Key') !== ['test-seismo-api-key']) {
                return false;
            }

            $body = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
            $this->assertArrayHasKey('commands', $body);
            $this->assertCount(1, $body['commands']);

            $cmd = $body['commands'][0];
            $this->assertSame('league:close-day', $cmd['command']);
            $this->assertStringContainsString('league:close-day', $cmd['line']);
            $this->assertSame(0, $cmd['exit_code']);
            $this->assertSame(1, $cmd['totals']['db_count']);
            $this->assertCount(1, $cmd['spans']);
            $this->assertSame('QUERY', $cmd['spans'][0]['type']);
            $this->assertSame('select ? as day', $cmd['spans'][0]['label']);
            $this->assertArrayHasKey('environment', $cmd);
            $this->assertArrayHasKey('memory_mb', $cmd);
            $this->assertArrayNotHasKey('context', $cmd);

            return true;
        });
    }

    public function test_command_context_is_merged_scrubbed_and_sent_in_payload(): void
    {
        Http::fake([
            'https://seismo.example.com/api/v1/commands' => Http::response(['accepted' => 1], 202),
        ]);

        Artisan::command('league:summarize', function (): int {
            Seismo::addContext([
                'pairs' => 2,
                'pairs_per_slot' => ['21:00' => 2],
                'api_key' => 'super-secret-value',
            ]);
            Seismo::addContext([
                'rejected' => ['no_opponent' => 1],
            ]);

            return 0;
        });

        $this->artisan('league:summarize')->assertExitCode(0);

        Http::assertSent(function (HttpClientRequest $request): bool {
            if ($request->url() !== 'https://seismo.example.com/api/v1/commands') {
                return false;
            }

            $body = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
            $cmd = $body['commands'][0];

            $this->assertSame('league:summarize', $cmd['command']);
            $this->assertSame([
                'pairs' => 2,
                'pairs_per_slot' => ['21:00' => 2],
                'api_key' => '[REDACTED]',
                'rejected' => ['no_opponent' => 1],
            ], $cmd['context']);

            return true;
        });
    }

    public function test_command_failing_with_exception_reports_exit_code_1(): void
    {
        Http::fake([
            'https://seismo.example.com/api/v1/commands' => Http::response(['accepted' => 1], 202),
        ]);

        Artisan::command('league:explode', function (): int {
            throw new RuntimeException('Boom inside command');
        });

        try {
            $this->artisan('league:explode');
            $this->fail('Expected exception was not thrown.');
        } catch (RuntimeException) {
            // Expected
        }

        Http::assertSent(function (HttpClientRequest $request): bool {
            if ($request->url() !== 'https://seismo.example.com/api/v1/commands') {
                return false;
            }

            $body = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);

            return $body['commands'][0]['command'] === 'league:explode'
                && $body['commands'][0]['exit_code'] === 1;
        });
    }

    public function test_ignored_commands_are_not_reported(): void
    {
        Http::fake([
            'https://seismo.example.com/api/v1/commands' => Http::response(['accepted' => 1], 202),
        ]);

        config()->set('seismo.commands.ignore', ['custom:daemon*']);

        $ignored = [
            'schedule:run',
            'schedule:work',
            'queue:work',
            'horizon',
            'horizon:work',
            'octane:start',
            'seismo:flush',
            'seismo:ship-requests',
            'custom:daemon-loop',
        ];

        $input = new StringInput('');
        $output = new NullOutput;

        foreach ($ignored as $name) {
            event(new CommandStarting($name, $input, $output));
            event(new CommandFinished($name, $input, $output, 0));
        }

        Http::assertNothingSent();
        $this->assertSame([], $this->buffer->decoded(RedisTelemetryBuffer::commandsKey()));
    }

    public function test_transient_503_buffers_command_in_redis_fallback(): void
    {
        Http::fake([
            'https://seismo.example.com/api/v1/commands' => Http::response(['error' => 'busy'], 503),
        ]);

        Artisan::command('league:sync', fn (): int => 0);

        $this->artisan('league:sync')->assertExitCode(0);

        $buffered = $this->buffer->decoded(RedisTelemetryBuffer::commandsKey());
        $this->assertCount(1, $buffered);
        $this->assertSame('league:sync', $buffered[0]['command']);
    }
}
