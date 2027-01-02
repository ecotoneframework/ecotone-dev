<?php

declare(strict_types=1);

namespace Ecotone\EventSourcing\Database;

use Doctrine\DBAL\Connection;
use Ecotone\Api\Dbal\ExtensionObject\DbalConnectionReference;
use Ecotone\Api\Dbal\MultiTenantConnectionFactory;
use Ecotone\Api\EventSourcing\ErrorCode\DbalEventSourcingErrorCode;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Dbal\Connection\DbalContext;
use Ecotone\Dbal\Database\DbalTableManager;
use Ecotone\Dbal\Database\MissingTableInstructions;
use Ecotone\Dbal\Database\TableGainingColumns;
use Ecotone\EventSourcing\Dbal\EventStreamSchemaFactory;
use Ecotone\Messaging\Config\ConfigurationException;
use Ecotone\Messaging\Config\Container\Compiler\ContainerImplementation;
use Ecotone\Messaging\Config\Container\Definition;
use Ecotone\Messaging\Config\Container\Reference;
use Interop\Queue\ConnectionFactory;

/**
 * licence Apache-2.0
 */
final class EventStreamTableManager implements DbalTableManager, TableGainingColumns
{
    public const FEATURE_NAME = 'event_stream';

    /**
     * @param array<string> $tableNames
     * @param array<string> $aggregateTableNames
     * @param array<string, array{stream: string, configuration: string, configured: bool}> $streamsWithoutConnection
     * @param array<ConnectionFactory|null> $defaultConnectionFactories
     */
    public function __construct(
        private array $tableNames,
        private bool  $isUsed,
        private ?string $consoleInvocationPrefix = null,
        private ?string $connectionReferenceName = null,
        private array $aggregateTableNames = [],
        private array $streamsWithoutConnection = [],
        private array $defaultConnectionFactories = [],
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
        $this->refuseAnEmptyTableBesideTheOneOnTheDefaultConnection($connection);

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
        return new Definition(self::class, [$this->tableNames, $this->isUsed, $this->consoleInvocationPrefix, $this->connectionReferenceName, $this->aggregateTableNames, $this->streamsWithoutConnection, $this->streamsWithoutConnection === [] ? [] : [new Reference(DbalConnectionReference::DEFAULT, ContainerImplementation::NULL_ON_INVALID_REFERENCE)]]);
    }

    public function getMissingTableInstructions(): string
    {
        return MissingTableInstructions::build(self::FEATURE_NAME, implode(', ', $this->tableNames), $this->consoleInvocationPrefix, $this->connectionReferenceName);
    }

    private function refuseAnEmptyTableBesideTheOneOnTheDefaultConnection(Connection $connection): void
    {
        foreach ($this->streamsWithoutConnection as $tableName => $stream) {
            if (EventStreamSchemaFactory::for($connection)->tableExists($connection, $tableName)) {
                continue;
            }

            foreach ($this->defaultConnections() as $defaultConnection) {
                if (EventStreamSchemaFactory::for($defaultConnection)->tableExists($defaultConnection, $tableName)) {
                    $default = DbalConnectionReference::DEFAULT;
                    throw ConfigurationException::create(
                        "The table '{$tableName}' of the stream '{$stream['stream']}' does not exist on connection '{$this->connectionReferenceName}', but a table of that name exists on the default connection '{$default}'. "
                        . "A stream without a connection of its own is on the connection of the default stream, StreamConfiguration::forDefault('{$this->connectionReferenceName}'), so the set-up would create an empty table there and the events in the other one would not be read. "
                        . "If they are the events of this stream, say so: {$stream['configuration']}->withConnection('{$default}'). "
                        . "If they are not, or have been moved, use {$stream['configuration']}->withConnection('{$this->connectionReferenceName}'), and the set-up creates the table.",
                        DbalEventSourcingErrorCode::StreamTableOnDefaultConnection,
                    );
                }
            }
        }
    }

    /**
     * @return Connection[]
     */
    private function defaultConnections(): array
    {
        $connections = [];
        foreach (array_filter($this->defaultConnectionFactories) as $connectionFactory) {
            if ($connectionFactory instanceof MultiTenantConnectionFactory) {
                return $connectionFactory->databaseConnectionsOfEveryTenant();
            }

            /** @var DbalContext $context */
            $context = $connectionFactory->createContext();
            $connections[] = $context->getDbalConnection();
        }

        return $connections;
    }
}
