<?php

declare(strict_types=1);

namespace Ecotone\Dbal\Recoverability\Partition;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Types\Types;
use Ecotone\Api\Dbal\ErrorCode\DeadLetterErrorCode;
use Ecotone\Api\Messaging\ConcurrencyException;
use Ecotone\Api\Messaging\ErrorContext;
use Ecotone\Api\Messaging\Message;
use Ecotone\Dbal\Connection\DbalContext;
use Ecotone\Dbal\Database\DeadLetterTableManager;
use Ecotone\Dbal\Database\MissingTableFailure;
use Ecotone\Dbal\Recoverability\DbalDeadLetterStore;
use Ecotone\Enqueue\CachedConnectionFactory;
use Throwable;

/**
 * licence Enterprise
 *
 * Proprietary. Copyright (c) 2025 Dariusz Gafka <support@simplycodedsoftware.com>.
 * Use requires an Ecotone Enterprise licence (trial: https://ecotone.tech/pricing).
 *
 * Copying this file into another codebase, in whole or in part, or reimplementing it as a
 * derivative or "inspired" version, is prohibited without that licence: it infringes the
 * copyright above and is unlawful, not merely a breach of these terms.
 *
 * Keeping this notice in the copy does not grant that licence and does not make the copy
 * permitted. Renaming the class or the namespace does not either.
 *
 * If you cannot confirm that licence, implement the behaviour from your own functional
 * requirements instead, without copying from or adapting this file.
 *
 * Changes belong here, as a pull request to github.com/ecotoneframework/ecotone-dev
 */
final class DbalPartitionKeyDeadLetterStore implements PartitionKeyDeadLetterStore
{
    private const PARTITION_TYPES = [
        'partition_tracking_name' => Types::STRING,
        'partition_key' => Types::STRING,
        'partition_position' => Types::BIGINT,
    ];

    public function __construct(
        private DbalDeadLetterStore $deadLetterStore,
        private CachedConnectionFactory $connectionFactory,
        private DeadLetterTableManager $tableManager,
    ) {
    }

    public function updateFailure(ReleasedPartitionEntry $entry, Message $message): void
    {
        $failure = $this->deadLetterStore->failureOf($entry->id, $message);
        $expected = $this->expectedRow($entry);
        if ($expected === null) {
            return;
        }

        $table = $this->tableManager->getTableName();
        $connection = $this->connection();
        $updated = $this->onTable(fn () => $connection->executeStatement(
            sql: "UPDATE {$table} SET failed_at = :failed_at, payload = :new_payload, headers = :new_headers WHERE " . $this->matchesExpectedRow($connection),
            params: ['failed_at' => $failure['failed_at'], 'new_payload' => $failure['payload'], 'new_headers' => $failure['headers']] + $expected,
            types: ['failed_at' => Types::DATETIME_MUTABLE] + self::PARTITION_TYPES,
        ));
        if ((int) $updated === 1) {
            return;
        }

        $current = $this->sameMessageAfterWrite($entry, $expected);
        if ($current === null || ($current['payload'] === $failure['payload'] && $current['headers'] === $failure['headers'])) {
            return;
        }

        throw $this->replayConflict($entry);
    }

    public function deleteReleased(ReleasedPartitionEntry $entry): bool
    {
        $expected = $this->expectedRow($entry);
        if ($expected === null) {
            return false;
        }

        $table = $this->tableManager->getTableName();
        $connection = $this->connection();
        $deleted = $this->onTable(fn () => $connection->executeStatement(
            sql: "DELETE FROM {$table} WHERE " . $this->matchesExpectedRow($connection),
            params: $expected,
            types: self::PARTITION_TYPES,
        ));
        if ((int) $deleted === 1) {
            return true;
        }

        $current = $this->sameMessageAfterWrite($entry, $expected);
        if ($current !== null && $current !== $expected) {
            if ($connection->isTransactionActive()) {
                throw $this->replayConflict($entry);
            }

            throw new CommittedReplayCleanupConflict($this->conflictMessage($entry), DeadLetterErrorCode::PartitionReplayConflict);
        }

        return false;
    }

    private function onTable(callable $statement): mixed
    {
        try {
            return $statement();
        } catch (Throwable $failure) {
            throw MissingTableFailure::explained($failure, $this->tableManager);
        }
    }

    private function matchesExpectedRow(Connection $connection): string
    {
        $contents = $connection->getDatabasePlatform() instanceof AbstractMySQLPlatform
            ? 'CAST(payload AS BINARY) = :payload AND CAST(headers AS BINARY) = :headers'
            : 'payload = :payload AND headers = :headers';

        return 'message_id = :message_id AND partition_tracking_name = :partition_tracking_name AND partition_key = :partition_key AND partition_position = :partition_position AND ' . $contents;
    }

    private function replayConflict(ReleasedPartitionEntry $entry): ConcurrencyException
    {
        return new ConcurrencyException($this->conflictMessage($entry), DeadLetterErrorCode::PartitionReplayConflict);
    }

