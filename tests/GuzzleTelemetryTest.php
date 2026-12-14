<?php

declare(strict_types=1);

namespace Verti\Seismo\Tests;

use Closure;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\ServerException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Promise;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\Utils;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\RequestInterface;
use Verti\Seismo\Breadcrumbs\BreadcrumbBuffer;
use Verti\Seismo\Telemetry\GuzzleTelemetryMiddleware;
use Verti\Seismo\Telemetry\RedisTelemetryBuffer;
use Verti\Seismo\Telemetry\TelemetryBuffer;
use Verti\Seismo\Tests\Support\InMemoryTelemetryBuffer;

final class GuzzleTelemetryTest extends TestCase
{
    private InMemoryTelemetryBuffer $buffer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->buffer = new InMemoryTelemetryBuffer;
        $this->app->instance(TelemetryBuffer::class, $this->buffer);
    }

    public function test_client_from_the_container_is_recorded_without_the_query_string(): void
    {
        $this->bindClient(static fn (): PromiseInterface => self::after(5, new Response(201)));

        $event = $this->handle(static function (): void {
            app(Client::class)->post('https://game.example.com/api/characters?token=secret');
        });

        $this->assertCount(1, $event['spans']);
        $this->assertSame('HTTP', $event['spans'][0]['type']);
        $this->assertSame('POST game.example.com/api/characters', $event['spans'][0]['label']);
        $this->assertSame(201, $event['spans'][0]['status']);
        $this->assertGreaterThanOrEqual(5.0, $event['spans'][0]['duration_ms']);
        $this->assertSame(1, $event['totals']['http_count']);
        $this->assertSame($event['spans'][0]['duration_ms'], $event['totals']['http_ms']);
    }

    public function test_client_created_by_the_container_with_its_own_config_is_recorded(): void
    {
        $event = $this->handle(static function (): void {
            app(Client::class, ['config' => [
                'handler' => HandlerStack::create(static fn (): PromiseInterface => self::after(0, new Response(200))),
                'base_uri' => 'https://apple.example.com',
            ]])->get('/v1/apps');
        });

        $this->assertSame(['GET apple.example.com/v1/apps'], array_column($event['spans'], 'label'));
    }

    public function test_parallel_calls_count_once_in_the_total_time(): void
    {
        $this->bindClient(static fn (): PromiseInterface => self::after(20, new Response(200)));

        $event = $this->handle(static function (): void {
            $client = app(Client::class);

            Utils::settle([
                $client->getAsync('https://dev.example.com/maintenance'),
                $client->getAsync('https://beta.example.com/maintenance'),
            ])->wait();

            usleep(5_000);
            $client->get('https://dev.example.com/later');
        });

        [$first, $second, $later] = $event['spans'];

        // The fake handler settles the calls one after another, so the second span contains the first one.
        $this->assertGreaterThanOrEqual(40.0, $second['duration_ms']);
        $this->assertSame(3, $event['totals']['http_count']);
        $this->assertEqualsWithDelta(
            max($first['offset_ms'] + $first['duration_ms'], $second['offset_ms'] + $second['duration_ms'])
                - min($first['offset_ms'], $second['offset_ms']) + $later['duration_ms'],
            $event['totals']['http_ms'],
            0.1,
        );
        $this->assertLessThanOrEqual($event['duration_ms'], $event['totals']['http_ms']);
    }

    /**
     * @return array<string, array{Closure(RequestInterface): \Throwable, ?int}>
     */
    public static function failures(): array
    {
        return [
            'no connection' => [static fn (RequestInterface $r): \Throwable => new ConnectException('timeout', $r), null],
            'error with a response' => [static fn (RequestInterface $r): \Throwable => new ServerException('down', $r, new Response(503)), 503],
        ];
    }

    /**
     * @param  Closure(RequestInterface): \Throwable  $failure
     */
    #[DataProvider('failures')]
    public function test_failed_call_is_recorded_and_the_caller_still_gets_the_exception(Closure $failure, ?int $status): void
    {
        $this->bindClient(static fn (RequestInterface $request): PromiseInterface => self::after(0, $failure($request)));
        $caught = null;

        $event = $this->handle(static function () use (&$caught): void {
            try {
                app(Client::class)->get('https://game.example.com/maintenance');
            } catch (\Throwable $e) {
                $caught = $e;
            }
        });

        $this->assertNotNull($caught);
        $this->assertContains($caught->getMessage(), ['timeout', 'down']);
        $this->assertCount(1, $event['spans']);
        $this->assertSame($status, $event['spans'][0]['status'] ?? null);
    }

    public function test_shared_handler_stack_records_a_call_once(): void
    {
        $stack = HandlerStack::create(static fn (): PromiseInterface => self::after(0, new Response(200)));
        $this->app->bind(Client::class, static fn (): Client => new Client(['handler' => $stack]));

        $event = $this->handle(static function (): void {
            app(Client::class);
            app(Client::class)->get('https://game.example.com/maintenance');
        });

        $this->assertSame(1, $event['totals']['http_count']);
    }

    public function test_laravel_http_client_is_still_recorded_once(): void
    {
        Http::fake(['https://game.example.com/*' => Http::response([], 200)]);

        $event = $this->handle(static function (): void {
            Http::get('https://game.example.com/maintenance');
        });

        $this->assertSame(1, $event['totals']['http_count']);
        $this->assertCount(1, $event['spans']);
    }

    public function test_calls_to_seismo_are_skipped(): void
    {
        $this->bindClient(static fn (): PromiseInterface => self::after(0, new Response(202)));

        $event = $this->handle(static function (): void {
            app(Client::class)->post('https://seismo.example.com/api/v1/ingest');
        });

        $this->assertSame(0, $event['totals']['http_count']);
    }

    public function test_disabled_seismo_leaves_the_call_alone(): void
    {
        config()->set('seismo.enabled', false);
        $this->bindClient(static fn (): PromiseInterface => self::after(0, new Response(204)));

        Route::get('/api/v1/plain', static fn () => response()->json([
            'status' => app(Client::class)->get('https://game.example.com/maintenance')->getStatusCode(),
        ]));

        $this->get('/api/v1/plain')->assertOk()->assertExactJson(['status' => 204]);
        $this->assertSame([], $this->buffer->decoded(RedisTelemetryBuffer::requestsKey()));
    }

    public function test_call_leaves_a_breadcrumb(): void
    {
        $this->bindClient(static fn (): PromiseInterface => self::after(0, new Response(200)));

        app(Client::class)->get('https://game.example.com/maintenance?key=secret');

        $messages = array_map(static fn ($item): string => $item->message, $this->app->make(BreadcrumbBuffer::class)->all());
        $this->assertContains('GET https://game.example.com/maintenance -> 200', $messages);
    }

    public function test_middleware_added_by_hand_records_the_client_of_an_sdk(): void
    {
        $event = $this->handle(static function (): void {
            $stack = HandlerStack::create(static fn (): PromiseInterface => self::after(0, new Response(200)));
            $stack->push(new GuzzleTelemetryMiddleware, GuzzleTelemetryMiddleware::NAME);

            (new Client(['handler' => $stack]))->post('https://fcm.example.com/send');
        });

        $this->assertSame(['POST fcm.example.com/send'], array_column($event['spans'], 'label'));
    }

    public function test_google_client_from_the_container_is_recorded(): void
    {
        $guzzle = new Client(['handler' => HandlerStack::create(static fn (): PromiseInterface => self::after(0, new Response(200)))]);
        $this->app->bind('Google\Client', static fn (): object => new class($guzzle)
        {
            public function __construct(private readonly Client $http) {}

            public function getHttpClient(): Client
            {
                return $this->http;
            }
        });

        $event = $this->handle(static function (): void {
            app('Google\Client')->getHttpClient()->get('https://play.example.com/purchases');
        });

        $this->assertSame(['GET play.example.com/purchases'], array_column($event['spans'], 'label'));
    }

    private function bindClient(callable $handler): void
    {
        $this->app->bind(Client::class, static fn (): Client => new Client(['handler' => HandlerStack::create($handler)]));
    }

    /**
     * @return array<string, mixed>
     */
    private function handle(Closure $action): array
    {
        Route::get('/api/v1/outgoing', static function () use ($action) {
            $action();

            return response()->json(['ok' => true]);
        });

        $this->get('/api/v1/outgoing')->assertOk();

        return $this->buffer->decoded(RedisTelemetryBuffer::requestsKey())[0];
    }

    /**
     * Settles only when waited for, like a cURL transfer.
     */
    private static function after(int $milliseconds, Response|\Throwable $result): PromiseInterface
    {
        $promise = new Promise(static function () use (&$promise, $milliseconds, $result): void {
            usleep($milliseconds * 1000);
            $result instanceof Response ? $promise->resolve($result) : $promise->reject($result);
        });

        return $promise;
    }
}
