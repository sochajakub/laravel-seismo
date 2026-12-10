<?php

declare(strict_types=1);

namespace Verti\Seismo\Console;

use Illuminate\Console\Command;
use Throwable;
use Verti\Seismo\Data\SeismoConfig;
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

                    if (count($ids) > 1) {
                        $aborted = $this->flushIndividually(
                            $ids,
                            $payloads,
                            $config,
                            $client,
                            $outbox,
                            $circuitBreaker,
                            $httpClient,
                            $sentTotal,
                        );

                        if ($aborted) {
                            return self::SUCCESS;
                        }

                        continue;
                    }

                    $this->logPermanentRejection($client, $result->httpStatus, $result->error, 1);
                    $outbox->deleteByIds($ids, $config);
                }

                if ($rows->count() < $config->outboxBatchSize) {
                    break;
                }
            }

            $this->info(sprintf('Flushed %d Seismo event(s).', $sentTotal));

            return self::SUCCESS;
        } catch (Throwable $e) {
            $client->logInternalWarning('seismo:flush failed safely: '.$e->getMessage());

            return self::SUCCESS;
        }
    }

    /**
     * @param  list<int>  $ids
     * @param  list<string>  $payloads
     */
    private function flushIndividually(
        array $ids,
        array $payloads,
        SeismoConfig $config,
        SeismoClient $client,
        OutboxRepository $outbox,
        CircuitBreaker $circuitBreaker,
        SeismoHttpClient $httpClient,
        int &$sentTotal,
    ): bool {
        foreach ($ids as $index => $id) {
            $result = $httpClient->sendRawSingle($payloads[$index], $config, $config->batchTimeout);

            if ($result->isSuccess()) {
                $circuitBreaker->recordSuccess($config);
                $outbox->deleteByIds([$id], $config);
                $sentTotal++;

                continue;
            }

            if ($result->isRetryable()) {
                $circuitBreaker->recordFailure($config);
                $outbox->incrementAttempts(array_slice($ids, $index), $config);
                $this->warn('Seismo API unavailable during individual fallback; aborting remaining events.');

                return true;
            }

            $this->logPermanentRejection($client, $result->httpStatus, $result->error, 1);
            $outbox->deleteByIds([$id], $config);
        }

        return false;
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

    private function logPermanentRejection(SeismoClient $client, ?int $status, ?string $error, int $count): void
    {
        $client->logInternalWarning(sprintf(
            'Dropping %d permanently rejected outbox event(s) (HTTP %s): %s',
            $count,
            $status ?? 'unknown',
            $error ?? 'permanent failure',
        ));
    }
}
