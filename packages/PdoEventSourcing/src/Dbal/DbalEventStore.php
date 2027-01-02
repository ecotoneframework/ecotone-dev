<?php

declare(strict_types=1);

namespace Ecotone\EventSourcing\Dbal;

use function array_key_exists;
use function array_pop;
use function count;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\Exception as DriverExceptionInterface;
use Doctrine\DBAL\Exception\NotNullConstraintViolationException;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Ecotone\Api\ErrorCode\EventSourcingErrorCode;
use Ecotone\Api\EventSourcing\AppendCondition;
use Ecotone\Api\EventSourcing\ErrorCode\DbalEventSourcingErrorCode;
use Ecotone\Api\EventSourcing\Event;
use Ecotone\Api\EventSourcing\EventCriteria;
use Ecotone\Api\EventSourcing\EventStore;
use Ecotone\Api\EventSourcing\FieldType;
use Ecotone\Api\EventSourcing\LoadedEvents;
use Ecotone\Api\EventSourcing\MetadataMatcher;
use Ecotone\Api\EventSourcing\Operator;
use Ecotone\Api\Gateway\EcotoneClockInterface;
use Ecotone\Api\Messaging\ConcurrencyException;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Dbal\Connection\DbalContext;
use Ecotone\Dbal\DbalReconnectableConnectionFactory;
use Ecotone\EventSourcing\Database\MissingEventStreamTable;
use Ecotone\EventSourcing\Dbal\Tag\DbalTagCollaborator;
use Ecotone\EventSourcing\Dbal\Tag\TagBackfillReport;
use Ecotone\EventSourcing\EventSerializer;
use Ecotone\EventSourcing\EventStore\AppendStrategy\AppendableStore;
use Ecotone\EventSourcing\EventStore\AppendStrategy\AppendStrategy;
use Ecotone\EventSourcing\EventStore\DecisionLoad;
use Ecotone\EventSourcing\EventStore\GuardedTagBump;
use Ecotone\EventSourcing\Projecting\ProjectionInvariantGuard;
use Ecotone\EventSourcing\StreamTableRegistry;
use Ecotone\Messaging\Config\ConfigurationException;
use Ecotone\Messaging\Support\InvalidArgumentException;

use function implode;

use Interop\Queue\ConnectionFactory;

use function is_bool;
use function is_int;
use function json_decode;
use function json_encode;

use Symfony\Component\Uid\Uuid;
use Throwable;

/**
 * licence Apache-2.0
 */
final class DbalEventStore implements EventStore, AppendableStore, GuardedTagBump, DecisionLoad
{
    private const COLUMNS = ['event_id', 'event_name', 'payload', 'metadata', 'created_at'];

    private AppendStrategy $appendStrategy;

    private DbalTagCollaborator $tagCollaborator;

    /**
     * @param array<string, ConnectionFactory|null> $connectionFactories
     */
    public function __construct(
        private StreamTableRegistry $streamTableRegistry,
        private array $connectionFactories,
        private EventSerializer $eventSerializer,
        private int $loadBatchSize,
        DbalTagCollaborator $tagCollaborator,
        private ProjectionInvariantGuard $projectionInvariantGuard,
        AppendStrategy $appendStrategy,
        private MissingEventStreamTable $missingEventStreamTable,
        private EcotoneClockInterface $clock,
    ) {
        $this->tagCollaborator = $tagCollaborator;
        $this->appendStrategy = $appendStrategy;
    }

    public function appendTo(string $streamName, array $streamEvents, ?AppendCondition $appendCondition = null): void
    {
        if ($streamEvents === []) {
            return;
        }

        $this->appendStrategy->append($this, $streamName, $streamEvents, $appendCondition);
    }

    public function appendEventsUnconditionally(string $streamName, array $events): void
    {
        $connection = $this->connectionFor($streamName);
        $schema = EventStreamSchemaFactory::for($connection);
        $tableName = $this->streamTableRegistry->tableFor($streamName);

        $this->insertEventRows($connection, $schema, $streamName, $tableName, $this->rowsToAppend($streamName, $events));
    }

