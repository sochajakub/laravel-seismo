<?php

declare(strict_types=1);

namespace Verti\Seismo\Console;

use Illuminate\Console\Command;
use Throwable;
use Verti\Seismo\Data\DeliveryResult;
use Verti\Seismo\SeismoClient;
use Verti\Seismo\Telemetry\RedisTelemetryBuffer;
use Verti\Seismo\Telemetry\TelemetryBuffer;
use Verti\Seismo\Transport\SeismoHttpClient;

final class ShipRequestsCommand extends Command
{
    private const int MAX_BACKOFF_SECONDS = 30;

    protected $signature = 'seismo:ship-requests
        {--once : Drain currently buffered request and command batches once and exit}
        {--max-seconds=0 : Stop after this many seconds (0 = run continuously)}';

    protected $description = 'Ship buffered Seismo request and fallback command telemetry from Redis.';

    private bool $shouldStop = false;

    public function handle(
        SeismoClient $client,
        TelemetryBuffer $buffer,
        SeismoHttpClient $httpClient,
    ): int {
        try {
            $config = $client->config();

            if (! $config->isConfigured() || (! $config->requestsEnabled && ! $config->commandsEnabled && ! $config->jobsEnabled)) {
                return self::SUCCESS;
            }

            $once = (bool) $this->option('once');
            $maxSeconds = max(0, (int) $this->option('max-seconds'));
            $deadline = $maxSeconds > 0 ? microtime(true) + $maxSeconds : null;
            $backoffSeconds = 0;
            $this->shouldStop = false;

            $this->registerSignalHandlers();

            while (! $this->shouldStop) {
                if ($deadline !== null && microtime(true) >= $deadline) {
                    break;
                }

                $requestsOutcome = $config->requestsEnabled
                    ? $this->shipOneBatch(
                        key: RedisTelemetryBuffer::requestsKey(),
                        batchSize: $config->requestsBatchSize,
                        connection: $config->requestsRedisConnection,
                        sender: static fn (array $items): DeliveryResult => $httpClient->sendRequestsBatch($items, $config),
                        label: 'requests',
                        buffer: $buffer,
                        client: $client,
                    )
                    : 'empty';

                $commandsOutcome = $config->commandsEnabled
                    ? $this->shipOneBatch(
                        key: RedisTelemetryBuffer::commandsKey(),
                        batchSize: $config->commandsBatchSize,
                        connection: $config->commandsRedisConnection,
                        sender: static fn (array $items): DeliveryResult => $httpClient->sendCommandsBatch($items, $config, $config->batchTimeout),
                        label: 'commands',
                        buffer: $buffer,
                        client: $client,
                    )
                    : 'empty';

                $jobsOutcome = $config->jobsEnabled
                    ? $this->shipOneBatch(
                        key: RedisTelemetryBuffer::jobsKey(),
                        batchSize: $config->jobsBatchSize,
                        connection: $config->jobsRedisConnection,
                        sender: static fn (array $items): DeliveryResult => $httpClient->sendJobsBatch($items, $config),
                        label: 'jobs',
                        buffer: $buffer,
                        client: $client,
                    )
                    : 'empty';

                if ($requestsOutcome === 'retryable' || $commandsOutcome === 'retryable' || $jobsOutcome === 'retryable') {
                    if ($once) {
                        break;
                    }

                    $backoffSeconds = $backoffSeconds === 0 ? 1 : min(self::MAX_BACKOFF_SECONDS, $backoffSeconds * 2);
                    $this->sleepUntil($backoffSeconds, $deadline);

                    continue;
                }

                $backoffSeconds = 0;

                if ($requestsOutcome === 'empty' && $commandsOutcome === 'empty' && $jobsOutcome === 'empty') {
                    if ($once) {
                        break;
                    }

                    $this->sleepUntil(1, $deadline);
                }
            }

            return self::SUCCESS;
        } catch (Throwable $e) {
            $client->logInternalWarning('seismo:ship-requests failed safely: '.$e->getMessage());

            return self::SUCCESS;
        }
    }

    /**
     * @param  callable(list<string>): DeliveryResult  $sender
     * @return 'empty'|'handled'|'retryable'
     */
    private function shipOneBatch(
        string $key,
        int $batchSize,
        ?string $connection,
        callable $sender,
        string $label,
        TelemetryBuffer $buffer,
        SeismoClient $client,
    ): string {
        $items = $buffer->peek($key, $batchSize, $connection);

        if ($items === []) {
            return 'empty';
        }

        $chunkSize = count($items);

        while ($chunkSize > 0) {
            $chunk = array_slice($items, 0, $chunkSize);
            $result = $sender($chunk);

            if ($result->isSuccess()) {
                $buffer->trimLeft($key, $chunkSize, $connection);

                return 'handled';
            }

            if ($result->httpStatus === 413) {
                if ($chunkSize === 1) {
                    $client->logInternalWarning(sprintf(
                        'Dropping single oversized Seismo %s item (> 2 MB).',
                        $label,
                    ));
                    $buffer->trimLeft($key, 1, $connection);

                    return 'handled';
                }

                $chunkSize = intdiv($chunkSize, 2);

                continue;
            }

            if ($result->isRetryable()) {
                return 'retryable';
            }

            $client->logInternalWarning(sprintf(
                'Dropping %d permanently rejected Seismo %s item(s) (HTTP %s): %s',
                $chunkSize,
                $label,
                $result->httpStatus ?? 'unknown',
                $result->error ?? 'permanent failure',
            ));
            $buffer->trimLeft($key, $chunkSize, $connection);

            return 'handled';
        }

        return 'empty';
    }

    private function sleepUntil(int $seconds, ?float $deadline): void
    {
        if ($deadline !== null) {
            $remaining = $deadline - microtime(true);

            if ($remaining <= 0) {
                return;
            }

            $sleepSeconds = min((float) $seconds, $remaining);
            usleep((int) round($sleepSeconds * 1_000_000));

            return;
        }

        sleep($seconds);
    }

    private function registerSignalHandlers(): void
    {
        if (! function_exists('pcntl_async_signals') || ! function_exists('pcntl_signal')) {
            return;
        }

        pcntl_async_signals(true);

        if (defined('SIGTERM')) {
            pcntl_signal(SIGTERM, function (): void {
                $this->shouldStop = true;
            });
        }

        if (defined('SIGINT')) {
            pcntl_signal(SIGINT, function (): void {
                $this->shouldStop = true;
            });
        }
    }
}
