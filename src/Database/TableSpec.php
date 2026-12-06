<?php

namespace App\Database;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\ForeignKeyConstraint;
use Doctrine\DBAL\Schema\ForeignKeyConstraint\ReferentialAction;
use Doctrine\DBAL\Schema\Index;
use Doctrine\DBAL\Schema\Index\IndexType;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Table;

/**
 * Small, platform-neutral table builder for migrations (MySQL in production, SQLite in tests),
 * on top of the DBAL 4.x editor API.
 */
final class TableSpec
{
    /** @var list<Column> */
    private array $columns = [];
    /** @var list<Index> */
    private array $indexes = [];
    /** @var list<ForeignKeyConstraint> */
    private array $foreignKeys = [];

    public function __construct(private readonly string $name)
    {
        $this->columns[] = Column::editor()->setUnquotedName('id')->setTypeName('integer')->setAutoincrement(true)->create();
    }

    public static function create(string $name): self
    {
        return new self($name);
    }

    /** @param array{length?: int, nullable?: bool, default?: mixed} $options */
    public function column(string $name, string $type, array $options = []): self
    {
        $editor = Column::editor()->setUnquotedName($name)->setTypeName($type)->setNotNull(!($options['nullable'] ?? false));
        if (isset($options['length'])) {
            $editor->setLength($options['length']);
        }
        if (array_key_exists('default', $options)) {
            $editor->setDefaultValue($options['default']);
        }
        $this->columns[] = $editor->create();

        return $this;
    }

    public function unique(string $indexName, string ...$columns): self
    {
        $this->indexes[] = Index::editor()->setUnquotedName($indexName)->setType(IndexType::UNIQUE)->setUnquotedColumnNames(...$columns)->create();

        return $this;
    }

    public function index(string $indexName, string ...$columns): self
    {
        $this->indexes[] = Index::editor()->setUnquotedName($indexName)->setType(IndexType::REGULAR)->setUnquotedColumnNames(...$columns)->create();

        return $this;
    }

    public function foreignKey(string $fkName, string $column, string $referencedTable, ReferentialAction $onDelete = ReferentialAction::NO_ACTION): self
    {
        $this->foreignKeys[] = ForeignKeyConstraint::editor()
            ->setUnquotedName($fkName)
            ->setUnquotedReferencingColumnNames($column)
            ->setUnquotedReferencedTableName($referencedTable)
            ->setUnquotedReferencedColumnNames('id')
            ->setOnDeleteAction($onDelete)
            ->create();

        return $this;
    }

    public function toTable(): Table
    {
        return Table::editor()
            ->setUnquotedName($this->name)
            ->setColumns(...$this->columns)
            ->setIndexes(...$this->indexes)
            ->setPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('id')->create())
            ->setForeignKeyConstraints(...$this->foreignKeys)
            ->create();
    }

    /**
     * @param list<self> $specs in dependency order
     * @return list<string>
     */
    public static function createSql(AbstractPlatform $platform, array $specs): array
    {
        return $platform->getCreateTablesSQL(array_map(static fn (self $s) => $s->toTable(), $specs));
    }
}