    /**
     * @param object[]|array[] $events
     * @return array<array{0: string, 1: string, 2: string, 3: string, 4: string}>
     */
    public function rowsToAppend(string $streamName, array $events): array
    {
        $rows = [];
        foreach ($events as $eventToConvert) {
            $row = $this->convertToRow($eventToConvert);
            $this->assertProjectionInvariant($streamName, $row[1], $eventToConvert);
            $rows[] = $row;
        }

        return $rows;
    }

    public function appendEventsWithAggregateCondition(string $streamName, array $events, AppendCondition $appendCondition): void
    {
        $this->assertAggregateVersionMatches($streamName, $appendCondition);
        $this->appendEventsUnconditionally($streamName, $events);
    }

    public function appendEventsWithTagCondition(string $streamName, array $events, ?AppendCondition $appendCondition): void
    {
        if ($appendCondition !== null && $appendCondition->hasAggregateCondition()) {
            $this->assertAggregateVersionMatches($streamName, $appendCondition);
        }

        $connection = $this->connectionFor($streamName);
        $schema = EventStreamSchemaFactory::for($connection);
        $tableName = $this->streamTableRegistry->tableFor($streamName);

        $this->tagCollaborator->appendEventsWithTagCondition($this, $connection, $schema, $tableName, $streamName, $events, $appendCondition);
    }

    private function assertAggregateVersionMatches(string $streamName, AppendCondition $appendCondition): void
    {
        $aggregateType = $appendCondition->aggregateType();
        $aggregateId = (string) $appendCondition->aggregateId();
        $expectedVersion = (int) $appendCondition->expectedAggregateVersion();

        $currentVersion = $this->currentAggregateVersion($streamName, $aggregateType, $aggregateId);
        if ($currentVersion !== $expectedVersion) {
            throw ConcurrencyException::forStaleAggregate((string) $aggregateType, $aggregateId, $expectedVersion, $currentVersion);
        }
    }

    private function currentAggregateVersion(string $streamName, ?string $aggregateType, string $aggregateId): int
    {
        $connection = $this->connectionFor($streamName);
        $schema = EventStreamSchemaFactory::for($connection);

        $where = [$schema->metadataFieldExpression(MessageHeaders::EVENT_AGGREGATE_ID, false) . ' = ?'];
        $parameters = [$aggregateId];
        if ($aggregateType !== null) {
            $where[] = $schema->metadataFieldExpression(MessageHeaders::EVENT_AGGREGATE_TYPE, false) . ' = ?';
            $parameters[] = $aggregateType;
        }

        $tableName = $this->streamTableRegistry->tableFor($streamName);

        try {
            return (int) $connection->fetchOne(
                'SELECT MAX(' . $schema->metadataFieldExpression(MessageHeaders::EVENT_AGGREGATE_VERSION, true) . ') FROM '
                . $schema->quoteIdentifier($tableName)
                . ' WHERE ' . implode(' AND ', $where),
                $parameters,
            );
        } catch (TableNotFoundException) {
            throw $this->missingAppendTargetException($tableName, $streamName);
        }
    }

    public function delete(string $streamName): void
    {
        $connection = $this->connectionFor($streamName);
        $schema = EventStreamSchemaFactory::for($connection);
        $tableName = $this->streamTableRegistry->tableFor($streamName);

        $this->refuseDroppingTableThatWouldCommitTheSurroundingTransaction($connection, $streamName, $tableName);
        $this->tagCollaborator->deleteTagIndexFor($connection, $tableName);

        $connection->executeStatement($schema->dropTableSql($tableName));
    }

