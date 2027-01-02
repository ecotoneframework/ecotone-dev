<?php

declare(strict_types=1);

namespace Ecotone\EventSourcing\Database;

use Doctrine\DBAL\Connection;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Dbal\Database\DbalTableManager;
use Ecotone\Dbal\Database\MissingTableInstructions;
use Ecotone\Dbal\Database\TableGainingColumns;
use Ecotone\EventSourcing\Dbal\EventStreamSchemaFactory;
use Ecotone\Messaging\Config\Container\Definition;

/**
 * licence Apache-2.0
 */
final class EventStreamTableManager implements DbalTableManager, TableGainingColumns
{
    public const FEATURE_NAME = 'event_stream';

    /**
     * @param array<string> $tableNames
     * @param array<string> $aggregateTableNames
     * @param StreamTablePlacementCheck[] $placementChecks
     */
    public function __construct(
        private array $tableNames,
        private bool  $isUsed,
        private ?string $consoleInvocationPrefix = null,
        private ?string $connectionReferenceName = null,
        private array $aggregateTableNames = [],
        private array $placementChecks = [],
    ) {
    }

    public function getFeatureName(): string
    {
        return self::FEATURE_NAME;
    }

    public function getModulePackageName(): string
    {
        return ModulePackageList::EVENT_SOURCING_PACKAGE;
    }

    public function isUsed(): bool
    {
        return $this->isUsed;
    }

    /**
     * @return array<string>
     */
    public function getTableNames(): array
    {
        return $this->tableNames;
    }

    public function getCreateTableSql(Connection $connection): string|array
    {
        foreach ($this->placementChecks as $check) {
            $check->assertCanCreateOn($connection);
        }

        $schema = EventStreamSchemaFactory::for($connection);
        $statements = [];
        foreach ($this->tableNames as $tableName) {
            foreach ($schema->createTableSql($tableName) as $statement) {
                $statements[] = $statement;
            }
        }

        return $statements;
    }

    public function getDropTableSql(Connection $connection): string
    {
        $schema = EventStreamSchemaFactory::for($connection);

        return implode(";\n", array_map(
            fn (string $tableName) => $schema->dropTableSql($tableName),
            $this->tableNames
        ));
    }

    public function createTable(Connection $connection): void
    {
        foreach ($this->getCreateTableSql($connection) as $statement) {
            $connection->executeStatement($statement);
        }
    }

    public function dropTable(Connection $connection): void
    {
        $schema = EventStreamSchemaFactory::for($connection);
        foreach ($this->tableNames as $tableName) {
            $connection->executeStatement($schema->dropTableSql($tableName));
        }
    }

    public function isInitialized(Connection $connection): bool
    {
        $schema = EventStreamSchemaFactory::for($connection);
        foreach ($this->tableNames as $tableName) {
            if (! $schema->tableExists($connection, $tableName)) {
                return false;
            }
        }

        return true;
    }

    public function getMissingColumnsSql(Connection $connection): array
    {
        $schema = EventStreamSchemaFactory::for($connection);
        $statements = [];
        foreach ($this->aggregateTableNames as $tableName) {
            $statements = [...$statements, ...$schema->missingAggregateColumnsSql($connection, $tableName)];
        }

        return $statements;
    }

    public function getDefinition(): Definition
    {
        return new Definition(self::class, [$this->tableNames, $this->isUsed, $this->consoleInvocationPrefix, $this->connectionReferenceName, $this->aggregateTableNames, array_map(static fn (StreamTablePlacementCheck $check) => $check->getDefinition(), $this->placementChecks)]);
    }

    public function getMissingTableInstructions(): string
    {
        return MissingTableInstructions::build(self::FEATURE_NAME, implode(', ', $this->tableNames), $this->consoleInvocationPrefix, $this->connectionReferenceName);
    }
}
