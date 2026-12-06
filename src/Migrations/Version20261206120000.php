<?php

declare(strict_types=1);

namespace App\Migrations;

use App\Database\TableSpec;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Admin data model: companies and users. Platform-neutral (MySQL in production, SQLite in tests).
 */
final class Version20261206120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create companies and users tables.';
    }

    public function isTransactional(): bool
    {
        // MySQL commits DDL implicitly.
        return false;
    }

    public function up(Schema $schema): void
    {
        $companies = TableSpec::create('companies')
            ->column('name', 'string', ['length' => 120])
            ->column('slug', 'string', ['length' => 60])
            ->column('active', 'boolean', ['default' => true])
            ->column('created_at', 'datetime_immutable')
            ->unique('companies_slug_unique', 'slug');

        $users = TableSpec::create('users')
            ->column('email', 'string', ['length' => 180])
            ->column('name', 'string', ['length' => 120])
            ->column('password', 'string', ['length' => 255])
            ->column('role', 'string', ['length' => 20])
            ->column('company_id', 'integer', ['nullable' => true])
            ->column('active', 'boolean', ['default' => true])
            ->column('created_at', 'datetime_immutable')
            ->unique('users_email_unique', 'email')
            ->index('users_company_id_idx', 'company_id')
            ->foreignKey('users_company_id_fk', 'company_id', 'companies');

        foreach (TableSpec::createSql($this->platform, [$companies, $users]) as $sql) {
            $this->addSql($sql);
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql($this->platform->getDropTableSQL('users'));
        $this->addSql($this->platform->getDropTableSQL('companies'));
    }
}
