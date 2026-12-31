<?php

/*
 * licence Apache-2.0
 */
declare(strict_types=1);

namespace Ecotone\EventSourcing\Projecting\PartitionState;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\InvalidFieldNameException;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\Dbal\ManagerRegistryConnectionFactory;
use Ecotone\Api\Dbal\MultiTenantConnectionFactory;
use Ecotone\Api\EventSourcing\ErrorCode\DbalProjectingErrorCode;
use Ecotone\Api\Messaging\ConcurrencyException;
use Ecotone\Dbal\AlreadyConnectedDbalConnectionFactory;
use Ecotone\Dbal\Database\MissingTableFailure;
use Ecotone\EventSourcing\Database\ProjectionStateTableManager;
use Ecotone\Messaging\Config\ConfigurationException;
use Ecotone\Projecting\NoOpTransaction;
use Ecotone\Projecting\ProjectionInitializationStatus;
use Ecotone\Projecting\ProjectionPartitionState;
use Ecotone\Projecting\ProjectionStateStorage;
use Ecotone\Projecting\Transaction;

use function in_array;
use function json_decode;
use function json_encode;
use function str_contains;

use Throwable;

class DbalProjectionStateStorage implements ProjectionStateStorage
{
    private const INITIALIZATION_STATUS_KEY = 'initialization_status';

    /**
     * @param string[]|null $projectionNames
     */
    public function __construct(
        private DbalConnectionFactory|ManagerRegistryConnectionFactory|MultiTenantConnectionFactory|AlreadyConnectedDbalConnectionFactory $connectionFactory,
        private ProjectionStateTableManager $tableManager,
        private ProjectionStateSharedByTenants $projectionStateSharedByTenants,
        private ?array $projectionNames = null,
    ) {
    }

    public function canHandle(string $projectionName): bool
    {
        $this->projectionStateSharedByTenants->refuse($projectionName);

        return $this->projectionNames === null || in_array($projectionName, $this->projectionNames, true);
    }

    public function getTableName(): string
    {
        return $this->tableManager->getTableName();
    }

    private function getConnection(): Connection
    {
        if ($this->connectionFactory instanceof MultiTenantConnectionFactory) {
            return $this->connectionFactory->getConnection();
        }

        return $this->connectionFactory->createContext()->getDbalConnection();
    }

    public function loadPartition(string $projectionName, ?string $partitionKey = null): ?ProjectionPartitionState
    {
        $tableName = $this->getTableName();
        $row = $this->onTable(fn () => $this->getConnection()->fetchAssociative(<<<SQL
            SELECT last_position, user_state, metadata, version FROM {$tableName}
            WHERE projection_name = :projectionName AND partition_key = :partitionKey
            SQL, [
            'projectionName' => $projectionName,
            'partitionKey' => $partitionKey ?? '',
        ]));
        if (! $row) {
            return null;
        }

        $metadata = $row['metadata'] ? json_decode($row['metadata'], true) : null;
        $status = isset($metadata[self::INITIALIZATION_STATUS_KEY]) ? ProjectionInitializationStatus::from($metadata[self::INITIALIZATION_STATUS_KEY]) : null;
        return new ProjectionPartitionState($projectionName, $partitionKey, $row['last_position'], json_decode($row['user_state'], true), $status, (int) $row['version']);
    }

