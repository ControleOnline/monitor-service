<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Per-company interval to read the list of services again from the client database (monitor-service#41). */
final class Version20261210120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'client_databases.refresh_minutes (null = global MONITOR_SERVER_LIST_TTL).';
    }

    public function up(Schema $schema): void
    {
        // Plain SQL accepted by both MySQL and SQLite.
        $this->addSql('ALTER TABLE client_databases ADD refresh_minutes INTEGER DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE client_databases DROP COLUMN refresh_minutes');
    }
}
