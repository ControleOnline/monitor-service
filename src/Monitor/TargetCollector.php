<?php

namespace App\Monitor;

use App\ClientDatabase\ClientServerCatalog;

/**
 * Gathers every target of every client from the three sources: the monitors registered in the admin,
 * SDK registrations and the client database (cached). Disabled monitors and client database services
 * flagged monitored = false (tenancies.monitored = 0) are skipped: no check, no status, no alert.
 */
final class TargetCollector
{
    public function __construct(
        private readonly RegistrationStore $registrations,
        private readonly ClientServerCatalog $servers,
    ) {
    }

    /**
     * @param array<string, array<string, mixed>> $clients client configs keyed by slug (ClientCatalog)
     * @return array<string, Target> keyed by Target::key()
     */
    public function collect(array $clients): array
    {
        $targets = [];
        $fromDatabase = $this->servers->all();

        foreach ($clients as $slug => $config) {
            foreach ($config['monitors'] as $m) {
                if (!$m['enabled']) {
                    continue;
                }
                $this->add($targets, new Target($slug, $m['id'], $m['name'] ?: $m['id'], $m['url'], $m['source'], $m['method'], $m['timeout'], $m['expected_status'], $m['min_interval'], $m['contract']));
            }
            foreach ($this->registrations->forClient($slug) as $r) {
                $this->add($targets, new Target($slug, $r['id'], $r['name'], $r['url'], 'sdk', contract: true));
            }
            foreach ($fromDatabase[$slug] ?? [] as $s) {
                if (false === ($s['monitored'] ?? true)) {
                    continue;
                }
                // monitor_frequency (minutes) of the tenancy/server: checked at most once per interval; cron stays every minute.
                $this->add($targets, new Target($slug, $s['id'], $s['name'], $s['url'], 'database', minInterval: 60 * max(1, (int) ($s['frequency'] ?? 1)), contract: self::isHealthcheckPath($s['url']), type: $s['type'] ?? null));
            }
        }

        return $targets;
    }

    /**
     * Only a URL whose path is exactly /health speaks the healthcheck SDK contract. Other health addresses of
     * infrastructure servers (e.g. /api/health, /healthz) are plain HTTP checks.
     */
    private static function isHealthcheckPath(string $url): bool
    {
        return '/health' === rtrim((string) parse_url($url, PHP_URL_PATH), '/');
    }

    /** @param array<string, Target> $targets */
    private function add(array &$targets, Target $target): void
    {
        // The first source wins when the same id appears twice (admin > SDK > database).
        $targets[$target->key()] ??= $target;
    }
}