    private function refuseDroppingTableThatWouldCommitTheSurroundingTransaction(Connection $connection, string $streamName, string $tableName): void
    {
        if (! $connection->isTransactionActive() || ! $connection->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            return;
        }

        throw ConfigurationException::create(
            "Event stream '{$streamName}' cannot be deleted inside a database transaction on MySQL/MariaDB: "
            . "deleting a stream drops its table '{$tableName}', and DDL implicitly commits the surrounding transaction there, "
            . 'so everything written before it would be committed even if the message fails afterwards. '
            . 'Delete the stream outside any database transaction instead: '
            . 'mark the command handler, asynchronous handler or #[ConsoleCommand] that deletes it with #[WithoutDatabaseTransaction] '
            . '(each runs inside a transaction by default), '
            . 'turn the transaction off for that entry point with DbalConfiguration::withTransactionOnCommandBus(false), '
            . 'withTransactionOnAsynchronousEndpoints(false) or withTransactionOnConsoleCommands(false), '
            . 'commit your own transaction before calling EventStore::delete(), '
            . 'or move the deletion out of #[ProjectionReset], which always runs inside the projection\'s transaction, '
            . 'into #[ProjectionDelete] and delete the projection before rebuilding it. '
            . 'Otherwise run the event store on PostgreSQL or SQLite, where DDL is transactional.',
            DbalEventSourcingErrorCode::StreamDeletedInsideTransaction
        );
    }

    public function loadByCriteria(EventCriteria $criteria): LoadedEvents
    {
        return $this->loadBeside($this->tagCollaborator->streamToReadBeside($criteria), $criteria);
    }

    public function loadForDecisionOn(string $streamName, EventCriteria $criteria, string $handlerName): LoadedEvents
    {
        $this->tagCollaborator->assertReadableBeside(streamName: $streamName, criteria: $criteria, handlerName: $handlerName);

        return $this->loadBeside($streamName, $criteria);
    }

    private function loadBeside(string $streamName, EventCriteria $criteria): LoadedEvents
    {
        return $this->tagCollaborator->loadByCriteria(eventStore: $this, connection: $this->connectionFor($streamName), streamName: $streamName, criteria: $criteria);
    }

    public function bumpTagsGuarded(AppendCondition $appendCondition): void
    {
        $this->tagCollaborator->bumpTagsGuarded($this, $this->connectionFor(StreamTableRegistry::DEFAULT_STREAM), $appendCondition);
    }

    public function backfillTagsForStream(
        string $streamName,
        ?string $onlyEventName,
        ?int $fromNo,
        int $batchSize,
        bool $dryRun,
        bool $skipUndeserializable,
        TagBackfillReport $report,
    ): void {
        $connection = $this->connectionFor($streamName);
        $schema = EventStreamSchemaFactory::for($connection);
        $tableName = $this->streamTableRegistry->tableFor($streamName);

        $this->tagCollaborator->backfillTagsForStream($this, $connection, $schema, $tableName, $streamName, $onlyEventName, $fromNo, $batchSize, $dryRun, $skipUndeserializable, $report);
    }

    /**
     * @param int[] $eventNos
     * @return array<int, Event>
     */
    public function loadEventsByNumbers(Connection $connection, string $tableName, array $eventNos): array
    {
        $placeholders = implode(', ', array_fill(0, count($eventNos), '?'));

        $rows = $connection->executeQuery(
            'SELECT no, event_name, payload, metadata FROM ' . EventStreamSchemaFactory::for($connection)->quoteIdentifier($tableName) . " WHERE no IN ({$placeholders})",
            $eventNos,
            array_fill(0, count($eventNos), ParameterType::INTEGER)
        )->fetchAllAssociative();

        $events = [];
        foreach ($rows as $row) {
            $events[(int) $row['no']] = $this->convertToEvent($row, true);
        }

        return $events;
    }

