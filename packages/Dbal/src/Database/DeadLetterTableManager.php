<?php

declare(strict_types=1);

namespace Ecotone\Dbal\Database;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\TableExistsException;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Messaging\Config\Container\Definition;

/**
 * Table manager for the dead letter table.
 *
 * licence Apache-2.0
 */
class DeadLetterTableManager implements DbalTableManager, TableGainingColumns
{
    public const FEATURE_NAME = 'dead_letter';

    public function __construct(
        private string $tableName,
        private bool $isUsed,
        private ?string $consoleInvocationPrefix = null,
        private ?string $connectionReferenceName = null,
        private bool $holdsPartitions = false,
    ) {
    }

    public function getFeatureName(): string
    {
        return self::FEATURE_NAME;
    }

    public function getModulePackageName(): string
    {
        return ModulePackageList::DBAL_PACKAGE;
    }

    public function isUsed(): bool
    {
        return $this->isUsed;
    }

    public function getTableName(): string
    {
        return $this->tableName;
    }

    public function getCreateTableSql(Connection $connection): string|array
    {
        $table = $this->buildTableSchema();

        return DbalIdempotentDdl::withIfNotExists($connection->getDatabasePlatform()->getCreateTableSQL($table));
    }

    public function getDropTableSql(Connection $connection): string
    {
        return 'DROP TABLE IF EXISTS ' . $this->tableName;
    }

    public function createTable(Connection $connection): void
    {
        if ($this->isInitialized($connection)) {
            return;
        }

        try {
            $connection->createSchemaManager()->createTable($this->buildTableSchema());
        } catch (TableExistsException) {
        }
    }

    public function getMissingTableInstructions(): string
    {
        return MissingTableInstructions::build(self::FEATURE_NAME, $this->tableName, $this->consoleInvocationPrefix, $this->connectionReferenceName);
    }

    public function dropTable(Connection $connection): void
    {
        $schemaManager = $connection->createSchemaManager();

        if (! $schemaManager->tablesExist([$this->tableName])) {
            return;
        }

        $schemaManager->dropTable($this->tableName);
    }

    public function isInitialized(Connection $connection): bool
    {
        return $connection->createSchemaManager()->tableExists($this->tableName);
    }

    public function getDefinition(): Definition
    {
        return new Definition(
            self::class,
            [$this->tableName, $this->isUsed, $this->consoleInvocationPrefix, $this->connectionReferenceName, $this->holdsPartitions]
        );
    }

    public function buildTableSchema(): Table
    {
        $table = new Table($this->tableName);

        $table->addColumn('message_id', Types::STRING, ['length' => 255]);
        $table->addColumn('failed_at', Types::DATETIME_MUTABLE);
        $table->addColumn('payload', Types::TEXT);
        $table->addColumn('headers', Types::TEXT);

        $table->addColumn('partition_tracking_name', Types::STRING, ['length' => 255, 'notnull' => false]);
        $table->addColumn('partition_key', Types::STRING, ['length' => 255, 'notnull' => false]);
        $table->addColumn('partition_position', Types::BIGINT, ['notnull' => false]);

        $table->setPrimaryKey(['message_id']);
        $table->addIndex(['failed_at']);
        $table->addIndex(['partition_tracking_name', 'partition_key', 'partition_position'], $this->getPartitionIndexName());
        return $table;
    }

    public function getMissingColumnsSql(Connection $connection): array
    {
        if (! $this->holdsPartitions || ! ExistingTableColumns::isMissing(connection: $connection, tableName: $this->tableName, columnName: 'partition_position')) {
            return [];
        }

        return $connection->getDatabasePlatform() instanceof AbstractMySQLPlatform
            ? [$this->getAddPartitionColumnsSqlForMySql()]
            : $this->getAddPartitionColumnsSql();
    }

    /**
     * @return string[]
     */
    public function getAddPartitionColumnsSql(): array
    {
        return [
            "ALTER TABLE {$this->tableName} ADD COLUMN partition_tracking_name VARCHAR(255) DEFAULT NULL;",
            "ALTER TABLE {$this->tableName} ADD COLUMN partition_key VARCHAR(255) DEFAULT NULL;",
            "ALTER TABLE {$this->tableName} ADD COLUMN partition_position BIGINT DEFAULT NULL;",
            "CREATE INDEX {$this->getPartitionIndexName()} ON {$this->tableName} (partition_tracking_name, partition_key, partition_position);",
        ];
    }

    public function getAddPartitionColumnsSqlForMySql(): string
    {
        return "ALTER TABLE {$this->tableName} ADD COLUMN partition_tracking_name VARCHAR(255) DEFAULT NULL, ADD COLUMN partition_key VARCHAR(255) DEFAULT NULL, ADD COLUMN partition_position BIGINT DEFAULT NULL, ADD INDEX {$this->getPartitionIndexName()} (partition_tracking_name, partition_key, partition_position);";
    }

    public function getPartitionIndexName(): string
    {
        return $this->tableName . '_partition_idx';
    }
}
