<?php

declare(strict_types=1);

namespace Verti\Seismo\Tests;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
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
}
