<?php

declare(strict_types=1);

namespace Verti\Seismo\Tests;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Verti\Seismo\Facades\Seismo;
use Verti\Seismo\Outbox\OutboxRepository;
use Verti\Seismo\SeismoClient;
use Verti\Seismo\Transport\CircuitBreaker;

final class CircuitBreakerAndOutboxTest extends TestCase
{
    public function test_circuit_opens_after_3_timeouts_skips_http_and_retries_after_cooldown(): void
    {
        $attempts = 0;

        Http::fake([
            'https://seismo.example.com/api/v1/ingest' => function () use (&$attempts) {
                $attempts++;

                if ($attempts <= 3) {
                    throw new ConnectionException('Connection timed out');
                }

                return Http::response(['status' => 'accepted'], 202);
            },
        ]);

        // 3 consecutive timeouts open the circuit breaker and persist all 3 to outbox.
        Seismo::report(new RuntimeException('Timeout 1'));
        Seismo::report(new RuntimeException('Timeout 2'));
        Seismo::report(new RuntimeException('Timeout 3'));

        $client = $this->app->make(SeismoClient::class);
        $circuit = $this->app->make(CircuitBreaker::class);
        $outbox = $this->app->make(OutboxRepository::class);

        $this->assertSame(3, $attempts);
        $this->assertTrue($circuit->isOpen($client->config()));
        $this->assertSame(3, $outbox->count($client->config()));

        // 4th event must NOT execute any HTTP call and must go straight to outbox.
        Seismo::report(new RuntimeException('Skipped HTTP while circuit open'));

        $this->assertSame(3, $attempts);
        $this->assertSame(4, $outbox->count($client->config()));

        // Advance time past the 30-second cooldown; 5th event retries HTTPS and succeeds.
        $this->travel(31)->seconds();

        $this->assertFalse($circuit->isOpen($client->config()));

        Seismo::report(new RuntimeException('Recovered after cooldown'));

        $this->assertSame(4, $attempts);
        $this->assertFalse($circuit->isOpen($client->config()));
        $this->assertSame(4, $outbox->count($client->config()));
    }
}
