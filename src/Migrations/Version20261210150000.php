<?php

declare(strict_types=1);

namespace App\Migrations;

use App\Database\TableSpec;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Connection to Paperclip: issues opened for incidents (monitor-service#44). */
final class Version20261210150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'paperclip_settings: Paperclip URL, encrypted credential, company and responsible agent.';
    }

    public function up(Schema $schema): void
    {
        $spec = TableSpec::create('paperclip_settings')
            ->column('base_url', 'string', ['length' => 255])
            ->column('api_key_encrypted', 'text', ['nullable' => true])
            ->column('company_id', 'string', ['length' => 64, 'nullable' => true])
            ->column('company_name', 'string', ['length' => 255, 'nullable' => true])
            ->column('agent_id', 'string', ['length' => 64, 'nullable' => true])
            ->column('agent_name', 'string', ['length' => 255, 'nullable' => true])
            ->column('enabled', 'boolean', ['default' => false])
            ->column('last_test_at', 'datetime_immutable', ['nullable' => true])
            ->column('last_test_ok', 'boolean', ['nullable' => true])
            ->column('last_error', 'string', ['length' => 255, 'nullable' => true]);

        foreach (TableSpec::createSql($this->platform, [$spec]) as $sql) {
            $this->addSql($sql);
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql($this->platform->getDropTableSQL('paperclip_settings'));
    }
}
