<?php

namespace App\ClientConfig;

use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Reads and writes config/clients/<client>.yaml (one file per client). Files are the source of truth:
 * /monitor/run only reads them, it never needs the database for the configuration.
 */
final class ClientConfigStore
{
    /** @var array<string, array{mtime: int, config: array<string, mixed>}> */
    private array $memo = [];

    public function __construct(
        #[Autowire('%env(default:monitor.default_clients_dir:resolve:MONITOR_CLIENTS_DIR)%')]
        private readonly string $dir,
        private readonly Filesystem $fs = new Filesystem(),
    ) {
    }

    public function dir(): string
    {
        return $this->dir;
    }

    /**
     * Loads every client file. Invalid files are reported and skipped; they never stop the others.
     *
     * @return array{clients: array<string, array<string, mixed>>, errors: array<string, string>}
     */
    public function all(): array
    {
        $clients = [];
        $errors = [];
        foreach (glob($this->dir . '/*.yaml') ?: [] as $path) {
            $slug = basename($path, '.yaml');
            if (str_starts_with($slug, 'example')) {
                continue;
            }
            try {
                $clients[$slug] = $this->load($slug);
            } catch (InvalidClientConfig $e) {
                $errors[basename($path)] = $e->getMessage();
            }
        }

        return ['clients' => $clients, 'errors' => $errors];
    }

    public function exists(string $slug): bool
    {
        return is_file($this->path($slug));
    }

    /** @return array<string, mixed> */
    public function load(string $slug): array
    {
        $path = $this->path($slug);
        if (!is_file($path)) {
            throw new InvalidClientConfig(basename($path), 'file not found');
        }
        clearstatcache(true, $path);
        $mtime = (int) filemtime($path);
        if (isset($this->memo[$slug]) && $this->memo[$slug]['mtime'] === $mtime) {
            return $this->memo[$slug]['config'];
        }

        try {
            $raw = Yaml::parseFile($path);
        } catch (ParseException $e) {
            throw new InvalidClientConfig(basename($path), 'invalid YAML: ' . $e->getMessage());
        }
        $config = $this->validate(is_array($raw) ? $raw : [], basename($path));
        if ($config['client'] !== $slug) {
            throw new InvalidClientConfig(basename($path), sprintf('"client" must be "%s" (the file name).', $slug));
        }
        $this->memo[$slug] = ['mtime' => $mtime, 'config' => $config];

        return $config;
    }

    /** Empty configuration for a client that has no file yet. */
    public function blank(string $slug, string $name = ''): array
    {
        return $this->validate(['client' => $slug, 'name' => $name], $slug . '.yaml');
    }

    /**
     * Validates, then writes atomically (temp file + rename in the same directory) with 0640 permissions.
     *
     * @param array<string, mixed> $config
     */
    public function save(string $slug, array $config): void
    {
        $config['client'] = $slug;
        $normalized = $this->validate($config, $slug . '.yaml');

        $this->fs->mkdir($this->dir, 0750);
        $yaml = "# Managed by the monitor admin. Secrets are env(NAME) or enc:v1: values, never plain text.\n"
            . Yaml::dump($normalized, 6, 2, Yaml::DUMP_EMPTY_ARRAY_AS_SEQUENCE);
        $tmp = $this->fs->tempnam($this->dir, '.' . $slug . '.', '.tmp');
        try {
            file_put_contents($tmp, $yaml, LOCK_EX);
            @chmod($tmp, 0640);
            $this->fs->rename($tmp, $this->path($slug), true);
        } finally {
            if (is_file($tmp)) {
                @unlink($tmp);
            }
        }
        unset($this->memo[$slug]);
    }

    /**
     * @param array<string, mixed> $raw
     * @return array<string, mixed>
     */
    public function validate(array $raw, string $file): array
    {
        try {
            return (new Processor())->processConfiguration(new ClientConfiguration(), [$raw]);
        } catch (\Throwable $e) {
            throw new InvalidClientConfig($file, preg_replace('/^Invalid configuration for path "client_config\.?/', 'Invalid configuration for "', $e->getMessage()));
        }
    }

    private function path(string $slug): string
    {
        if (!preg_match('/^[a-z0-9][a-z0-9-]{0,59}$/', $slug)) {
            throw new InvalidClientConfig($slug, 'invalid client slug');
        }

        return $this->dir . '/' . $slug . '.yaml';
    }
}
