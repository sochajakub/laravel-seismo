<?php

declare(strict_types=1);

namespace Verti\Seismo\Outbox;

use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Verti\Seismo\Data\EventPayload;
use Verti\Seismo\Data\SeismoConfig;

final class OutboxRepository
{
    public function __construct(
        private readonly ConnectionResolverInterface $db,
    ) {}

    public function store(EventPayload $payload, SeismoConfig $config): bool
    {
        $currentCount = $this->count($config);

        if ($currentCount >= $config->outboxMaxRows) {
            if ($payload->type === 'log' && in_array($payload->level, ['INFO', 'DEBUG'], true)) {
                return false;
            }

            $this->enforceMaxRows(max(0, $config->outboxMaxRows - 1), $config);
        }

        $this->table($config)->insert([
            'event_id' => $payload->eventId,
            'payload' => $payload->toJson(),
            'attempts' => 0,
            'created_at' => CarbonImmutable::now('UTC')->format('Y-m-d H:i:s'),
        ]);

        return true;
    }

    /**
     * @return Collection<int, object{id: int|string, event_id: string, payload: string, attempts: int|string, created_at: string}>
     */
    public function fetchOldest(int $limit, SeismoConfig $config): Collection
    {
        $boundedLimit = max(1, min(100, $limit));

        return $this->table($config)
            ->select(['id', 'event_id', 'payload', 'attempts', 'created_at'])
            ->orderBy('id')
            ->limit($boundedLimit)
            ->get();
    }

    /**
     * @param  list<int>  $ids
     */
    public function deleteByIds(array $ids, SeismoConfig $config): int
    {
        if ($ids === []) {
            return 0;
        }

        return $this->table($config)
            ->whereIn('id', $ids)
            ->delete();
    }

    /**
     * @param  list<int>  $ids
     */
    public function incrementAttempts(array $ids, SeismoConfig $config): int
    {
        if ($ids === []) {
            return 0;
        }

        return $this->table($config)
            ->whereIn('id', $ids)
            ->increment('attempts');
    }

    public function pruneExpired(SeismoConfig $config): int
    {
        $cutoff = CarbonImmutable::now('UTC')
            ->subHours($config->outboxTtlHours)
            ->format('Y-m-d H:i:s');

        return $this->table($config)
            ->where('created_at', '<', $cutoff)
            ->orWhere('attempts', '>=', $config->outboxMaxAttempts)
            ->delete();
    }

    public function enforceMaxRows(int $maxRows, SeismoConfig $config): int
    {
        $currentCount = $this->count($config);
        $excess = $currentCount - max(0, $maxRows);

        if ($excess <= 0) {
            return 0;
        }

        $idsToDelete = $this->table($config)
            ->orderBy('id')
            ->limit($excess)
            ->pluck('id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();

        return $this->deleteByIds($idsToDelete, $config);
    }

    public function count(SeismoConfig $config): int
    {
        return $this->table($config)->count();
    }

    private function table(SeismoConfig $config): Builder
    {
        return $this->db->connection($config->outboxConnection)->table($config->outboxTable);
    }
}
