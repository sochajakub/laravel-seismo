<?php

declare(strict_types=1);

namespace Verti\Seismo\Tests;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use PDOException;
use RuntimeException;
use Verti\Seismo\Facades\Seismo;

final class ScrubbingTest extends TestCase
{
    public function test_sensitive_fields_and_headers_are_scrubbed_and_query_strings_stripped(): void
    {
        Http::fake([
            'https://external.example.com/internal/promo*' => Http::response(['ok' => true], 200),
            'https://seismo.example.com/api/v1/ingest' => Http::response([], 202),
        ]);

        Route::post('/api/v1/auth/login', function () {
            DB::select('select ? as secret_binding', ['super-secret-db-binding']);
            Http::get('https://external.example.com/internal/promo?api_key=secret123&token=abc');

            Seismo::report(new RuntimeException('Auth failed'), [
                'nested' => [
                    'signature' => 'hmac-secret-sig',
                    'safe_value' => 'visible',
                ],
            ]);

            return response()->json(['ok' => true]);
        });

        $this->withHeaders([
            'Authorization' => 'Bearer super-secret-jwt-value',
            'X-Auth-Token' => 'secret-auth-token',
            'X-Jwt-Token' => 'secret-jwt-token',
            'X-Signature' => 'secret-hmac-signature',
            'Cookie' => 'session=secret-cookie',
        ])->postJson('/api/v1/auth/login', [
            'email' => 'user@example.com',
            'password' => 'my-plain-password',
            'nested' => [
                'token' => 'nested-token-value',
                'signature' => 'nested-sig-value',
                'amount' => 100,
            ],
        ])->assertOk();

        $ingestCalls = Http::recorded()
            ->filter(static fn (array $pair): bool => str_contains($pair[0]->url(), '/api/v1/ingest'))
            ->values();

        $this->assertCount(1, $ingestCalls);

        $rawBody = $ingestCalls[0][0]->body();
        $body = json_decode($rawBody, true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame('user@example.com', $body['request']['payload']['email']);
        $this->assertSame('[REDACTED]', $body['request']['payload']['password']);
        $this->assertSame('[REDACTED]', $body['request']['payload']['nested']['token']);
        $this->assertSame('[REDACTED]', $body['request']['payload']['nested']['signature']);
        $this->assertSame(100, $body['request']['payload']['nested']['amount']);

        $this->assertSame('[REDACTED]', $body['context']['nested']['signature']);
        $this->assertSame('visible', $body['context']['nested']['safe_value']);

        $sanitizedSectionsJson = json_encode([
            'request' => $body['request'],
            'breadcrumbs' => $body['breadcrumbs'],
            'context' => $body['context'],
        ], JSON_THROW_ON_ERROR);

        $this->assertStringNotContainsString('super-secret-jwt-value', $sanitizedSectionsJson);
        $this->assertStringNotContainsString('secret-auth-token', $sanitizedSectionsJson);
        $this->assertStringNotContainsString('secret-jwt-token', $sanitizedSectionsJson);
        $this->assertStringNotContainsString('secret-hmac-signature', $sanitizedSectionsJson);
        $this->assertStringNotContainsString('secret-cookie', $sanitizedSectionsJson);
        $this->assertStringNotContainsString('super-secret-db-binding', $sanitizedSectionsJson);
        $this->assertStringNotContainsString('secret123', $sanitizedSectionsJson);

        $httpCrumbs = array_values(array_filter(
            $body['breadcrumbs'],
            static fn (array $crumb): bool => $crumb['type'] === 'HTTP',
        ));
        $this->assertCount(1, $httpCrumbs);
        $this->assertSame('GET https://external.example.com/internal/promo -> 200', $httpCrumbs[0]['message']);

        $queryCrumbs = array_values(array_filter(
            $body['breadcrumbs'],
            static fn (array $crumb): bool => $crumb['type'] === 'QUERY',
        ));
        $this->assertCount(1, $queryCrumbs);
        $this->assertSame('select ? as secret_binding', $queryCrumbs[0]['message']);
    }

    public function test_query_exception_redacts_bound_values_in_message_and_throw_breadcrumb(): void
    {
        Http::fake([
            'https://seismo.example.com/api/v1/ingest' => Http::response([], 202),
        ]);

        $exception = new QueryException(
            'testing',
            'select * from users where email = ? and reset_token = ?',
            ['alice@example.com', 'secret-reset-tok-999'],
            new PDOException('SQLSTATE[HY000]: General error'),
        );

        Seismo::report($exception);

        $recorded = Http::recorded();
        $this->assertCount(1, $recorded);

        $body = json_decode($recorded[0][0]->body(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertStringContainsString('select * from users where email = ? and reset_token = ?', $body['exception']['message']);
        $this->assertStringNotContainsString('alice@example.com', $body['exception']['message']);
        $this->assertStringNotContainsString('secret-reset-tok-999', $body['exception']['message']);

        $throwCrumb = end($body['breadcrumbs']);
        $this->assertSame('THROW', $throwCrumb['type']);
        $this->assertStringNotContainsString('alice@example.com', $throwCrumb['message']);
        $this->assertStringNotContainsString('secret-reset-tok-999', $throwCrumb['message']);
    }

    public function test_route_template_hides_url_tokens_and_short_scrub_fields_match_by_segment(): void
    {
        Http::fake([
            'https://seismo.example.com/api/v1/ingest' => Http::response([], 202),
        ]);

        Route::post('/reset-password/{token}', function () {
            Seismo::report(new RuntimeException('Reset failed'));

            return response()->json(['ok' => true]);
        });

        $this->postJson('/reset-password/super-secret-url-token-xyz', [
            'user_pin' => '1234',
            'otp' => '999888',
            'iban' => 'PL61109010140000071219812874',
            'shipping_address' => 'Main St 1',
        ])->assertOk();

        $body = json_decode(Http::recorded()[0][0]->body(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame('/reset-password/{token}', $body['request']['endpoint']);
        $this->assertSame('[REDACTED]', $body['request']['payload']['user_pin']);
        $this->assertSame('[REDACTED]', $body['request']['payload']['otp']);
        $this->assertSame('[REDACTED]', $body['request']['payload']['iban']);
        $this->assertSame('Main St 1', $body['request']['payload']['shipping_address']);

        $routeCrumbs = array_values(array_filter(
            $body['breadcrumbs'],
            static fn (array $crumb): bool => $crumb['type'] === 'ROUTE',
        ));
        $this->assertSame('POST /reset-password/{token}', $routeCrumbs[0]['message']);
    }

    public function test_insecure_http_endpoint_is_rejected_except_localhost(): void
    {
        Http::fake([
            '*' => Http::response([], 202),
        ]);

        config()->set('seismo.endpoint', 'http://seismo.example.com');
        Seismo::info('Should not send over plaintext HTTP');
        $this->assertCount(0, Http::recorded());

        config()->set('seismo.endpoint', 'http://127.0.0.1:8080');
        Seismo::info('Localhost HTTP allowed for dev');
        $this->assertCount(1, Http::recorded());
    }
}
