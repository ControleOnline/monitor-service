<?php

namespace App\ClientDatabase;

use App\ClientConfig\SecretBox;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;

/**
 * Opens a connection to a client database (MySQL) with a short timeout. Only SELECTs are ever run on it.
 */
class ClientConnectionFactory
{
    public function __construct(private readonly SecretBox $box)
    {
    }

    /** @param array{host: string, port: int, db_name: string, username: string, password: string} $db */
    public function connect(array $db): Connection
    {
        return DriverManager::getConnection([
            'driver' => 'pdo_mysql',
            'host' => $db['host'],
            'port' => $db['port'],
            'dbname' => $db['db_name'],
            'user' => $db['username'],
            'password' => $this->box->reveal($db['password']),
            'charset' => 'utf8mb4',
            'driverOptions' => [\PDO::ATTR_TIMEOUT => 5],
        ]);
    }
}
