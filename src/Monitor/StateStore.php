<?php

namespace App\Monitor;

use App\Monitor\Storage\JsonFileStore;

/**
 * Current state (UP/DOWN) and short history of each service, one JSON file per client in
 * var/monitor/state/. A service only becomes DOWN after N consecutive failures (confirm_failures)
 * and UP again on the first success. Retention: the last HISTORY_LIMIT checks and ALERT_LIMIT alerts.
 */
final class StateStore
{
    public const UP = 'up';
    public const DOWN = 'down';
    public const UNKNOWN = 'unknown';
    public const HISTORY_LIMIT = 100;
    public const ALERT_LIMIT = 50;

    public function __construct(private readonly JsonFileStore $files)
    {
    }

    /** @return array<string, array<string, mixed>> services keyed by id */
    public function forClient(string $client): array
    {
        return $this->files->read('state', $client);
    }

    /**
     * Applies the results of one client and returns the transitions (UP->DOWN, DOWN->UP).
     *
     * @param array<string, CheckResult> $results keyed by service id
     * @param array<string, Target> $targets keyed by service id
     * @return list<array{client: string, id: string, from: string, to: string, state: array<string, mixed>}>
     */
    public function apply(string $client, array $targets, array $results, int $confirmFailures, int $now): array
    {
        $transitions = [];
        $this->files->update('state', $client, function (array $all) use ($client, $targets, $results, $confirmFailures, $now, &$transitions): array {
            foreach ($results as $id => $result) {
                $s = $all[$id] ?? ['status' => self::UNKNOWN, 'failures' => 0, 'history' => [], 'alerts' => [], 'since' => null];
                $s['target'] = $targets[$id]->describe();
                $s['last_check_at'] = $now;
                $s['last_result'] = $result->toArray();
                if (null !== $result->metrics) {
                    $s['metrics'] = $result->metrics;
                }
                $s['failures'] = $result->ok ? 0 : (int) $s['failures'] + 1;

                $previous = $s['status'];
                if ($result->ok) {
                    $s['status'] = self::UP;
                } elseif ($s['failures'] >= $confirmFailures) {
                    $s['status'] = self::DOWN;
                }
                if ($previous !== $s['status']) {
                    $s['since'] = $now;
                    if (self::UNKNOWN !== $previous || self::DOWN === $s['status']) {
                        $transitions[] = ['client' => $client, 'id' => $id, 'from' => $previous, 'to' => $s['status']];
                    }
                }

                array_unshift($s['history'], ['at' => $now] + array_intersect_key($result->toArray(), array_flip(['ok', 'http_status', 'response_ms', 'error'])));
                $s['history'] = array_slice($s['history'], 0, self::HISTORY_LIMIT);
                $all[$id] = $s;
            }

            return $all;
        });

        foreach ($transitions as &$t) {
            $t['state'] = $this->forClient($client)[$t['id']] ?? [];
        }

        return $transitions;
    }

    /** Last check time per service id, used to schedule the next checks. */
    public function lastChecks(string $client): array
    {
        return array_map(static fn (array $s) => (int) ($s['last_check_at'] ?? 0), $this->forClient($client));
    }

    /** @param array<string, mixed> $alert */
    public function recordAlert(string $client, string $id, array $alert): void
    {
        $this->files->update('state', $client, static function (array $all) use ($id, $alert): array {
            if (isset($all[$id])) {
                array_unshift($all[$id]['alerts'], $alert);
                $all[$id]['alerts'] = array_slice($all[$id]['alerts'], 0, self::ALERT_LIMIT);
            }

            return $all;
        });
    }

    /** Drops state of services that no longer exist in any source. */
    public function prune(string $client, array $existingIds): void
    {
        $this->files->update('state', $client, static fn (array $all) => array_intersect_key($all, array_flip($existingIds)));
    }
}
