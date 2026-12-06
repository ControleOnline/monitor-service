<?php

namespace App\Cache;

use Psr\Log\LoggerInterface;
use Symfony\Component\Cache\Adapter\AdapterInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Disk cache that keeps the last good value forever and only refreshes it when its TTL expired.
 * If the refresh fails (database down, timeout...), the stale value is served and the error recorded,
 * so the monitor keeps working without its databases.
 */
final class StaleCache
{
    /** @var array<string, string> last refresh error per key, for the run summary */
    private array $errors = [];

    public function __construct(
        #[Autowire(service: 'monitor.disk_cache')]
        private readonly AdapterInterface $pool,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @template T
     * @param callable(): T $loader
     * @return T|null null only when the loader fails and nothing was ever cached
     */
    public function get(string $key, int $ttl, callable $loader, bool $forceRefresh = false): mixed
    {
        $item = $this->pool->getItem($this->normalize($key));
        $entry = $item->isHit() ? $item->get() : null;
        $fresh = is_array($entry) && ($entry['storedAt'] + $ttl) > time();

        if ($fresh && !$forceRefresh) {
            return $entry['value'];
        }

        try {
            $value = $loader();
        } catch (\Throwable $e) {
            // Never log the exception message verbatim: DSNs can leak credentials in driver errors.
            $this->errors[$key] = $e::class;
            $this->logger->warning('Cache refresh failed, serving stale value.', ['key' => $key, 'error' => $e::class]);

            return is_array($entry) ? $entry['value'] : null;
        }

        unset($this->errors[$key]);
        $item->set(['storedAt' => time(), 'value' => $value]);
        $this->pool->save($item);

        return $value;
    }

    /** Stores a freshly read value (e.g. after an explicit connection test). */
    public function put(string $key, mixed $value): void
    {
        $item = $this->pool->getItem($this->normalize($key));
        $item->set(['storedAt' => time(), 'value' => $value]);
        $this->pool->save($item);
        unset($this->errors[$key]);
    }

    public function storedAt(string $key): ?int
    {
        $item = $this->pool->getItem($this->normalize($key));

        return $item->isHit() && is_array($item->get()) ? $item->get()['storedAt'] : null;
    }

    public function delete(string $key): void
    {
        $this->pool->deleteItem($this->normalize($key));
    }

    /** @return array<string, string> */
    public function errors(): array
    {
        return $this->errors;
    }

    private function normalize(string $key): string
    {
        return preg_replace('/[^A-Za-z0-9_.]/', '_', $key) . '.' . substr(hash('sha256', $key), 0, 8);
    }
}