    /**
     * @return array<array<string, mixed>>
     */
    public function loadRowBatch(Connection $connection, EventStreamSchema $schema, string $tableName, int $fromNo, ?string $onlyEventName, int $limit): array
    {
        $where = ['no >= ?'];
        $parameters = [$fromNo];
        $types = [ParameterType::INTEGER];
        if ($onlyEventName !== null) {
            $where[] = 'event_name = ?';
            $parameters[] = $onlyEventName;
            $types[] = ParameterType::STRING;
        }

        return $connection->executeQuery(
            'SELECT no, event_id, event_name, payload, metadata FROM ' . $schema->quoteIdentifier($tableName)
            . ' WHERE ' . implode(' AND ', $where) . ' ORDER BY no ASC LIMIT ' . $limit,
            $parameters,
            $types
        )->fetchAllAssociative();
    }

    /**
     * @param array<array{0: string, 1: string, 2: string, 3: string, 4: string}> $rows
     */
    public function insertEventRows(Connection $connection, EventStreamSchema $schema, string $streamName, string $tableName, array $rows): void
    {
        $rowPlaces = '(' . implode(', ', array_fill(0, count(self::COLUMNS), '?')) . ')';
        $sql = 'INSERT INTO ' . $schema->quoteIdentifier($tableName) . ' (' . implode(', ', self::COLUMNS) . ') VALUES '
            . implode(', ', array_fill(0, count($rows), $rowPlaces));

        $parameters = [];
        foreach ($rows as $row) {
            foreach ($row as $value) {
                $parameters[] = $value;
            }
        }

        try {
            $connection->executeStatement($sql, $parameters);
        } catch (TableNotFoundException) {
            throw $this->missingAppendTargetException($tableName, $streamName);
        } catch (UniqueConstraintViolationException $exception) {
            throw new ConcurrencyException($exception->getMessage(), DbalEventSourcingErrorCode::ConcurrentAppendUniqueConstraintViolated, $exception);
        } catch (NotNullConstraintViolationException $exception) {
            throw $this->legacyAggregateConstraintException($connection, $tableName, $exception);
        } catch (DriverExceptionInterface $exception) {
            if ($exception->getSQLState() === '23514') {
                throw $this->legacyAggregateConstraintException($connection, $tableName, $exception);
            }

            throw $exception;
        }
    }

    private function legacyAggregateConstraintException(Connection $connection, string $tableName, Throwable $previous): ConfigurationException
    {
        $platform = $connection->getDatabasePlatform();

        $fix = $platform instanceof PostgreSQLPlatform
            ? sprintf(
                'SET lock_timeout = \'2s\'; ALTER TABLE %s DROP CONSTRAINT IF EXISTS aggregate_version_not_null, '
                . 'DROP CONSTRAINT IF EXISTS aggregate_type_not_null, DROP CONSTRAINT IF EXISTS aggregate_id_not_null;',
                EventStreamSchemaFactory::for($connection)->quoteIdentifier($tableName),
            )
            : sprintf(
                'MODIFY each generated aggregate column (aggregate_version, aggregate_type, aggregate_id) on `%s` '
                . 'without NOT NULL, restating its expression.',
                $tableName,
            );

        return ConfigurationException::create(sprintf(
            "An event with no aggregate metadata could not be appended to '%s' -- this stream still enforces its "
            . '1.x NOT NULL constraints on the aggregate columns, which reject an aggregate-less decision-model '
            . "event. Fix:\n%s\n\n(Driver message: %s)",
            $tableName,
            $fix,
            $previous->getMessage(),
        ), DbalEventSourcingErrorCode::LegacyAggregateConstraintRejectedEvent);
    }

    public function hasStream(string $streamName): bool
    {
        $connection = $this->connectionFor($streamName);

        return EventStreamSchemaFactory::for($connection)->tableExists($connection, $this->streamTableRegistry->tableFor($streamName));
    }

