<?php

namespace App\Monitor;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * A source of services to check that needs a database (or another slow backend).
 * Results are kept in the disk cache by Catalog, so /monitor/run does not hit the database every time.
 */
#[AutoconfigureTag('monitor.catalog_source')]
interface CatalogSourceInterface
{
    /** Stable identifier used as cache key. */
    public function name(): string;

    /** @return list<array<string, mixed>> JSON-serialisable entries */
    public function load(): array;
}
