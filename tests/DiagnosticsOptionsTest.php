<?php

declare(strict_types=1);

namespace Verti\Seismo\Tests;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use InvalidArgumentException;
use PDOException;
use RuntimeException;
use Verti\Seismo\Facades\Seismo;

final class DiagnosticsOptionsTest extends TestCase
{
    public function test_query_bindings_disabled_by_default_redacts_exception_and_breadcrumbs(): void
    {
        Http::fake([
            'https://seismo.example.com/api/v1/ingest' => Http::response([], 202),
        ]);

        Route::get('/api/v1/query-default', function () {
            DB::select('select ? as val, ? as num', ['secret-val', 42]);

            $exception = new QueryException(
                'testing',
                'select * from users where email = ?',
                ['alice@example.com'],
                new PDOException('SQLSTATE[HY000]: General error'),
            );

            Seismo::report($exception);

            return response()->json(['ok' => true]);
        });

        $this->getJson('/api/v1/query-default')->assertOk();

        $body = json_decode(Http::recorded()[0][0]->body(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertStringContainsString('select * from users where email = ?', $body['exception']['message']);
        $this->assertStringNotContainsString('alice@example.com', $body['exception']['message']);

        $throwCrumb = end($body['breadcrumbs']);
        $this->assertSame('THROW', $throwCrumb['type']);
        $this->assertStringNotContainsString('alice@example.com', $throwCrumb['message']);

        $queryCrumbs = array_values(array_filter(
            $body['breadcrumbs'],
            static fn (array $crumb): bool => $crumb['type'] === 'QUERY',
        ));
        $this->assertCount(1, $queryCrumbs);
        $this->assertSame('select ? as val, ? as num', $queryCrumbs[0]['message']);
    }

    public function test_query_bindings_enabled_sends_full_query_exception_and_interpolates_breadcrumbs(): void
    {
        Http::fake([
            'https://seismo.example.com/api/v1/ingest' => Http::response([], 202),
        ]);

        config()->set('seismo.privacy.query_bindings', true);

        $longValue = str_repeat('a', 400);

        Route::get('/api/v1/query-bindings', function () use ($longValue) {
            DB::select('select ? as txt, ? as num, ? as flag, ? as empty_val', ['hello?world', 42, true, null]);
            DB::select('select :name as named_val', ['name' => 'bob']);
            DB::select('select ? as long_val', [$longValue]);

            $exception = new QueryException(
                'testing',
                'select * from users where email = ? and id = ?',
                ['alice@example.com', 7],
                new PDOException('SQLSTATE[HY000]: General error'),
            );

            Seismo::report($exception);

            return response()->json(['ok' => true]);
        });

        $this->getJson('/api/v1/query-bindings')->assertOk();

        $body = json_decode(Http::recorded()[0][0]->body(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertStringContainsString('alice@example.com', $body['exception']['message']);
        $this->assertStringContainsString('7', $body['exception']['message']);

        $throwCrumb = end($body['breadcrumbs']);
        $this->assertSame('THROW', $throwCrumb['type']);
        $this->assertStringContainsString('alice@example.com', $throwCrumb['message']);

        $queryCrumbs = array_values(array_filter(
            $body['breadcrumbs'],
            static fn (array $crumb): bool => $crumb['type'] === 'QUERY',
        ));
        $this->assertCount(3, $queryCrumbs);
        $this->assertSame("select 'hello?world' as txt, 42 as num, true as flag, NULL as empty_val", $queryCrumbs[0]['message']);
        $this->assertSame("select 'bob' as named_val", $queryCrumbs[1]['message']);
        $this->assertStringContainsString('... [TRUNCATED]', $queryCrumbs[2]['message']);
        $this->assertStringNotContainsString($longValue, $queryCrumbs[2]['message']);
    }

    public function test_request_headers_omitted_by_default(): void
    {
        Http::fake([
            'https://seismo.example.com/api/v1/ingest' => Http::response([], 202),
        ]);

        Route::get('/api/v1/headers-off', function () {
            Seismo::report(new RuntimeException('Headers disabled'));

            return response()->json(['ok' => true]);
        });

        $this->withHeaders([
            'X-Trace-Id' => 'trace-123',
            'Authorization' => 'Bearer secret',
        ])->getJson('/api/v1/headers-off')->assertOk();

        $body = json_decode(Http::recorded()[0][0]->body(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertArrayNotHasKey('headers', $body['request']);
    }

    public function test_request_headers_collected_and_redacted_when_enabled(): void
    {
        Http::fake([
            'https://seismo.example.com/api/v1/ingest' => Http::response([], 202),
        ]);

        config()->set('seismo.request.headers', true);

        Route::get('/api/v1/headers-on', function () {
            Seismo::report(new RuntimeException('Headers enabled'));

            return response()->json(['ok' => true]);
        });

        $this->withHeaders([
            'X-Trace-Id' => 'trace-999',
            'X-App-Platform' => 'iOS',
            'Authorization' => 'Bearer secret-bearer',
            'Cookie' => 'sid=secret-cookie',
            'Proxy-Authorization' => 'Basic c2VjcmV0',
            'X-Auth-Token' => 'secret-auth',
            'X-XSRF-Token' => 'secret-xsrf',
            'X-CSRF-Token' => 'secret-csrf',
            'X-Jwt-Token' => 'secret-jwt-via-scrub-fields',
            'X-Signature' => 'secret-sig-via-scrub-fields',
        ])->getJson('/api/v1/headers-on')->assertOk();

        $body = json_decode(Http::recorded()[0][0]->body(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertArrayHasKey('headers', $body['request']);
        $headers = $body['request']['headers'];

        $this->assertSame('trace-999', $headers['x-trace-id']);
        $this->assertSame('iOS', $headers['x-app-platform']);
        $this->assertSame('[REDACTED]', $headers['authorization']);
        $this->assertSame('[REDACTED]', $headers['cookie']);
        $this->assertSame('[REDACTED]', $headers['proxy-authorization']);
        $this->assertSame('[REDACTED]', $headers['x-auth-token']);
        $this->assertSame('[REDACTED]', $headers['x-xsrf-token']);
        $this->assertSame('[REDACTED]', $headers['x-csrf-token']);
        $this->assertSame('[REDACTED]', $headers['x-jwt-token']);
        $this->assertSame('[REDACTED]', $headers['x-signature']);

        $rawHeadersJson = json_encode($headers, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('secret-bearer', $rawHeadersJson);
        $this->assertStringNotContainsString('secret-cookie', $rawHeadersJson);
        $this->assertStringNotContainsString('secret-auth', $rawHeadersJson);
        $this->assertStringNotContainsString('secret-jwt-via-scrub-fields', $rawHeadersJson);
        $this->assertStringNotContainsString('secret-sig-via-scrub-fields', $rawHeadersJson);
    }

    public function test_request_headers_partial_config_keeps_default_redaction_and_supports_custom_list(): void
    {
        Http::fake([
            'https://seismo.example.com/api/v1/ingest' => Http::response([], 202),
        ]);

        // Simulate older published config where redact_headers key was not copied.
        config()->set('seismo.request', ['headers' => true]);
        config()->set('seismo.scrub_fields', []);

        Route::get('/api/v1/headers-partial', function () {
            Seismo::report(new RuntimeException('Partial config'));

            return response()->json(['ok' => true]);
        });

        $this->withHeaders([
            'Authorization' => 'Bearer must-still-redact',
            'X-Custom-Secret' => 'visible-until-configured',
        ])->getJson('/api/v1/headers-partial')->assertOk();

        $body = json_decode(Http::recorded()[0][0]->body(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('[REDACTED]', $body['request']['headers']['authorization']);
        $this->assertSame('visible-until-configured', $body['request']['headers']['x-custom-secret']);

        // Now configure custom redact_headers with mixed case.
        config()->set('seismo.request.redact_headers', ['X-Custom-Secret']);

        $this->withHeaders([
            'X-Custom-Secret' => 'now-redacted',
            'X-Trace-Id' => 'still-visible',
        ])->getJson('/api/v1/headers-partial')->assertOk();

        $body2 = json_decode(Http::recorded()[1][0]->body(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('[REDACTED]', $body2['request']['headers']['x-custom-secret']);
        $this->assertSame('still-visible', $body2['request']['headers']['x-trace-id']);
    }

    public function test_previous_exceptions_omitted_by_default(): void
    {
        Http::fake([
            'https://seismo.example.com/api/v1/ingest' => Http::response([], 202),
        ]);

        $root = new InvalidArgumentException('Root cause', 10);
        $outer = new RuntimeException('Outer failure', 20, $root);

        Seismo::report($outer);

        $body = json_decode(Http::recorded()[0][0]->body(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertArrayNotHasKey('previous', $body['exception']);
    }

    public function test_previous_exceptions_chain_collected_with_depth_limit_and_query_bindings_option(): void
    {
        Http::fake([
            'https://seismo.example.com/api/v1/ingest' => Http::response([], 202),
        ]);

        config()->set('seismo.exceptions.include_previous', true);
        config()->set('seismo.exceptions.max_previous_depth', 2);
        config()->set('seismo.privacy.query_bindings', false);

        $pdo = new PDOException('SQLSTATE[23000]: Integrity constraint violation');
        $queryEx = new QueryException(
            'testing',
            'insert into users (email) values (?)',
            ['dup@example.com'],
            $pdo,
        );
        $middle = new InvalidArgumentException('Middle wrapper', 5, $queryEx);
        $outer = new RuntimeException('Top failure', 1, $middle);

        Seismo::report($outer);

        $body = json_decode(Http::recorded()[0][0]->body(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertArrayHasKey('previous', $body['exception']);
        $this->assertCount(2, $body['exception']['previous']);

        $this->assertSame(InvalidArgumentException::class, $body['exception']['previous'][0]['class']);
        $this->assertSame('Middle wrapper', $body['exception']['previous'][0]['message']);
        $this->assertSame(5, $body['exception']['previous'][0]['code']);
        $this->assertIsString($body['exception']['previous'][0]['file']);
        $this->assertIsInt($body['exception']['previous'][0]['line']);

        $this->assertSame(QueryException::class, $body['exception']['previous'][1]['class']);
        $this->assertStringContainsString('insert into users (email) values (?)', $body['exception']['previous'][1]['message']);
        $this->assertStringNotContainsString('dup@example.com', $body['exception']['previous'][1]['message']);

        // Now enable query_bindings and verify previous QueryException includes bound values.
        config()->set('seismo.privacy.query_bindings', true);

        Seismo::report($outer);

        $body2 = json_decode(Http::recorded()[1][0]->body(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertStringContainsString('dup@example.com', $body2['exception']['previous'][1]['message']);
    }

    public function test_previous_key_omitted_when_enabled_but_exception_has_no_previous(): void
    {
        Http::fake([
            'https://seismo.example.com/api/v1/ingest' => Http::response([], 202),
        ]);

        config()->set('seismo.exceptions.include_previous', true);

        Seismo::report(new RuntimeException('Standalone exception'));

        $body = json_decode(Http::recorded()[0][0]->body(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertArrayNotHasKey('previous', $body['exception']);
    }
}