    public function load(
        string $streamName,
        int $fromNumber = 1,
        ?int $count = null,
        ?MetadataMatcher $metadataMatcher = null,
        bool $deserialize = true
    ): iterable {
        if ($fromNumber < 1) {
            throw new InvalidArgumentException('fromNumber must be >= 1', EventSourcingErrorCode::EventStoreFromNumberBelowOne);
        }

        if ($count !== null && $count < 1) {
            throw new InvalidArgumentException("count must be >= 1 or null, got {$count}: it caps how many events are loaded, so 0 would load none. Pass null to load every event that matches.", EventSourcingErrorCode::EventStoreCountBelowOne);
        }

        $connection = $this->connectionFor($streamName);
        $schema = EventStreamSchemaFactory::for($connection);
        $tableName = $this->streamTableRegistry->tableFor($streamName);

        [$where, $parameters, $types] = $this->createWhereClause($schema, $metadataMatcher);

        return $this->selectEvents($connection, $schema, $tableName, $where, $parameters, $types, $fromNumber, $count, $deserialize);
    }

    /**
     * @param string[] $eventNames
     */
    public function loadAggregateEvents(
        string $streamName,
        ?string $aggregateType,
        string $aggregateId,
        int $fromVersion = 1,
        ?int $count = null,
        array $eventNames = [],
        bool $deserialize = true
    ): iterable {
        if ($fromVersion < 1) {
            throw new InvalidArgumentException('fromVersion must be >= 1', DbalEventSourcingErrorCode::FromVersionBelowOne);
        }

        if ($count !== null && $count < 1) {
            throw new InvalidArgumentException("count must be >= 1 or null, got {$count}: it caps how many events are loaded, so 0 would load none. Pass null to load every event that matches.", EventSourcingErrorCode::EventStoreCountBelowOne);
        }

        $connection = $this->connectionFor($streamName);
        $schema = EventStreamSchemaFactory::for($connection);
        $tableName = $this->streamTableRegistry->tableFor($streamName);

        [$where, $parameters, $types] = $this->createAggregateWhereClause($schema, $aggregateType, $aggregateId, $fromVersion, $eventNames);

        return $this->selectEvents($connection, $schema, $tableName, $where, $parameters, $types, 1, $count, $deserialize);
    }

    private function missingAppendTargetException(string $tableName, string $streamName): ConfigurationException
    {
        if (! $this->streamTableRegistry->isDeclared($streamName)) {
            return $this->missingEventStreamTable->undeclaredStreamAppendedToException($streamName, $this->streamTableRegistry->declaredStreamNames());
        }

        return $this->missingStreamTableException($tableName, $streamName);
    }

    public function missingStreamTableException(string $tableName, ?string $streamName = null): ConfigurationException
    {
        return $this->missingEventStreamTable->exceptionFor(
            $tableName,
            $streamName === null ? null : $this->streamTableRegistry->connectionReferenceFor($streamName),
        );
    }

    /**
     * @param string[] $eventNames
     * @return array{0: array<string>, 1: array<mixed>, 2: array<ParameterType>}
     */
    private function createAggregateWhereClause(EventStreamSchema $schema, ?string $aggregateType, string $aggregateId, int $fromVersion, array $eventNames): array
    {
        $where = [];
        $parameters = [];
        $types = [];

        if ($aggregateType !== null) {
            $where[] = $schema->metadataFieldExpression(MessageHeaders::EVENT_AGGREGATE_TYPE, false) . ' = ?';
            $parameters[] = $aggregateType;
            $types[] = ParameterType::STRING;
        }

        $where[] = $schema->metadataFieldExpression(MessageHeaders::EVENT_AGGREGATE_ID, false) . ' = ?';
        $parameters[] = $aggregateId;
        $types[] = ParameterType::STRING;

        $where[] = $schema->metadataFieldExpression(MessageHeaders::EVENT_AGGREGATE_VERSION, true) . ' >= ?';
        $parameters[] = $fromVersion;
        $types[] = ParameterType::INTEGER;

        if ($eventNames !== []) {
            $placeholders = implode(', ', array_fill(0, count($eventNames), '?'));
            $where[] = "event_name IN ({$placeholders})";
            foreach ($eventNames as $eventName) {
                $parameters[] = $eventName;
                $types[] = ParameterType::STRING;
            }
        }

        return [$where, $parameters, $types];
    }

