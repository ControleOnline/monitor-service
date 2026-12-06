<?php

namespace App\Tests\Support;

use App\ClientDatabase\ClientConnectionFactory;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\ConnectionException;

/**
 * Test double: a SQLite database with the multi-tenancy tables instead of the client's MySQL.
 */
final class FakeClientConnectionFactory extends ClientConnectionFactory
{
    public static bool $down = false;
    public static int $connections = 0;
    public static ?string $path = null;

    public function connect(array $db): Connection
    {
        ++self::$connections;
        if (self::$down) {
            $pdo = new \PDOException('SQLSTATE[HY000] [2002] Access denied for user secret-user (password: super-secret)', 2002);
            $pdo->errorInfo = ['HY000', 2002, 'down'];

            throw new ConnectionException(\Doctrine\DBAL\Driver\PDO\Exception::new($pdo), null);
        }

        return DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => self::$path]);
    }

    public static function seed(string $path): void
    {
        @unlink($path);
        self::$path = $path;
        self::$down = false;
        self::$connections = 0;
        $c = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $path]);
        $c->executeStatement('CREATE TABLE servers (id INTEGER PRIMARY KEY, driver VARCHAR(20), host VARCHAR(255), db_name VARCHAR(255), user VARCHAR(255), password BLOB)');
        $c->executeStatement("CREATE TABLE tenancies (id INTEGER PRIMARY KEY, app_host VARCHAR(255), server_id INTEGER, installation_status VARCHAR(20))");
        $c->executeStatement("INSERT INTO servers VALUES (1, 'pdo_mysql', 'db-internal.local', 'tenant', 'root', 'server-password')");
        $c->executeStatement("INSERT INTO tenancies VALUES (1, 'app.acme.test', 1, 'installed'), (2, 'pending.acme.test', 1, 'pending'), (3, 'not a host', 1, 'installed')");
        $c->close();
    }
}
