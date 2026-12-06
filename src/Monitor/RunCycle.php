<?php

namespace App\Monitor;

use App\ClientConfig\ClientConfigStore;
use App\ClientDatabase\ClientServerCatalog;
use App\Version;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * One monitor cycle, triggered by the external web cron (GET /monitor/run).
 * Must finish within MONITOR_RUN_MAX_SECONDS: shared hosting has no workers nor long processes.
 */
final class RunCycle
{
    public function __construct(
        private readonly Catalog $catalog,
        private readonly ClientConfigStore $clients,
        private readonly ClientServerCatalog $servers,
        private readonly Version $version,
        #[Autowire(env: 'MONITOR_NAME')]
        private readonly string $monitorName,
        #[Autowire(env: 'int:MONITOR_RUN_MAX_SECONDS')]
        private readonly int $maxSeconds = 20,
    ) {
    }

    /** @return array<string, mixed> JSON summary */
    public function run(): array
    {
        $started = microtime(true);
        $deadline = $started + max(1, $this->maxSeconds);

        $clients = $this->clients->all();
        $catalog = $this->catalog->load();
        $databaseServices = $this->servers->all();
        $entries = array_sum(array_map('count', $catalog));

        return [
            'monitor' => $this->monitorName,
            'version' => $this->version->get(),
            'startedAt' => date(DATE_ATOM, (int) $started),
            'durationMs' => (int) round((microtime(true) - $started) * 1000),
            'deadlineSeconds' => $this->maxSeconds,
            'timedOut' => microtime(true) > $deadline,
            'clients' => count($clients['clients']),
            'monitors' => array_sum(array_map(static fn (array $c) => count($c['monitors']), $clients['clients'])),
            'configErrors' => $clients['errors'],
            'catalogEntries' => $entries,
            'databaseServices' => array_sum(array_map('count', $databaseServices)),
            'checked' => 0,
            'sourceErrors' => $this->catalog->errors(),
        ];
    }
}
