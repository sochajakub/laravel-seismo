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

    public function test_invalid_utf8_bytes_are_substituted_instead_of_dropping_event(): void
    {
        Http::fake([
            'https://seismo.example.com/api/v1/ingest' => Http::response(['status' => 'accepted'], 202),
        ]);

        $binaryUuid = "\xB1\x31\xFF\xFE\x80";
        Seismo::report(
            new RuntimeException("SQLSTATE[23000]: Duplicate entry '{$binaryUuid}'"),
            ['raw_id' => $binaryUuid],
        );

        $recorded = Http::recorded();
        $this->assertCount(1, $recorded);

        $decoded = json_decode($recorded[0][0]->body(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('exception', $decoded['type']);
        $this->assertStringContainsString('Duplicate entry', $decoded['exception']['message']);
    }

    public function test_oversized_exception_message_and_query_breadcrumbs_are_truncated_within_256kb_limit(): void
    {
        Http::fake([
            'https://seismo.example.com/api/v1/ingest' => Http::response(['status' => 'accepted'], 202),
        ]);

        $hugeQuery = 'SELECT * FROM items WHERE id IN ('.str_repeat('?,', 150_000).'?)';
        Seismo::addBreadcrumb('QUERY', $hugeQuery, 12.5);

        $hugeMessage = str_repeat('X', 400_000);
        Seismo::report(new RuntimeException($hugeMessage));

        $recorded = Http::recorded();
        $this->assertCount(1, $recorded);

        $rawBody = $recorded[0][0]->body();
        $this->assertLessThanOrEqual(262144, strlen($rawBody));

        $decoded = json_decode($rawBody, true, 512, JSON_THROW_ON_ERROR);
        $this->assertStringEndsWith('... [TRUNCATED]', $decoded['exception']['message']);
        $this->assertStringEndsWith('... [TRUNCATED]', $decoded['breadcrumbs'][0]['message']);
    }
}
