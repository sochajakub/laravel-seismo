<?php

declare(strict_types=1);

namespace Verti\Seismo\Transport;

use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Throwable;
use Verti\Seismo\Data\SeismoConfig;

final class CircuitBreaker
{
    public const string KEY_OPEN = 'seismo:circuit:open';

    public const string KEY_FAILURES = 'seismo:circuit:failures';

    private const int FAILURES_TTL_SECONDS = 60;

    public function __construct(
        private readonly CacheFactory $cache,
    ) {}

    public function isOpen(SeismoConfig $config): bool
    {
        try {
            return (bool) $this->store($config)->get(self::KEY_OPEN, false);
        } catch (Throwable) {
            return false;
        }
    }

    public function recordFailure(SeismoConfig $config): void
    {
        try {
            $store = $this->store($config);
            $failures = (int) $store->get(self::KEY_FAILURES, 0) + 1;
            $store->put(self::KEY_FAILURES, $failures, self::FAILURES_TTL_SECONDS);

            if ($failures >= $config->circuitBreakerFailureThreshold) {
                $store->put(self::KEY_OPEN, 1, $config->circuitBreakerCooldownSeconds);
            }
        } catch (Throwable) {
            // Silently degrade when cache/Redis is unavailable.
        }
    }

    public function recordSuccess(SeismoConfig $config): void
    {
        try {
            $store = $this->store($config);
            $store->forget(self::KEY_FAILURES);
            $store->forget(self::KEY_OPEN);
        } catch (Throwable) {
            // Silently degrade when cache/Redis is unavailable.
        }
    }

    private function store(SeismoConfig $config): CacheRepository
    {
        return $this->cache->store($config->circuitBreakerCacheStore);
    }
}
