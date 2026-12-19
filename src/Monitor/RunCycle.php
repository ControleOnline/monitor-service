<?php

namespace App\Monitor;

use App\Client\ClientCatalog;
use App\ClientDatabase\ClientServerCatalog;
use App\Version;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Lock\LockFactory;

/**
 * One monitor cycle, triggered by the external web cron (GET /monitor/run).
 *
 * - A lock prevents two simultaneous runs on the same monitor (the second one is skipped).
 * - Due services (min_interval elapsed) are checked in concurrent batches, oldest check first, while the
 *   time budget (MONITOR_RUN_MAX_SECONDS) allows; the rest is deferred to the next call.
 * - Each monitor is independent: nothing here talks to other monitors.
 * - The configuration comes from the database (read-only connection) through the disk cache, see ClientCatalog.
 */
class RunCycle
{
    private const STALE_STATE_SECONDS = 7 * 86400;

    /** @var list<callable(list<array<string, mixed>>, array<string, array<string, mixed>>, float): array<string, mixed>> */
    private array $afterChecks = [];

    public function __construct(
        private readonly ClientCatalog $clients,
        private readonly TargetCollector $collector,
        private readonly Checker $checker,
        private readonly StateStore $states,
        private readonly ClientServerCatalog $servers,
        private readonly Catalog $catalog,
        private readonly Version $version,
        #[Autowire(service: 'monitor.lock_factory')]
        private readonly LockFactory $locks,
        #[Autowire(env: 'MONITOR_NAME')]
        private readonly string $monitorName,
        #[Autowire(env: 'int:MONITOR_RUN_MAX_SECONDS')]
        private readonly int $maxSeconds = 20,
    ) {
    }

    /** Hook used by the alerting step: receives the transitions, the client configs and the deadline. */
    public function afterChecks(callable $hook): void
    {
        $this->afterChecks[] = $hook;
    }

    /** @return array<string, mixed> JSON summary */
    public function run(): array
    {
        $started = microtime(true);
        $deadline = $started + max(1, $this->maxSeconds);
        $summary = [
            'monitor' => $this->monitorName,
            'version' => $this->version->get(),
            'startedAt' => date(DATE_ATOM, (int) $started),
        ];

        $lock = $this->locks->createLock('monitor-run', $this->maxSeconds + 30);
        if (!$lock->acquire(false)) {
            return $summary + ['skipped' => 'another run is in progress', 'checked' => 0];
        }

        try {
            // Configuration of the active companies, from the database through the disk cache (TTL).
            $clients = ['clients' => $this->clients->all(), 'errors' => $this->clients->errors()];
            $this->catalog->load();
            $targets = $this->collector->collect($clients['clients']);
            $now = time();

            $lastChecks = [];
            foreach (array_keys($clients['clients']) as $slug) {
                $lastChecks[$slug] = $this->states->lastChecks($slug);
            }
            // Built-in targets (webhook receipt) may belong to a client slug with no
            // admin config; schedule them from their own state all the same.
            foreach ($targets as $target) {
                $lastChecks[$target->client] ??= $this->states->lastChecks($target->client);
            }
            $due = array_values(array_filter($targets, static fn (Target $t) => $now - ($lastChecks[$t->client][$t->id] ?? 0) >= $t->minInterval));
            usort($due, static fn (Target $a, Target $b) => ($lastChecks[$a->client][$a->id] ?? 0) <=> ($lastChecks[$b->client][$b->id] ?? 0));

            $results = [];
            $queue = $due;
            while ($queue) {
                $batch = array_slice($queue, 0, Checker::CONCURRENCY);
                $needed = max(array_map(static fn (Target $t) => $t->timeout, $batch)) + 1;
                if ($deadline - microtime(true) < $needed) {
                    break; // not enough time left: the rest waits for the next call
                }
                $queue = array_slice($queue, Checker::CONCURRENCY);
                $results += $this->checker->check($batch);
            }

            $transitions = [];
            $byClient = [];
            foreach ($results as $key => $result) {
                $target = $targets[$key];
                $byClient[$target->client]['results'][$target->id] = $result;
                $byClient[$target->client]['targets'][$target->id] = $target;
            }
            foreach ($byClient as $slug => $group) {
                $confirm = $clients['clients'][$slug]['alerts']['confirm_failures'] ?? 2;
                array_push($transitions, ...$this->states->apply($slug, $group['targets'], $group['results'], $confirm, $now));
            }
            $this->pruneStale($clients['clients'], $targets, $now);

            $extra = [];
            foreach ($this->afterChecks as $hook) {
                $extra += $hook($transitions, $clients['clients'], $deadline);
            }

            $failed = count(array_filter($results, static fn (CheckResult $r) => !$r->ok));

            return $summary + [
                'durationMs' => (int) round((microtime(true) - $started) * 1000),
                'deadlineSeconds' => $this->maxSeconds,
                'clients' => count($clients['clients']),
                'services' => count($targets),
                'due' => count($due),
                'checked' => count($results),
                'failed' => $failed,
                'deferred' => count($due) - count($results),
                'transitions' => array_map(static fn (array $t) => sprintf('%s/%s %s->%s', $t['client'], $t['id'], $t['from'], $t['to']), $transitions),
                'configErrors' => $clients['errors'],
                'sourceErrors' => $this->servers->errors(),
            ] + $extra;
        } finally {
            $lock->release();
        }
    }

    /**
     * @param array<string, array<string, mixed>> $clients
     * @param array<string, Target> $targets
     */
    private function pruneStale(array $clients, array $targets, int $now): void
    {
        foreach (array_keys($clients) as $slug) {
            $keep = [];
            foreach ($this->states->forClient($slug) as $id => $state) {
                if (isset($targets[$slug . '/' . $id]) || $now - (int) ($state['last_check_at'] ?? 0) < self::STALE_STATE_SECONDS) {
                    $keep[] = $id;
                }
            }
            $this->states->prune($slug, $keep);
        }
    }
}
