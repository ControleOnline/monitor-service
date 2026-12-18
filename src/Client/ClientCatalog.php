<?php

namespace App\Client;

use App\Cache\StaleCache;
use App\Entity\AlertPolicy;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Configuration of every active company, read from the database through the read-only connection and kept
 * in the disk cache for MONITOR_CATALOG_TTL seconds, so /monitor/run does not hit MySQL on every call.
 *
 * The cache is derived data: it is never edited, the admin drops it after every change (invalidate()) and
 * when the database is down the last good copy keeps the monitor running. Secrets stay encrypted (enc:v1:)
 * in it; they are only revealed by the sender that needs them.
 *
 * Shape of one client (the same arrays the cycle, the collector and the alert dispatcher use):
 *   client, name, alerts{confirm_failures, notify_recovery, min_seconds_between_alerts},
 *   monitors[{id, name, url, method, timeout, expected_status, min_interval, source, contract, enabled}],
 *   ais[{id, name, webhook_url, secret, enabled}],
 *   channels[{id, type, name, enabled, recipients, bot_token, provider, server_url, api_key, origin_number, phone_number_id}]
 */
final class ClientCatalog
{
    public const CACHE_KEY = 'clients';

    public function __construct(
        private readonly StaleCache $cache,
        #[Autowire(service: 'doctrine.dbal.readonly_connection')]
        private readonly Connection $readonly,
        #[Autowire(env: 'int:MONITOR_CATALOG_TTL')]
        private readonly int $ttl = 300,
    ) {
    }

    /** @return array<string, array<string, mixed>> configs of the active companies, keyed by slug */
    public function all(): array
    {
        return $this->cache->get(self::CACHE_KEY, $this->ttl, $this->load(...)) ?? [];
    }

    /** Drops the cached copy; the next call reads the database again. */
    public function invalidate(): void
    {
        $this->cache->delete(self::CACHE_KEY);
    }

    /** @return array<string, string> refresh error of the catalog, if the last refresh failed */
    public function errors(): array
    {
        return array_intersect_key($this->cache->errors(), [self::CACHE_KEY => true]);
    }

    /** @return array<string, array<string, mixed>> */
    private function load(): array
    {
        $db = $this->readonly;
        $clients = [];
        $slugs = [];
        $companies = $db->fetchAllAssociative(
            'SELECT id, slug, name FROM monitor_companies WHERE active = :active ORDER BY slug',
            ['active' => true],
            ['active' => ParameterType::BOOLEAN],
        );
        foreach ($companies as $c) {
            $slugs[(int) $c['id']] = $c['slug'];
            $clients[$c['slug']] = [
                'client' => $c['slug'],
                'name' => (string) $c['name'],
                'alerts' => [
                    'confirm_failures' => AlertPolicy::DEFAULT_CONFIRM_FAILURES,
                    'notify_recovery' => AlertPolicy::DEFAULT_NOTIFY_RECOVERY,
                    'min_seconds_between_alerts' => AlertPolicy::DEFAULT_MIN_SECONDS_BETWEEN_ALERTS,
                ],
                'monitors' => [],
                'ais' => [],
                'channels' => [],
            ];
        }
        if ([] === $clients) {
            return [];
        }

        foreach ($db->fetchAllAssociative('SELECT * FROM monitor_alert_policies') as $p) {
            if ($slug = $slugs[(int) $p['company_id']] ?? null) {
                $clients[$slug]['alerts'] = [
                    'confirm_failures' => (int) $p['confirm_failures'],
                    'notify_recovery' => (bool) $p['notify_recovery'],
                    'min_seconds_between_alerts' => (int) $p['min_seconds_between_alerts'],
                ];
            }
        }
        foreach ($db->fetchAllAssociative('SELECT * FROM monitor_monitors ORDER BY code') as $m) {
            if ($slug = $slugs[(int) $m['company_id']] ?? null) {
                $clients[$slug]['monitors'][] = [
                    'id' => $m['code'],
                    'name' => (string) $m['name'],
                    'url' => $m['url'],
                    'method' => $m['method'],
                    'timeout' => (int) $m['timeout'],
                    'expected_status' => array_map('intval', json_decode((string) $m['expected_status'], true) ?: [200]),
                    'min_interval' => (int) $m['min_interval'],
                    'source' => $m['source'],
                    'contract' => (bool) $m['contract'],
                    'enabled' => (bool) $m['enabled'],
                ];
            }
        }
        foreach ($db->fetchAllAssociative('SELECT * FROM monitor_ai_providers ORDER BY code') as $a) {
            if ($slug = $slugs[(int) $a['company_id']] ?? null) {
                $clients[$slug]['ais'][] = [
                    'id' => $a['code'],
                    'name' => (string) $a['name'],
                    'webhook_url' => $a['webhook_url'],
                    'secret' => $a['secret_encrypted'],
                    'enabled' => (bool) $a['enabled'],
                ];
            }
        }
        foreach ($db->fetchAllAssociative('SELECT * FROM monitor_channels ORDER BY code') as $c) {
            if ($slug = $slugs[(int) $c['company_id']] ?? null) {
                $clients[$slug]['channels'][] = [
                    'id' => $c['code'],
                    'type' => $c['type'],
                    'name' => (string) $c['name'],
                    'enabled' => (bool) $c['enabled'],
                    'recipients' => array_map('strval', json_decode((string) $c['recipients'], true) ?: []),
                    'bot_token' => $c['bot_token_encrypted'],
                    'provider' => $c['provider'],
                    'server_url' => $c['server_url'],
                    'api_key' => $c['api_key_encrypted'],
                    'origin_number' => $c['origin_number'],
                    'phone_number_id' => $c['phone_number_id'],
                ];
            }
        }

        return $clients;
    }
}
