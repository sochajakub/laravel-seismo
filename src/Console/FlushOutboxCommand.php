<?php

declare(strict_types=1);

namespace Verti\Seismo\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;
use Verti\Seismo\Outbox\OutboxRepository;
use Verti\Seismo\SeismoClient;
use Verti\Seismo\Transport\CircuitBreaker;
use Verti\Seismo\Transport\SeismoHttpClient;

final class FlushOutboxCommand extends Command
{
    protected $signature = 'seismo:flush';

    protected $description = 'Flush pending Seismo events from the outbox table.';

    public function handle(
        SeismoClient $client,
        OutboxRepository $outbox,
        CircuitBreaker $circuitBreaker,
        SeismoHttpClient $httpClient,
    ): int {
        try {
            $config = $client->config();

            if (! $config->isConfigured() || ! $config->outboxEnabled) {
                return self::SUCCESS;
            }

            $outbox->pruneExpired($config);
            $outbox->enforceMaxRows($config->outboxMaxRows, $config);

            $sentTotal = 0;

            while (true) {
                $rows = $outbox->fetchOldest($config->outboxBatchSize, $config);

                if ($rows->isEmpty()) {
                    break;
                }

                $batches = $this->partitionByByteLimit($rows->all());

                foreach ($batches as $batch) {
                    $ids = $batch['ids'];
                    $payloads = $batch['payloads'];

                    $result = $httpClient->sendBatch($payloads, $config);

                    if ($result->isSuccess()) {
                        $circuitBreaker->recordSuccess($config);
                        $outbox->deleteByIds($ids, $config);
                        $sentTotal += count($ids);

                        continue;
                    }

                    if ($result->isRetryable()) {
                        $circuitBreaker->recordFailure($config);
                        $outbox->incrementAttempts($ids, $config);
                        $this->warn('Seismo API unavailable during flush; aborting remaining batches.');

                        return self::SUCCESS;
                    }

                    $this->logPermanentRejection($result->httpStatus, $result->error, count($ids));
                    $outbox->deleteByIds($ids, $config);
                }

                if ($rows->count() < $config->outboxBatchSize) {
                    break;
                }
            }

            $this->info(sprintf('Flushed %d Seismo event(s).', $sentTotal));

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->logInternalError('seismo:flush failed safely: '.$e->getMessage());

            return self::SUCCESS;
        }
    }

    /**
     * @param  list<object{id: int|string, event_id: string, payload: string, attempts: int|string, created_at: string}>  $rows
     * @return list<array{ids: list<int>, payloads: list<string>}>
     */
    private function partitionByByteLimit(array $rows): array
    {
        $batches = [];
        $currentIds = [];
        $currentPayloads = [];
        $currentBytes = 14; // {"events":[]}

        foreach ($rows as $row) {
            $payload = (string) $row->payload;
            $payloadBytes = strlen($payload) + 1;

            if (
                $currentPayloads !== [] &&
                ($currentBytes + $payloadBytes > SeismoHttpClient::MAX_BATCH_BYTES || count($currentPayloads) >= SeismoHttpClient::MAX_BATCH_EVENTS)
            ) {
                $batches[] = ['ids' => $currentIds, 'payloads' => $currentPayloads];
                $currentIds = [];
                $currentPayloads = [];
                $currentBytes = 14;
            }

            $currentIds[] = (int) $row->id;
            $currentPayloads[] = $payload;
            $currentBytes += $payloadBytes;
        }

        if ($currentPayloads !== []) {
            $batches[] = ['ids' => $currentIds, 'payloads' => $currentPayloads];
        }

        return $batches;
    }

    private function logPermanentRejection(?int $status, ?string $error, int $count): void
    {
        $this->logInternalError(sprintf(
            'Dropping %d permanently rejected outbox event(s) (HTTP %s): %s',
            $count,
            $status ?? 'unknown',
            $error ?? 'permanent failure',
        ));
    }

    private function logInternalError(string $message): void
    {
        try {
            Log::warning('[Seismo] '.$message);
        } catch (Throwable) {
            @error_log('[Seismo] '.$message);
        }
    }
}
