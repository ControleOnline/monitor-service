<?php

declare(strict_types=1);

namespace App\Migrations;

use App\Database\TableSpec;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261206150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create client_databases (connection to each client database, password encrypted).';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $table = TableSpec::create('client_databases')
            ->column('company_id', 'integer')
            ->column('host', 'string', ['length' => 255])
            ->column('port', 'integer')
            ->column('db_name', 'string', ['length' => 64])
            ->column('username', 'string', ['length' => 64])
            ->column('password_encrypted', 'text')
            ->column('url_template', 'string', ['length' => 255])
            ->column('only_installed', 'boolean', ['default' => true])
            ->column('last_test_at', 'datetime_immutable', ['nullable' => true])
            ->column('last_test_ok', 'boolean', ['nullable' => true])
            ->column('last_error', 'string', ['length' => 255, 'nullable' => true])
            ->unique('client_databases_company_unique', 'company_id')
            ->foreignKey('client_databases_company_id_fk', 'company_id', 'companies');

        foreach (TableSpec::createSql($this->platform, [$table]) as $sql) {
            $this->addSql($sql);
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql($this->platform->getDropTableSQL('client_databases'));
    }
}
