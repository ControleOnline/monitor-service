<?php

namespace App\Alert;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\CacheStorage;
use Psr\Cache\CacheItemPoolInterface;

/**
 * Anti-spam: at most one alert per service, destination and event (down/up) within the client's
 * alerts.min_seconds_between_alerts. Symfony RateLimiter with the state in the disk cache.
 */
final class AlertRateLimiter
{
    private readonly CacheStorage $storage;

    public function __construct(
        #[Autowire(service: 'monitor.ratelimit_cache')]
        CacheItemPoolInterface $cache,
    ) {
        $this->storage = new CacheStorage($cache);
    }

    public function allow(string $client, string $serviceId, string $destination, string $event, int $intervalSeconds): bool
    {
        $factory = new RateLimiterFactory([
            'id' => 'alert',
            'policy' => 'token_bucket',
            'limit' => 1,
            'rate' => ['interval' => max(1, $intervalSeconds) . ' seconds', 'amount' => 1],
        ], $this->storage);

        return $factory->create(implode('|', [$client, $serviceId, $destination, $event]))->consume()->isAccepted();
    }
}
