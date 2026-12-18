<?php

namespace App\ClientDatabase;

use Doctrine\DBAL\Connection;

/**
 * Reads the services to check from a client database in the api-platform-multi-tenancy model:
 * tenancies (app_host, installation_status, server_id) joined with servers (driver), plus every
 * servers.health_uri when that optional column exists.
 * Tenancies with the optional column monitored = 0 (api-platform-multi-tenancy 1.0.7) are still read, flagged
 * monitored = false: they are listed but never checked. Without the column every tenancy is monitored.
 * The optional column monitor_frequency (minutes, tenancies and servers, api-platform-multi-tenancy 1.0.8) is the
 * minimum interval between two checks of the host; without it, 1 minute. The optional column monitor_type
 * (wordpress, api, app...) is passed along as the type of the service; without it the type is guessed from the
 * host (api.* = api, else app) and an api-community host is checked on /health (contract 1.1 server details).
 * Only what the check needs is read: never servers.host/user/password.
 */
final class ServerReader
{
    public function __construct(private readonly ClientConnectionFactory $connections)
    {
    }

    /**
     * @param array<string, mixed> $db cached ClientDatabase array
     * @return list<array{id: string, name: string, url: string, source: string, tenancy_id: int, server_driver: ?string, monitored: bool, frequency: int, type: ?string}>
     */
    public function read(array $db): array
    {
        $connection = $this->connections->connect($db);
        try {
            return $this->readFrom($connection, $db);
        } finally {
            $connection->close();
        }
    }

    /** @param array<string, mixed> $db */
    public function readFrom(Connection $connection, array $db): array
    {
        $hasStatus = $this->hasColumn($connection, 'tenancies', 'installation_status');
        $hasMonitored = $this->hasColumn($connection, 'tenancies', 'monitored');
        $hasFrequency = $this->hasColumn($connection, 'tenancies', 'monitor_frequency');
        $hasType = $this->hasColumn($connection, 'tenancies', 'monitor_type');
        $sql = 'SELECT t.id, t.app_host, s.driver' . ($hasMonitored ? ', t.monitored' : '') . ($hasFrequency ? ', t.monitor_frequency' : '') . ($hasType ? ', t.monitor_type' : '') . ' FROM tenancies t INNER JOIN servers s ON s.id = t.server_id'
            . ($hasStatus && $db['only_installed'] ? " WHERE t.installation_status = 'installed'" : '')
            . ' ORDER BY t.app_host';

        $services = [];
        foreach ($connection->fetchAllAssociative($sql) as $row) {
            $host = strtolower(trim((string) $row['app_host']));
            if (!preg_match('/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+(:\d+)?$/', $host)) {
                continue; // not a usable public host name
            }
            $type = ($hasType ? self::type($row['monitor_type']) : null) ?? self::guessType($host);
            $services[] = [
                'id' => 'tenancy-' . $row['id'],
                'name' => $host,
                'url' => self::url($db['url_template'], $host, $type),
                'source' => 'database',
                'tenancy_id' => (int) $row['id'],
                'server_driver' => $row['driver'] ?? null,
                'monitored' => !$hasMonitored || (bool) (int) $row['monitored'],
                'frequency' => $hasFrequency ? max(1, (int) $row['monitor_frequency']) : 1,
                'type' => $type,
            ];
        }

        // Infrastructure servers declare their own health check address (servers.health_uri, optional column).
        if ($this->hasColumn($connection, 'servers', 'health_uri')) {
            $serverFrequency = $this->hasColumn($connection, 'servers', 'monitor_frequency');
            $serverType = $this->hasColumn($connection, 'servers', 'monitor_type');
            $rows = $connection->fetchAllAssociative(
                'SELECT id, driver, health_uri' . ($serverFrequency ? ', monitor_frequency' : '') . ($serverType ? ', monitor_type' : '') . " FROM servers WHERE health_uri IS NOT NULL AND health_uri <> '' ORDER BY id"
            );
            foreach ($rows as $row) {
                $url = trim((string) $row['health_uri']);
                $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
                $host = parse_url($url, PHP_URL_HOST);
                if (!in_array($scheme, ['http', 'https'], true) || !is_string($host) || '' === $host) {
                    continue; // only http(s) addresses can be checked
                }
                $services[] = [
                    'id' => 'server-' . $row['id'],
                    'name' => strtolower($host),
                    'url' => $url,
                    'source' => 'database',
                    'tenancy_id' => 0,
                    'server_driver' => $row['driver'] ?? null,
                    'monitored' => true,
                    'frequency' => $serverFrequency ? max(1, (int) $row['monitor_frequency']) : 1,
                    'type' => $serverType ? self::type($row['monitor_type']) : null,
                ];
            }
        }

        return $services;
    }

    /**
     * Type of a tenancy without monitor_type: an api-community host (api.*) is "api", any other host is the
     * front end of a tenancy ("app").
     */
    private static function guessType(string $host): string
    {
        return str_starts_with($host, 'api.') ? 'api' : 'app';
    }

    /**
     * Check URL of a tenancy. An api-community ("api") answers the healthcheck contract on /health, so a template
     * that points at the root of the host (https://{app_host}/) checks /health there, with the server details of
     * contract 1.1; any other template or type is used as written.
     */
    private static function url(string $template, string $host, string $type): string
    {
        $url = str_replace('{app_host}', $host, $template);
        if ('api' === $type && in_array((string) parse_url($url, PHP_URL_PATH), ['', '/'], true) && null === parse_url($url, PHP_URL_QUERY)) {
            return rtrim($url, '/') . '/health';
        }

        return $url;
    }

    private static function type(mixed $value): ?string
    {
        $type = strtolower(trim((string) $value));

        return preg_match('/^[a-z0-9_-]{1,40}$/', $type) ? $type : null;
    }

    private function hasColumn(Connection $connection, string $table, string $column): bool
    {
        foreach ($connection->createSchemaManager()->introspectTableColumnsByUnquotedName($table) as $c) {
            if (strtolower($c->getObjectName()->getIdentifier()->getValue()) === $column) {
                return true;
            }
        }

        return false;
    }
}
