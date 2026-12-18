<?php

declare(strict_types=1);

namespace App\Migrations;

use App\Client\LegacyClientImporter;
use App\Database\TableSpec;
use App\Security\SecretBox;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Client configuration moves from config/clients/*.yaml to the database (monitor-service#22):
 * registration token hash on companies, alert policy, monitors, AI providers and channels.
 * After the tables exist, the old YAML files (if any) are imported once and deleted.
 */
final class Version20261207120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Client configuration in the database (alert policy, monitors, AIs, channels, registration token) and one-time import of config/clients/*.yaml.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        // Plain SQL accepted by both MySQL and SQLite.
        $this->addSql('ALTER TABLE companies ADD registration_token_hash VARCHAR(71) DEFAULT NULL');
        $this->addSql('CREATE UNIQUE INDEX companies_registration_token_unique ON companies (registration_token_hash)');

        $policies = TableSpec::create('alert_policies')
            ->column('company_id', 'integer')
            ->column('confirm_failures', 'integer')
            ->column('notify_recovery', 'boolean', ['default' => true])
            ->column('min_seconds_between_alerts', 'integer')
            ->unique('alert_policies_company_unique', 'company_id')
            ->foreignKey('alert_policies_company_id_fk', 'company_id', 'companies');

        $monitors = TableSpec::create('monitors')
            ->column('company_id', 'integer')
            ->column('code', 'string', ['length' => 40])
            ->column('name', 'string', ['length' => 120])
            ->column('url', 'string', ['length' => 2048])
            ->column('method', 'string', ['length' => 4])
            ->column('timeout', 'integer')
            ->column('expected_status', 'json')
            ->column('min_interval', 'integer')
            ->column('source', 'string', ['length' => 10])
            ->column('contract', 'boolean', ['default' => false])
            ->column('enabled', 'boolean', ['default' => true])
            ->unique('monitors_company_code_unique', 'company_id', 'code')
            ->foreignKey('monitors_company_id_fk', 'company_id', 'companies');

        $ais = TableSpec::create('ai_providers')
            ->column('company_id', 'integer')
            ->column('code', 'string', ['length' => 40])
            ->column('name', 'string', ['length' => 120])
            ->column('webhook_url', 'string', ['length' => 2048])
            ->column('secret_encrypted', 'text')
            ->column('enabled', 'boolean', ['default' => true])
            ->unique('ai_providers_company_code_unique', 'company_id', 'code')
            ->foreignKey('ai_providers_company_id_fk', 'company_id', 'companies');

        $channels = TableSpec::create('channels')
            ->column('company_id', 'integer')
            ->column('code', 'string', ['length' => 40])
            ->column('type', 'string', ['length' => 10])
            ->column('name', 'string', ['length' => 120])
            ->column('recipients', 'json')
            ->column('enabled', 'boolean', ['default' => true])
            ->column('bot_token_encrypted', 'text', ['nullable' => true])
            ->column('provider', 'string', ['length' => 10])
            ->column('server_url', 'string', ['length' => 255, 'nullable' => true])
            ->column('api_key_encrypted', 'text', ['nullable' => true])
            ->column('origin_number', 'string', ['length' => 20, 'nullable' => true])
            ->column('phone_number_id', 'string', ['length' => 64, 'nullable' => true])
            ->unique('channels_company_code_unique', 'company_id', 'code')
            ->foreignKey('channels_company_id_fk', 'company_id', 'companies');

        foreach (TableSpec::createSql($this->platform, [$policies, $monitors, $ais, $channels]) as $sql) {
            $this->addSql($sql);
        }
    }

    public function postUp(Schema $schema): void
    {
        $key = $_ENV['MONITOR_SECRET_KEY'] ?? $_SERVER['MONITOR_SECRET_KEY'] ?? getenv('MONITOR_SECRET_KEY');
        $importer = new LegacyClientImporter($this->connection, new SecretBox(is_string($key) ? $key : ''), dirname(__DIR__, 2) . '/config/clients');
        foreach ($importer->import() as $line) {
            $this->write($line);
        }
    }

    public function down(Schema $schema): void
    {
        foreach (['channels', 'ai_providers', 'monitors', 'alert_policies'] as $table) {
            $this->addSql($this->platform->getDropTableSQL($table));
        }
        $this->addSql('DROP INDEX companies_registration_token_unique' . ($this->platform instanceof \Doctrine\DBAL\Platforms\AbstractMySQLPlatform ? ' ON companies' : ''));
        $this->addSql('ALTER TABLE companies DROP COLUMN registration_token_hash');
    }
}