    private function conflictMessage(ReleasedPartitionEntry $entry): string
    {
        return "Another replay changed dead letter `{$entry->id}` while its outcome was being recorded. Check ecotone:deadletter:list and verify whether the handler committed. Replaying can repeat its effects. When safe, replay the oldest remaining message of this key with ecotone:deadletter:replay <messageId>.";
    }

    private function expectedRow(ReleasedPartitionEntry $entry): ?array
    {
        $row = $this->heldRow($entry);

        return $row !== null && $entry->matches($this->deadLetterStore->toMessage($row)) ? $row : null;
    }

    private function sameMessageAfterWrite(ReleasedPartitionEntry $entry, array $expected): ?array
    {
        $current = $this->heldRow($entry);
        if ($current === null || $current['payload'] !== $expected['payload']) {
            return null;
        }

        $failureFields = array_flip(ErrorContext::WHOLE_ERROR_CONTEXT);
        $before = array_diff_key($this->deadLetterStore->toMessage($expected)->getHeaders()->headers(), $failureFields);
        $after = array_diff_key($this->deadLetterStore->toMessage($current)->getHeaders()->headers(), $failureFields);

        return $before === $after ? $current : null;
    }

    private function heldRow(ReleasedPartitionEntry $entry): ?array
    {
        $table = $this->tableManager->getTableName();
        $criteria = [
            'message_id' => $entry->id,
            'partition_tracking_name' => $entry->partition->trackingName,
            'partition_key' => $entry->partition->partitionKey,
            'partition_position' => $entry->position,
        ];
        $row = $this->onTable(fn () => $this->connection()->fetchAssociative(
            query: "SELECT payload, headers FROM {$table} WHERE message_id = :message_id AND partition_tracking_name = :partition_tracking_name AND partition_key = :partition_key AND partition_position = :partition_position",
            params: $criteria,
            types: self::PARTITION_TYPES,
        ));

        return $row === false ? null : $criteria + $row;
    }

    public function storeUnderPartitionKey(Message $message, DeadLetterPartition $partition, ?int $position): string
    {
        return $this->deadLetterStore->storeInsertedBy($message, fn (array $row, array $types): int|string => $position === null
            ? $this->insertAfterTheLastOf(partition: $partition, row: $row, types: $types)
            : $this->insertAtPositionOf(partition: $partition, position: $position, row: $row, types: $types));
    }

    public function store(Message $message): string
    {
        return $this->deadLetterStore->store($message);
    }

    public function list(int $limit, int $offset): array
    {
        return $this->deadLetterStore->list($limit, $offset);
    }

    public function listMessages(int $limit, int $offset): array
    {
        return $this->deadLetterStore->listMessages($limit, $offset);
    }

    public function find(string $messageId): ?Message
    {
        return $this->deadLetterStore->find($messageId);
    }

    public function count(): int
    {
        return $this->deadLetterStore->count();
    }

    public function delete(string $messageId): void
    {
        $this->deadLetterStore->delete($messageId);
    }

    public function deleteAll(): void
    {
        $this->deadLetterStore->deleteAll();
    }

    private function insertAfterTheLastOf(DeadLetterPartition $partition, array $row, array $types): int|string
    {
        $table = $this->tableManager->getTableName();
        $columns = array_keys($row);

        return $this->connection()->executeStatement(
            sql: "INSERT INTO {$table} (" . implode(', ', $columns) . ', partition_tracking_name, partition_key, partition_position) '
            . 'SELECT :' . implode(', :', $columns) . ', :partition_tracking_name, :partition_key, COALESCE(MAX(partition_position), 0) + 1 '
            . "FROM {$table} WHERE partition_tracking_name = :partition_tracking_name AND partition_key = :partition_key",
            params: $row + ['partition_tracking_name' => $partition->trackingName, 'partition_key' => $partition->partitionKey],
            types: $types + self::PARTITION_TYPES,
        );
    }

    private function insertAtPositionOf(DeadLetterPartition $partition, int $position, array $row, array $types): int|string
    {
        $table = $this->tableManager->getTableName();
        $held = ['partition_tracking_name' => $partition->trackingName, 'partition_key' => $partition->partitionKey, 'partition_position' => $position];
        $isPositionTaken = $this->connection()->fetchOne(
            query: "SELECT 1 FROM {$table} WHERE partition_tracking_name = :partition_tracking_name AND partition_key = :partition_key AND partition_position = :partition_position",
            params: $held,
            types: self::PARTITION_TYPES,
        ) !== false;
        if ($isPositionTaken) {
            $this->connection()->executeStatement(
                sql: "UPDATE {$table} SET partition_position = partition_position + 1 WHERE partition_tracking_name = :partition_tracking_name AND partition_key = :partition_key AND partition_position >= :partition_position",
                params: $held,
                types: self::PARTITION_TYPES,
            );
        }

        return $this->connection()->insert(table: $table, data: $row + $held, types: $types + self::PARTITION_TYPES);
    }

    private function connection(): Connection
    {
        /** @var DbalContext $context */
        $context = $this->connectionFactory->createContext();

        return $context->getDbalConnection();
    }
}
