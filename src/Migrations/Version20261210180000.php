<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Every monitor table gets the monitor_ prefix (monitor-service#47), so the api-community schema of the
 * api-monitor (users, people...) fits in the same database without name clashes.
 */
final class Version20261210180000 extends AbstractMigration
{
    private const TABLES = ['ai_providers', 'alert_policies', 'channels', 'client_databases', 'companies', 'monitors', 'paperclip_settings', 'users'];

    public function getDescription(): string
    {
        return 'Rename the monitor tables to monitor_*.';
    }

    public function up(Schema $schema): void
    {
        foreach (self::TABLES as $table) {
            // Plain SQL accepted by both MySQL and SQLite; foreign keys follow the renamed tables.
            $this->addSql(sprintf('ALTER TABLE %s RENAME TO monitor_%s', $table, $table));
        }
    }

    public function down(Schema $schema): void
    {
        foreach (array_reverse(self::TABLES) as $table) {
            $this->addSql(sprintf('ALTER TABLE monitor_%s RENAME TO %s', $table, $table));
        }
    }
}
