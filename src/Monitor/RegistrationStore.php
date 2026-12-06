<?php

namespace App\Monitor;

use App\Monitor\Storage\JsonFileStore;

/**
 * Services registered by the healthcheck SDK (contract: healthcheck-sdk schema/registration.schema.json),
 * one JSON file per client in var/monitor/registrations/. Idempotent: same client + URL = same service.
 */
final class RegistrationStore
{
    public const MAX_PER_CLIENT = 200;

    public function __construct(private readonly JsonFileStore $files)
    {
    }

    public static function idFor(string $url): string
    {
        return 'sdk-' . substr(hash('sha256', strtolower($url)), 0, 12);
    }

    /**
     * @param array{url: string, name: string, version?: string, environment?: string, sdk?: array{name: string, version: string}} $payload
     * @return array{id: string, created: bool}
     */
    public function register(string $client, array $payload): array
    {
        $id = self::idFor($payload['url']);
        $created = false;
        $this->files->update('registrations', $client, function (array $all) use ($id, $payload, &$created): array {
            $now = date(DATE_ATOM);
            $created = !isset($all[$id]);
            if ($created && count($all) >= self::MAX_PER_CLIENT) {
                throw new \OverflowException('Too many registered services for this client.');
            }
            $all[$id] = [
                'id' => $id,
                'url' => $payload['url'],
                'name' => $payload['name'],
                'version' => $payload['version'] ?? null,
                'environment' => $payload['environment'] ?? null,
                'sdk' => $payload['sdk'] ?? null,
                'registered_at' => $all[$id]['registered_at'] ?? $now,
                'updated_at' => $now,
            ];

            return $all;
        });

        return ['id' => $id, 'created' => $created];
    }

    /** @return array<string, array<string, mixed>> */
    public function forClient(string $client): array
    {
        return $this->files->read('registrations', $client);
    }

    public function remove(string $client, string $id): void
    {
        $this->files->update('registrations', $client, static function (array $all) use ($id): array {
            unset($all[$id]);

            return $all;
        });
    }
}
