<?php

namespace App\Monitor\Storage;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Small JSON documents under var/monitor/<area>/<name>.json, written atomically (temp file + rename).
 * Lightweight storage for the monitor: no database is needed by /monitor/run.
 */
final class JsonFileStore
{
    private readonly Filesystem $fs;

    public function __construct(
        #[Autowire('%env(default:monitor.default_data_dir:resolve:MONITOR_DATA_DIR)%')]
        private readonly string $dir,
    ) {
        $this->fs = new Filesystem();
    }

    /** @return array<string, mixed> */
    public function read(string $area, string $name): array
    {
        $raw = @file_get_contents($this->path($area, $name));
        $data = is_string($raw) ? json_decode($raw, true) : null;

        return is_array($data) ? $data : [];
    }

    /** @param array<string, mixed> $data */
    public function write(string $area, string $name, array $data): void
    {
        $path = $this->path($area, $name);
        $this->fs->mkdir(dirname($path), 0750);
        $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
        file_put_contents($tmp, json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), LOCK_EX);
        @chmod($tmp, 0640);
        $this->fs->rename($tmp, $path, true);
    }

    /**
     * Read-modify-write under an exclusive lock on a sidecar file (concurrent registrations).
     *
     * @param callable(array<string, mixed>): array<string, mixed> $change
     * @return array<string, mixed> the new document
     */
    public function update(string $area, string $name, callable $change): array
    {
        $path = $this->path($area, $name);
        $this->fs->mkdir(dirname($path), 0750);
        $lock = fopen($path . '.lock', 'c');
        try {
            if (false !== $lock) {
                flock($lock, LOCK_EX);
            }
            $data = $change($this->read($area, $name));
            $this->write($area, $name, $data);

            return $data;
        } finally {
            if (false !== $lock) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
    }

    public function dir(): string
    {
        return $this->dir;
    }

    private function path(string $area, string $name): string
    {
        if (!preg_match('/^[a-z0-9_-]+$/', $area) || !preg_match('/^[a-z0-9][a-z0-9_.-]{0,80}$/', $name)) {
            throw new \InvalidArgumentException('Invalid storage name.');
        }

        return $this->dir . '/' . $area . '/' . $name . '.json';
    }
}