    /**
     * @param array<string> $where
     * @param array<mixed> $parameters
     * @param array<ParameterType> $types
     * @return Event[]
     */
    private function selectEvents(Connection $connection, EventStreamSchema $schema, string $tableName, array $where, array $parameters, array $types, int $fromNumber, ?int $count, bool $deserialize): array
    {
        $where[] = 'no >= ?';
        $parameters[] = $fromNumber;
        $types[] = ParameterType::INTEGER;

        $events = [];
        $position = $fromNumber;
        $remaining = $count;

        while ($remaining === null || $remaining > 0) {
            $pageSize = $remaining === null ? $this->loadBatchSize : min($remaining, $this->loadBatchSize);
            $batchParameters = $parameters;
            $batchParameters[count($batchParameters) - 1] = $position;

            try {
                $rows = $connection->executeQuery(
                    'SELECT no, event_name, payload, metadata FROM ' . $schema->quoteIdentifier($tableName)
                    . ' WHERE ' . implode(' AND ', $where) . ' ORDER BY no ASC LIMIT ' . ($pageSize + 1),
                    $batchParameters,
                    $types
                )->fetchAllAssociative();
            } catch (TableNotFoundException) {
                throw $this->missingStreamTableException($tableName);
            }

            $furtherEventsFollowThisPage = count($rows) > $pageSize;
            if ($furtherEventsFollowThisPage) {
                array_pop($rows);
            }

            foreach ($rows as $row) {
                $events[] = $this->convertToEvent($row, $deserialize);
                $position = ((int) $row['no']) + 1;
            }

            if (! $furtherEventsFollowThisPage) {
                break;
            }

            if ($remaining !== null) {
                $remaining -= count($rows);
            }
        }

        return $events;
    }

    public function getConnectionForStream(string $streamName): Connection
    {
        return $this->connectionFor($streamName);
    }

    public function assertProjectionInvariant(string $streamName, string $eventName, object|array $eventToConvert): void
    {
        $metadata = $eventToConvert instanceof Event ? $eventToConvert->metadata : [];
        if (array_key_exists(MessageHeaders::EVENT_AGGREGATE_ID, $metadata)) {
            return;
        }

        $projectionName = $this->projectionInvariantGuard->projectionGuardingAggregatelessEvent($streamName, $eventName);
        if ($projectionName === null) {
            return;
        }

        throw ConfigurationException::create(
            "Cannot append event {$eventName} without an aggregate to stream '{$streamName}': "
            . "projection '{$projectionName}' handles this event and reads the stream by aggregate type "
            . '(#[Partitioned], #[FromAggregateStream], or #[FromStream] with an aggregateType), so it would never see it. '
            . 'Record the event with an aggregate, append it to a stream of its own, type the handlers of the projection on concrete events that do not include it, '
            . 'or make the projection a global one with #[FromStream] without an aggregateType, if it has to handle events without an aggregate.',
            DbalEventSourcingErrorCode::AggregatelessEventInPartitionedStream
        );
    }

    public function convertToRow(object|array $eventToConvert): array
    {
        $metadata = $eventToConvert instanceof Event ? $eventToConvert->metadata : [];
        if (! array_key_exists(MessageHeaders::TIMESTAMP, $metadata)) {
            $metadata[MessageHeaders::TIMESTAMP] = $this->clock->now()->unixTime()->inSeconds();
        }
        $serialized = $this->eventSerializer->serialize($eventToConvert);

        $eventId = array_key_exists(MessageHeaders::MESSAGE_ID, $metadata)
            ? (string) $metadata[MessageHeaders::MESSAGE_ID]
            : Uuid::v7()->toRfc4122();
        $createdAt = new DateTimeImmutable('@' . $metadata[MessageHeaders::TIMESTAMP], new DateTimeZone('UTC'));

        return [
            $eventId,
            $serialized->eventName,
            json_encode($serialized->getPayload(), JSON_THROW_ON_ERROR),
            json_encode((object) $metadata, JSON_THROW_ON_ERROR),
            $createdAt->format('Y-m-d\TH:i:s.u'),
        ];
    }

