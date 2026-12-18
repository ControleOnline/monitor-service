<?php

namespace App\Alert;

use App\Monitor\Storage\JsonFileStore;

/**
 * Circuit breaker per channel / AI webhook, kept on disk (var/monitor/alerts/circuits.json).
 * After FAILURES consecutive failures the circuit opens for OPEN_SECONDS; then one attempt is allowed again
 * (half-open): success closes it, failure opens it again.
 */
final class CircuitBreaker
{
    public const FAILURES = 3;
    public const OPEN_SECONDS = 600;

    public function __construct(private readonly JsonFileStore $files)
    {
    }

    public function isOpen(string $key, ?int $now = null): bool
    {
        return ($this->files->read('alerts', 'circuits')[$key]['open_until'] ?? 0) > ($now ?? time());
    }

    public function success(string $key): void
    {
        $this->files->update('alerts', 'circuits', static function (array $all) use ($key): array {
            unset($all[$key]);

            return $all;
        });
    }

    public function failure(string $key, ?int $now = null): void
    {
        $now ??= time();
        $this->files->update('alerts', 'circuits', static function (array $all) use ($key, $now): array {
            $c = $all[$key] ?? ['failures' => 0, 'open_until' => 0];
            ++$c['failures'];
            if ($c['failures'] >= self::FAILURES) {
                $c['open_until'] = $now + self::OPEN_SECONDS;
            }
            $all[$key] = $c;

            return $all;
        });
    }

    /** @return array<string, array{failures: int, open_until: int}> */
    public function all(): array
    {
        return $this->files->read('alerts', 'circuits');
    }
}
