<?php

declare(strict_types=1);

namespace Verti\Seismo\Telemetry;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder;
use Throwable;

/**
 * Buffer for apps without Redis: rows live on the outbox DB connection; the Redis connection argument is ignored.
 */
final class DatabaseTelemetryBuffer implements TelemetryBuffer
{
    public function __construct(
        private readonly ConnectionResolverInterface $db,
        private readonly Repository $config,
    ) {}

    public function push(string $key, string $jsonPayload, int $maxItems, ?string $connection = null): bool
    {
        try {
            $this->table()->insert([
                'buffer_key' => $key,
                'payload' => $jsonPayload,
            ]);

            $cutoffId = $this->table()
                ->where('buffer_key', $key)
                ->orderByDesc('id')
                ->offset(max(1, $maxItems))
                ->limit(1)
                ->value('id');

            if ($cutoffId !== null) {
                $this->table()
                    ->where('buffer_key', $key)
                    ->where('id', '<=', $cutoffId)
                    ->delete();
            }

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @return list<string>
     */
    public function peek(string $key, int $limit, ?string $connection = null): array
    {
        if ($limit <= 0) {
            return [];
        }

        try {
            return $this->table()
                ->where('buffer_key', $key)
                ->orderBy('id')
                ->limit($limit)
                ->pluck('payload')
                ->filter(static fn (mixed $item): bool => is_string($item) && $item !== '')
                ->values()
                ->all();
        } catch (Throwable) {
            return [];
        }
    }

    public function trimLeft(string $key, int $count, ?string $connection = null): void
    {
        if ($count <= 0) {
            return;
        }

        try {
            $ids = $this->table()
                ->where('buffer_key', $key)
                ->orderBy('id')
                ->limit($count)
                ->pluck('id')
                ->all();

            if ($ids !== []) {
                $this->table()->whereIn('id', $ids)->delete();
            }
        } catch (Throwable) {
            // Silently ignore database errors.
        }
    }

    private function table(): Builder
    {
        $connection = $this->config->get('seismo.outbox.connection');

        return $this->db
            ->connection(is_string($connection) && $connection !== '' ? $connection : null)
            ->table((string) $this->config->get('seismo.telemetry.table', 'seismo_telemetry'));
    }
}