    public function convertToEvent(array $row, bool $deserialize): Event
    {
        return $this->eventSerializer->deserialize(
            $row['event_name'],
            json_decode($row['payload'], true, 512, JSON_THROW_ON_ERROR),
            json_decode($row['metadata'], true, 512, JSON_THROW_ON_ERROR) ?? [],
            $deserialize
        );
    }

    /**
     * @return array{0: array<string>, 1: array<mixed>, 2: array<ParameterType>}
     */
    private function createWhereClause(EventStreamSchema $schema, ?MetadataMatcher $metadataMatcher): array
    {
        $where = [];
        $parameters = [];
        $types = [];

        if ($metadataMatcher === null) {
            return [$where, $parameters, $types];
        }

        foreach ($metadataMatcher->data as $match) {
            /** @var FieldType $fieldType */
            $fieldType = $match['fieldType'];
            /** @var Operator $operator */
            $operator = $match['operator'];
            $value = $match['value'];

            $field = $fieldType === FieldType::METADATA
                ? $schema->metadataFieldExpression($match['field'], is_int($value))
                : $match['field'];

            $keepsMissingField = $fieldType === FieldType::METADATA && ($operator === Operator::NOT_EQUALS || $operator === Operator::NOT_IN);

            if (is_bool($value)) {
                $condition = "{$field} {$schema->operatorSql($operator)} {$schema->booleanLiteral($value)}";
                $where[] = $keepsMissingField ? "({$field} IS NULL OR {$condition})" : $condition;

                continue;
            }

            if ($operator === Operator::IN || $operator === Operator::NOT_IN) {
                if ($value === []) {
                    $where[] = $operator === Operator::IN ? '1 = 0' : '1 = 1';

                    continue;
                }

                $listedValues = implode(', ', array_map(
                    static fn (mixed $singleValue): string => is_bool($singleValue) ? $schema->booleanLiteral($singleValue) : '?',
                    $value,
                ));
                $where[] = $operator === Operator::IN
                    ? "{$field} IN ({$listedValues})"
                    : "({$field} IS NULL OR {$field} NOT IN ({$listedValues}))";
                foreach ($value as $singleValue) {
                    if (is_bool($singleValue)) {
                        continue;
                    }

                    $parameters[] = $singleValue;
                    $types[] = is_int($singleValue) ? ParameterType::INTEGER : ParameterType::STRING;
                }

                continue;
            }

            $condition = "{$field} {$schema->operatorSql($operator)} ?";
            $where[] = $keepsMissingField ? "({$field} IS NULL OR {$condition})" : $condition;
            $parameters[] = $value;
            $types[] = is_int($value) ? ParameterType::INTEGER : ParameterType::STRING;
        }

        return [$where, $parameters, $types];
    }

    private function connectionFor(string $streamName): Connection
    {
        $connectionReference = $this->streamTableRegistry->connectionReferenceFor($streamName);
        $connectionFactory = $this->connectionFactories[$connectionReference] ?? null;

        if ($connectionFactory === null) {
            throw new InvalidArgumentException("Connection `{$connectionReference}` used by event stream `{$streamName}` is not registered", DbalEventSourcingErrorCode::StreamConnectionNotRegistered);
        }

        /** @var DbalContext $context */
        $context = (new DbalReconnectableConnectionFactory($connectionFactory, $this->clock))->createContext();

        return $context->getDbalConnection();
    }
}
