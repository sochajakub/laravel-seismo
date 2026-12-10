<?php

declare(strict_types=1);

namespace Verti\Seismo\Breadcrumbs;

use Verti\Seismo\Data\BreadcrumbItem;

final class BreadcrumbBuffer
{
    private const int MAX_MESSAGE_BYTES = 1024;

    /** @var list<BreadcrumbItem> */
    private array $items = [];

    private float $startedAt;

    private int $maxItems;

    public function __construct(int $maxItems = 30)
    {
        $this->maxItems = max(1, $maxItems);
        $this->startedAt = microtime(true);
    }

    public function setMaxItems(int $maxItems): void
    {
        $this->maxItems = max(1, $maxItems);

        if (count($this->items) > $this->maxItems) {
            $this->items = array_slice($this->items, -$this->maxItems);
        }
    }

    public function record(string $type, string $message, ?float $durationMs = null): void
    {
        if (strlen($message) > self::MAX_MESSAGE_BYTES) {
            $message = mb_strcut($message, 0, self::MAX_MESSAGE_BYTES, 'UTF-8').'... [TRUNCATED]';
        }

        $this->items[] = new BreadcrumbItem(
            offsetMs: $this->currentOffsetMs(),
            type: strtoupper($type),
            message: $message,
            durationMs: $durationMs !== null ? round($durationMs, 1) : null,
        );

        if (count($this->items) > $this->maxItems) {
            array_shift($this->items);
        }
    }

    public function currentOffsetMs(): float
    {
        return round(max(0.0, (microtime(true) - $this->startedAt) * 1000.0), 1);
    }

    public function reset(?float $startedAt = null): void
    {
        $this->items = [];
        $this->startedAt = $startedAt ?? microtime(true);
    }

    /**
     * @return list<BreadcrumbItem>
     */
    public function all(): array
    {
        return $this->items;
    }

    public function count(): int
    {
        return count($this->items);
    }
}
