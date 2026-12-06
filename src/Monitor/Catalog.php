<?php

namespace App\Monitor;

use App\Cache\StaleCache;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * Aggregates every catalog source through the disk cache (stale value kept when a source is down).
 */
final class Catalog
{
    /** @param iterable<CatalogSourceInterface> $sources */
    public function __construct(
        #[AutowireIterator('monitor.catalog_source')]
        private readonly iterable $sources,
        private readonly StaleCache $cache,
        #[Autowire(env: 'int:MONITOR_CATALOG_TTL')]
        private readonly int $ttl = 300,
    ) {
    }

    /** @return array<string, list<array<string, mixed>>> entries per source */
    public function load(): array
    {
        $catalog = [];
        foreach ($this->sources as $source) {
            $catalog[$source->name()] = $this->cache->get('catalog.' . $source->name(), $this->ttl, $source->load(...)) ?? [];
        }

        return $catalog;
    }

    /** @return array<string, string> */
    public function errors(): array
    {
        return $this->cache->errors();
    }
}
