<?php

declare(strict_types=1);

namespace Verti\Seismo\Tests;

use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Verti\Seismo\SeismoClient;
use Verti\Seismo\Telemetry\RedisTelemetryBuffer;
use Verti\Seismo\Telemetry\TelemetryBuffer;
use Verti\Seismo\Tests\Support\InMemoryTelemetryBuffer;

final class TelemetryTogglesTest extends TestCase
{
    private InMemoryTelemetryBuffer $buffer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->buffer = new InMemoryTelemetryBuffer;
        $this->app->instance(TelemetryBuffer::class, $this->buffer);
        $this->app->make(ConsoleKernel::class)->rerouteSymfonyCommandEvents();

        Route::get('/toggle-check', static fn () => response('ok', 200));
        Artisan::command('toggle:check', fn (): int => 0);
    }

    public function test_both_requests_and_commands_are_enabled_by_default(): void
    {
        $config = $this->app->make(SeismoClient::class)->config();

        $this->assertTrue($config->requestsEnabled);
        $this->assertTrue($config->commandsEnabled);
        $this->assertTrue($config->isRequestsConfigured());
        $this->assertTrue($config->isCommandsConfigured());
    }

    public function test_can_disable_requests_while_keeping_commands_enabled(): void
    {
        config()->set('seismo.requests.enabled', false);
        config()->set('seismo.commands.enabled', true);

        Http::fake([
            'https://seismo.example.com/api/v1/commands' => Http::response(['accepted' => 1], 202),
        ]);

        $this->get('/toggle-check')->assertOk();
        $this->artisan('toggle:check')->assertExitCode(0);

        $this->assertSame([], $this->buffer->decoded(RedisTelemetryBuffer::requestsKey()));
        Http::assertSentCount(1);
    }

    public function test_can_disable_commands_while_keeping_requests_enabled(): void
    {
        config()->set('seismo.requests.enabled', true);
        config()->set('seismo.commands.enabled', false);

        Http::fake([
            'https://seismo.example.com/api/v1/commands' => Http::response(['accepted' => 1], 202),
        ]);

        $this->get('/toggle-check')->assertOk();
        $this->artisan('toggle:check')->assertExitCode(0);

        $this->assertCount(1, $this->buffer->decoded(RedisTelemetryBuffer::requestsKey()));
        Http::assertNothingSent();
    }

    public function test_can_disable_both_requests_and_commands(): void
    {
        config()->set('seismo.requests.enabled', false);
        config()->set('seismo.commands.enabled', false);

        Http::fake();

        $this->get('/toggle-check')->assertOk();
        $this->artisan('toggle:check')->assertExitCode(0);

        $this->assertSame([], $this->buffer->decoded(RedisTelemetryBuffer::requestsKey()));
        Http::assertNothingSent();
    }
}
