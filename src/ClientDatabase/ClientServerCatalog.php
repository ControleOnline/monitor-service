<?php

namespace App\ClientDatabase;

use App\Cache\StaleCache;
use App\Entity\ClientDatabase;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Services read from the client databases, through the disk cache:
 * - the list of client database connections (monitor DB, read-only connection) is cached;
 * - each client's server list is cached and only re-read after the company's refresh interval
 *   (client_databases.refresh_minutes) or, when empty, the global MONITOR_SERVER_LIST_TTL (default 1 hour).
 *   Checks keep their own frequency: this interval only refreshes the list of what to check.
 * A database that is down keeps serving the last good list; the error is recorded.
 */
final class ClientServerCatalog
{
    private const CONNECTIONS_KEY = 'client_databases';

    public function __construct(
        private readonly StaleCache $cache,
        private readonly ServerReader $reader,
        #[Autowire(service: 'doctrine.dbal.readonly_connection')]
        private readonly Connection $readonly,
        #[Autowire(env: 'int:MONITOR_CATALOG_TTL')]
        private readonly int $ttl = 300,
        #[Autowire(env: 'int:MONITOR_SERVER_LIST_TTL')]
        private readonly int $listTtl = 3600,
    ) {
    }

    /** @return array<string, list<array<string, mixed>>> services per company slug */
    public function all(): array
    {
        $result = [];
        foreach ($this->connections() as $slug => $db) {
            $result[$slug] = $this->forCompany($db);
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $db cached connection array
     * @return list<array<string, mixed>>
     */
    public function forCompany(array $db, bool $forceRefresh = false): array
    {
        $ttl = (int) ($db['refresh_minutes'] ?? 0) > 0 ? (int) $db['refresh_minutes'] * 60 : $this->listTtl;

        return $this->cache->get('servers.' . $db['company'], $ttl, fn () => $this->reader->read($db), $forceRefresh) ?? [];
    }

    /**
     * Client database services of one company that are not monitored (tenancies.monitored = 0), from the cache.
     *
     * @return list<array<string, mixed>>
     */
    public function unmonitored(string $slug): array
    {
        $db = $this->connections()[$slug] ?? null;
        if (null === $db) {
            return [];
        }

        return array_values(array_filter($this->forCompany($db), static fn (array $s) => false === ($s['monitored'] ?? true)));
    }

    /** @param list<array<string, mixed>> $services */
    public function store(string $slug, array $services): void
    {
        $this->cache->put('servers.' . $slug, $services);
    }

    public function storedAt(string $slug): ?int
    {
        return $this->cache->storedAt('servers.' . $slug);
    }

    /** @return array<string, string> errors keyed by cache key */
    public function errors(): array
    {
        return $this->cache->errors();
    }

    /** Drops cached data of a company after its connection changed in the admin. */
    public function invalidate(string $slug): void
    {
        $this->cache->delete(self::CONNECTIONS_KEY);
        $this->cache->delete('servers.' . $slug);
    }

    /** @return array<string, array<string, mixed>> */
    private function connections(): array
    {
        return $this->cache->get(self::CONNECTIONS_KEY, $this->ttl, function (): array {
            $rows = $this->readonly->fetchAllAssociative(
                'SELECT c.slug AS company, d.host, d.port, d.db_name, d.username, d.password_encrypted AS password, d.url_template, d.only_installed, d.refresh_minutes
                 FROM monitor_client_databases d INNER JOIN monitor_companies c ON c.id = d.company_id WHERE c.active = :active',
                ['active' => true],
                ['active' => \Doctrine\DBAL\ParameterType::BOOLEAN],
            );
            $out = [];
            foreach ($rows as $row) {
                $row['port'] = (int) $row['port'];
                $row['only_installed'] = (bool) $row['only_installed'];
                $row['refresh_minutes'] = null === $row['refresh_minutes'] ? null : (int) $row['refresh_minutes'];
                $out[$row['company']] = $row;
            }

            return $out;
        }) ?? [];
    }

    /** Safe error text for the admin: never the driver message (it may carry host/user). */
    public static function describe(\Throwable $e): string
    {
        $code = $e instanceof \Doctrine\DBAL\Exception\DriverException ? (string) ($e->getSQLState() ?? $e->getCode()) : (string) $e->getCode();

        return match (true) {
            $e instanceof \Doctrine\DBAL\Exception\ConnectionException => 'Não foi possível conectar (código ' . $code . ').',
            $e instanceof \Doctrine\DBAL\Exception\TableNotFoundException => 'Tabelas tenancies/servers não encontradas.',
            $e instanceof \Doctrine\DBAL\Exception\InvalidFieldNameException => 'Colunas esperadas não encontradas em tenancies/servers.',
            $e instanceof \Doctrine\DBAL\Exception\DriverException => 'Erro do banco (código ' . $code . ').',
            default => 'Falha: ' . (new \ReflectionClass($e))->getShortName() . '.',
        };
    }
}
