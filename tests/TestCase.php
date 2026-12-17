<?php

declare(strict_types=1);

namespace Verti\Seismo\Tests;

use Orchestra\Testbench\TestCase as Orchestra;
use Verti\Seismo\Facades\Seismo;
use Verti\Seismo\SeismoServiceProvider;
use Verti\Seismo\Telemetry\OctaneWorkerState;

abstract class TestCase extends Orchestra
{
    protected function tearDown(): void
    {
        OctaneWorkerState::reset();

        parent::tearDown();
    }

    protected function getPackageProviders($app): array
    {
        return [
            SeismoServiceProvider::class,
        ];
    }

    protected function getPackageAliases($app): array
    {
        return [
            'Seismo' => Seismo::class,
        ];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);

        $app['config']->set('cache.default', 'array');

        $app['config']->set('seismo.enabled', true);
        $app['config']->set('seismo.endpoint', 'https://seismo.example.com');
        $app['config']->set('seismo.api_key', 'test-seismo-api-key');
        $app['config']->set('seismo.server_timezone', 'Europe/Warsaw');
    }

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
    }
}
