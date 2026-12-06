<?php

namespace App\ClientDatabase;

use Doctrine\DBAL\Connection;

/**
 * Reads the services to check from a client database in the api-platform-multi-tenancy model:
 * tenancies (app_host, installation_status, server_id) joined with servers (driver).
 * Only what the check needs is read: never servers.host/user/password.
 */
final class ServerReader
{
    public function __construct(private readonly ClientConnectionFactory $connections)
    {
    }

    /**
     * @param array<string, mixed> $db cached ClientDatabase array
     * @return list<array{id: string, name: string, url: string, source: string, tenancy_id: int, server_driver: ?string}>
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
        $sql = 'SELECT t.id, t.app_host, s.driver FROM tenancies t INNER JOIN servers s ON s.id = t.server_id'
            . ($hasStatus && $db['only_installed'] ? " WHERE t.installation_status = 'installed'" : '')
            . ' ORDER BY t.app_host';

        $services = [];
        foreach ($connection->fetchAllAssociative($sql) as $row) {
            $host = strtolower(trim((string) $row['app_host']));
            if (!preg_match('/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+(:\d+)?$/', $host)) {
                continue; // not a usable public host name
            }
            $services[] = [
                'id' => 'tenancy-' . $row['id'],
                'name' => $host,
                'url' => str_replace('{app_host}', $host, $db['url_template']),
                'source' => 'database',
                'tenancy_id' => (int) $row['id'],
                'server_driver' => $row['driver'] ?? null,
            ];
        }

        return $services;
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
