<?php

declare(strict_types=1);

namespace Verti\Seismo\Tests;

use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Verti\Seismo\Facades\Seismo;
use Verti\Seismo\Transport\CircuitBreaker;

final class ResilienceTest extends TestCase
{
    public function test_report_and_log_never_throw_even_when_http_cache_and_database_all_fail(): void
    {
        // 1. HTTP fails
        Http::fake([
            'https://seismo.example.com/*' => static function (): never {
                throw new ConnectionException('Seismo server unreachable');
            },
        ]);

        // 2. Cache / Redis fails
        $brokenCache = new class implements CacheFactory
        {
            public function store($name = null)
            {
                throw new RuntimeException('Redis connection refused');
            }
        };
        $this->app->instance(CircuitBreaker::class, new CircuitBreaker($brokenCache));

        // 3. Database / Outbox fails
        config()->set('seismo.outbox.table', 'missing_table_simulating_db_down');

        // Neither report() nor info() may propagate any exception.
        Seismo::report(new RuntimeException('Application exception during total outage'));
        Seismo::info('Application log during total outage', ['step' => 'checkout']);

        $this->assertTrue(true);
    }
}
