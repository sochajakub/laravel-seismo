<?php

declare(strict_types=1);

namespace Verti\Seismo\Tests;

use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use RuntimeException;
use Verti\Seismo\Collectors\EnvironmentCollector;
use Verti\Seismo\Facades\Seismo;
use Verti\Seismo\Outbox\OutboxRepository;
use Verti\Seismo\SeismoClient;

final class JsonContractTest extends TestCase
{
    public function test_exception_event_matches_ingest_v1_json_contract(): void
    {
        Http::fake([
            'https://seismo.example.com/api/v1/ingest' => Http::response(['status' => 'accepted'], 202),
        ]);

        $versionFile = sys_get_temp_dir().'/seismo-test-version-'.uniqid();
        file_put_contents($versionFile, "1.14.2\n");
        config()->set('seismo.version_file', $versionFile);
        $this->app->make(EnvironmentCollector::class)->clearVersionCache();

        Route::post('/api/v1/orders/buy', function () {
            DB::select('select 1 as ok');
            Seismo::report(new RuntimeException('Unable to acquire lock', 42), ['order_id' => 99412]);

            return response()->json(['ok' => true]);
        });

        try {
            $response = $this->withHeaders([
                'X-App-Platform' => 'iOS',
                'X-App-Version' => '2.48.3',
            ])->postJson('/api/v1/orders/buy', [
                'offer_id' => 99412,
                'expected_price' => 1450,
            ]);

            $response->assertOk();
        } finally {
            @unlink($versionFile);
        }

        $recorded = Http::recorded();
        $this->assertCount(1, $recorded);

        /** @var ClientRequest $clientRequest */
        $clientRequest = $recorded[0][0];

        $this->assertSame('POST', $clientRequest->method());
        $this->assertSame('https://seismo.example.com/api/v1/ingest', $clientRequest->url());
        $this->assertSame('test-seismo-api-key', $clientRequest->header('X-Seismo-Key')[0] ?? null);
        $this->assertSame('application/json', $clientRequest->header('Accept')[0] ?? null);

        $body = json_decode($clientRequest->body(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i',
            $body['event_id'],
        );
        $this->assertSame('exception', $body['type']);
        $this->assertSame('HTTP', $body['source']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}Z$/', $body['occurred_at']);
        $this->assertSame('Europe/Warsaw', $body['server_timezone']);
        $this->assertMatchesRegularExpression('/^[+-]\d{2}:\d{2}$/', $body['server_utc_offset']);
        $this->assertIsString($body['host']);
        $this->assertNotSame('', $body['host']);

        $this->assertSame(RuntimeException::class, $body['exception']['class']);
        $this->assertSame('Unable to acquire lock', $body['exception']['message']);
        $this->assertSame(42, $body['exception']['code']);
        $this->assertIsString($body['exception']['file']);
        $this->assertIsInt($body['exception']['line']);
        $this->assertIsArray($body['exception']['frames']);
        $this->assertNotEmpty($body['exception']['frames']);

        $firstFrame = $body['exception']['frames'][0];
        $this->assertArrayHasKey('file', $firstFrame);
        $this->assertArrayHasKey('line', $firstFrame);
        $this->assertArrayHasKey('class', $firstFrame);
        $this->assertArrayHasKey('function', $firstFrame);
        $this->assertFalse($firstFrame['is_vendor']);
        $this->assertIsArray($firstFrame['code_snippet']);
        $this->assertArrayHasKey((string) $firstFrame['line'], $firstFrame['code_snippet']);

        $this->assertIsArray($body['breadcrumbs']);
        $types = array_column($body['breadcrumbs'], 'type');
        $this->assertContains('ROUTE', $types);
        $this->assertContains('QUERY', $types);
        $this->assertSame('THROW', end($types));

        foreach ($body['breadcrumbs'] as $crumb) {
            $this->assertIsNumeric($crumb['offset_ms']);
            $this->assertIsString($crumb['type']);
            $this->assertIsString($crumb['message']);
            $this->assertArrayHasKey('duration_ms', $crumb);
        }

        $this->assertSame('1.14.2', $body['environment']['app_version']);
        $this->assertStringStartsWith('PHP '.PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION.' · ', $body['environment']['runtime']);
        $this->assertIsNumeric($body['environment']['peak_memory_mb']);

        $this->assertSame('POST', $body['request']['method']);
        $this->assertSame('/api/v1/orders/buy', $body['request']['endpoint']);
        $this->assertSame('iOS · X-App-Version 2.48.3', $body['request']['client']);
        $this->assertSame(['offer_id' => 99412, 'expected_price' => 1450], $body['request']['payload']);

        $this->assertSame(['order_id' => 99412], $body['context']);
    }

    public function test_empty_context_serializes_as_json_object(): void
    {
        Http::fake([
            'https://seismo.example.com/api/v1/ingest' => Http::response([], 202),
        ]);

        Seismo::report(new RuntimeException('Empty context test'));

        $recorded = Http::recorded();
        $this->assertCount(1, $recorded);
        $this->assertStringContainsString('"context":{}', $recorded[0][0]->body());
    }

    public function test_log_event_matches_ingest_v1_json_contract(): void
    {
        Http::fake([
            'https://seismo.example.com/api/v1/ingest' => Http::response([], 202),
        ]);

        $versionFile = sys_get_temp_dir().'/seismo-test-log-version-'.uniqid();
        file_put_contents($versionFile, '2.1.0');
        config()->set('seismo.version_file', $versionFile);
        $this->app->make(EnvironmentCollector::class)->clearVersionCache();

        try {
            Seismo::info('Matchmaking finished', [
                'pairs_matched' => 412,
                'unmatched' => 3,
            ]);
        } finally {
            @unlink($versionFile);
        }

        $recorded = Http::recorded();
        $this->assertCount(1, $recorded);

        $body = json_decode($recorded[0][0]->body(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame('log', $body['type']);
        $this->assertSame('INFO', $body['level']);
        $this->assertSame('CLI', $body['source']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}Z$/', $body['occurred_at']);
        $this->assertSame('Europe/Warsaw', $body['server_timezone']);
        $this->assertMatchesRegularExpression('/^[+-]\d{2}:\d{2}$/', $body['server_utc_offset']);
        $this->assertIsString($body['host']);
        $this->assertSame('Matchmaking finished', $body['message']);
        $this->assertSame(['pairs_matched' => 412, 'unmatched' => 3], $body['context']);
        $this->assertSame('2.1.0', $body['environment']['app_version']);
        $this->assertStringStartsWith('PHP '.PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION.' · ', $body['environment']['runtime']);
        $this->assertArrayNotHasKey('peak_memory_mb', $body['environment']);
        $this->assertArrayNotHasKey('request', $body);
        $this->assertArrayNotHasKey('breadcrumbs', $body);
    }

    public function test_custom_seismo_log_driver_forwards_logs(): void
    {
        Http::fake([
            'https://seismo.example.com/api/v1/ingest' => Http::response([], 202),
        ]);

        config()->set('logging.channels.seismo', [
            'driver' => 'seismo',
            'level' => 'warning',
        ]);

        Log::channel('seismo')->info('Should be filtered by level');
        Log::channel('seismo')->warning('Slow external response', ['duration_ms' => 4200]);

        $recorded = Http::recorded();
        $this->assertCount(1, $recorded);

        $body = json_decode($recorded[0][0]->body(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('log', $body['type']);
        $this->assertSame('WARN', $body['level']);
        $this->assertSame('Slow external response', $body['message']);
        $this->assertSame(['duration_ms' => 4200], $body['context']);
    }

    public function test_log_levels_are_normalized_to_ingest_v1_contract(): void
    {
        Http::fake([
            'https://seismo.example.com/api/v1/ingest' => Http::response([], 202),
        ]);

        Seismo::warning('Warn via helper');
        Seismo::log('WARNING', 'Warn via raw WARNING');
        Seismo::log('CRITICAL', 'Critical error');
        Seismo::log('ALERT', 'Alert error');
        Seismo::log('EMERGENCY', 'Emergency error');
        Seismo::log('NOTICE', 'Notice info');
        Seismo::log('DEBUG', 'Debug info');

        $levels = Http::recorded()
            ->map(static fn (array $pair): string => json_decode($pair[0]->body(), true, 512, JSON_THROW_ON_ERROR)['level'])
            ->all();

        $this->assertSame(['WARN', 'WARN', 'CRITICAL', 'ALERT', 'EMERGENCY', 'INFO', 'INFO'], $levels);
    }

    public function test_severe_log_levels_keep_their_names_via_helpers_and_log_channel(): void
    {
        Http::fake([
            'https://seismo.example.com/api/v1/ingest' => Http::response([], 202),
        ]);

        config()->set('logging.channels.seismo', [
            'driver' => 'seismo',
            'level' => 'error',
        ]);

        Seismo::error('Error via helper');
        Seismo::critical('Critical via helper');
        Seismo::alert('Alert via helper');
        Seismo::emergency('Emergency via helper');
        Log::channel('seismo')->error('Error via channel');
        Log::channel('seismo')->critical('Critical via channel');
        Log::channel('seismo')->alert('Alert via channel');
        Log::channel('seismo')->emergency('Emergency via channel');

        $levels = Http::recorded()
            ->map(static fn (array $pair): string => json_decode($pair[0]->body(), true, 512, JSON_THROW_ON_ERROR)['level'])
            ->all();

        $this->assertSame(
            ['ERROR', 'CRITICAL', 'ALERT', 'EMERGENCY', 'ERROR', 'CRITICAL', 'ALERT', 'EMERGENCY'],
            $levels,
        );
    }

    public function test_permanent_http_errors_are_not_saved_to_outbox(): void
    {
        Http::fake([
            'https://seismo.example.com/api/v1/ingest' => Http::response(['error' => 'invalid key'], 401),
        ]);

        Seismo::error('Webhook parse failed', ['provider' => 'acme']);

        $client = $this->app->make(SeismoClient::class);
        $outbox = $this->app->make(OutboxRepository::class);

        $this->assertSame(0, $outbox->count($client->config()));
    }

    public function test_dont_report_skips_configured_exceptions(): void
    {
        Http::fake();

        config()->set('seismo.dont_report', [RuntimeException::class]);

        Seismo::report(new RuntimeException('Ignored exception'));

        $this->assertCount(0, Http::recorded());
    }
}
