<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * After the monitor_ prefix (Version20261210180000), the foreign key indexes still carry names generated from the
 * old table names. Rename them to the names Doctrine derives from the new ones, so the schema validates on MySQL.
 */
final class Version20261210181000 extends AbstractMigration
{
    private const INDEXES = [
        'monitor_monitors' => ['IDX_863DAD3D979B1AD6', 'IDX_5C0E79C9979B1AD6'],
        'monitor_channels' => ['IDX_F314E2B6979B1AD6', 'IDX_29273642979B1AD6'],
        'monitor_ai_providers' => ['IDX_AF8853C9979B1AD6', 'IDX_BE61112F979B1AD6'],
    ];

    public function getDescription(): string
    {
        return 'Rename the foreign key indexes of the monitor_ tables (MySQL).';
    }

    public function up(Schema $schema): void
    {
        $this->skipIf(!$this->platform instanceof AbstractMySQLPlatform, 'Index names are only validated on MySQL.');
        foreach (self::INDEXES as $table => [$old, $new]) {
            $this->addSql(sprintf('ALTER TABLE %s RENAME INDEX %s TO %s', $table, $old, $new));
        }
    }

    public function down(Schema $schema): void
    {
        $this->skipIf(!$this->platform instanceof AbstractMySQLPlatform, 'Index names are only validated on MySQL.');
        foreach (self::INDEXES as $table => [$old, $new]) {
            $this->addSql(sprintf('ALTER TABLE %s RENAME INDEX %s TO %s', $table, $new, $old));
        }
    }
}