    public function initPartition(string $projectionName, ?string $partitionKey = null): ?ProjectionPartitionState
    {
        $connection = $this->getConnection();
        $tableName = $this->getTableName();

        // Try to insert the partition state, ignoring if it already exists
        $insertQuery = match (true) {
            $connection->getDatabasePlatform() instanceof AbstractMySQLPlatform => <<<SQL
                INSERT INTO {$tableName} (projection_name, partition_key, last_position, user_state, metadata)
                VALUES (:projectionName, :partitionKey, :lastPosition, :userState, :metadata)
                ON DUPLICATE KEY UPDATE projection_name = projection_name -- no-op to ignore
                SQL,
            default => <<<SQL
                INSERT INTO {$tableName} (projection_name, partition_key, last_position, user_state, metadata)
                VALUES (:projectionName, :partitionKey, :lastPosition, :userState, :metadata)
                ON CONFLICT (projection_name, partition_key) DO NOTHING
                SQL,
        };

        $metadata = [
            self::INITIALIZATION_STATUS_KEY => ProjectionInitializationStatus::UNINITIALIZED->value,
        ];
        $rowsAffected = $this->onTable(fn () => $connection->executeStatement($insertQuery, [
            'projectionName' => $projectionName,
            'partitionKey' => $partitionKey ?? '',
            'lastPosition' => '',
            'userState' => json_encode(null),
            'metadata' => json_encode($metadata, JSON_THROW_ON_ERROR | JSON_FORCE_OBJECT),
        ]));

        // If no rows were affected, the partition already existed
        if ($rowsAffected === 0) {
            return null;
        }

        // Return the newly created state
        return new ProjectionPartitionState($projectionName, $partitionKey, null, null, ProjectionInitializationStatus::UNINITIALIZED, 0);
    }

    public function savePartition(ProjectionPartitionState $projectionState): void
    {
        $tableName = $this->getTableName();
        $metadata = [
            self::INITIALIZATION_STATUS_KEY => $projectionState->status?->value ?? ProjectionInitializationStatus::INITIALIZED->value,
        ];

        $savedRows = $this->onTable(fn () => $this->getConnection()->executeStatement(<<<SQL
            UPDATE {$tableName}
            SET last_position = :lastPosition, user_state = :userState, metadata = :metadata, version = version + 1
            WHERE projection_name = :projectionName AND partition_key = :partitionKey AND version = :version
            SQL, [
            'projectionName' => $projectionState->projectionName,
            'partitionKey' => $projectionState->partitionKey ?? '',
            'lastPosition' => $projectionState->lastPosition,
            'userState' => json_encode($projectionState->userState, JSON_THROW_ON_ERROR),
            'metadata' => json_encode($metadata, JSON_THROW_ON_ERROR | JSON_FORCE_OBJECT),
            'version' => $projectionState->version,
        ]));

        if ($savedRows === 0) {
            throw ConcurrencyException::forStaleProjection($projectionState->projectionName, $projectionState->partitionKey, $projectionState->version);
        }
    }

    public function init(string $projectionName): void
    {
        if (! $this->tableManager->isInitialized($this->getConnection())) {
            throw ConfigurationException::create($this->tableManager->getMissingTableInstructions(), DbalProjectingErrorCode::StateTableMissing);
        }
    }

    public function delete(string $projectionName): void
    {
        $tableName = $this->getTableName();
        $this->onTable(fn () => $this->getConnection()->executeStatement(<<<SQL
            DELETE FROM {$tableName} WHERE projection_name = :projectionName
            SQL, [
            'projectionName' => $projectionName,
        ]));
    }

    private function onTable(callable $statement): mixed
    {
        try {
            return $statement();
        } catch (Throwable $failure) {
            if (self::isAboutTheVersionColumnMissing($failure)) {
                throw ConfigurationException::create($this->tableManager->getMissingVersionColumnInstructions(), DbalProjectingErrorCode::StateVersionColumnMissing);
            }

            throw MissingTableFailure::explained($failure, $this->tableManager);
        }
    }

    private static function isAboutTheVersionColumnMissing(Throwable $failure): bool
    {
        if ($failure instanceof InvalidFieldNameException) {
            return true;
        }

        return $failure instanceof DriverException
            && str_contains($failure->getMessage(), 'no such column: version');
    }

    public function beginTransaction(): Transaction
    {
        $connection = $this->getConnection();
        if ($connection->isTransactionActive()) {
            return new NoOpTransaction();
        } else {
            $connection->beginTransaction();
            return new DbalTransaction($connection);
        }
    }
}
