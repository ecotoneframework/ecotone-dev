<?php

declare(strict_types=1);

namespace Ecotone\EventSourcing\Dbal\Tag;

use Doctrine\DBAL\Connection;
use Ecotone\Api\EventSourcing\AppendCondition;
use Ecotone\Api\EventSourcing\EventCriteria;
use Ecotone\Api\EventSourcing\LoadedEvents;
use Ecotone\EventSourcing\Database\TagTableManager;
use Ecotone\EventSourcing\Dbal\DbalEventStore;
use Ecotone\EventSourcing\Dbal\EventStreamSchema;
use Ecotone\EventSourcing\StreamTableRegistry;
use Ecotone\EventSourcing\Tagging\CriteriaConnection;
use Ecotone\EventSourcing\Tagging\TagResolver;
use Ecotone\Messaging\Handler\Logger\LoggingGateway;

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
final class EnterpriseDbalTagCollaborator implements DbalTagCollaborator
{
    private DbalTagConditionalAppender $appender;

    private DbalTaggedEventReader $reader;

    private DbalTagBackfiller $backfiller;

    private DbalTagIndex $index;

    public function __construct(TagResolver $tagResolver, LoggingGateway $logger, TagTableManager $tagTableManager, private StreamTableRegistry $streamTableRegistry, private CriteriaConnection $criteriaConnection, TagTransactionRequirement $transactionRequirement, bool $taggedAppendRequiresTransaction)
    {
        $tables = new DbalTagTables($tagTableManager, $streamTableRegistry);
        $versions = new DbalTagVersionRegister($logger);
        $this->index = new DbalTagIndex();

        $this->appender = new DbalTagConditionalAppender(tagResolver: $tagResolver, tables: $tables, versions: $versions, index: $this->index, transactionRequirement: $transactionRequirement, taggedAppendRequiresTransaction: $taggedAppendRequiresTransaction);
        $this->reader = new DbalTaggedEventReader(tagResolver: $tagResolver, tables: $tables, versions: $versions, index: $this->index, streamTableRegistry: $streamTableRegistry);
        $this->backfiller = new DbalTagBackfiller(tagResolver: $tagResolver, tables: $tables, versions: $versions, index: $this->index, transactionRequirement: $transactionRequirement);
    }

    public function streamToReadBeside(EventCriteria $criteria): string
    {
        return $this->criteriaConnection->streamToReadBeside($criteria);
    }

    public function assertReadableBeside(string $streamName, EventCriteria $criteria, string $handlerName): void
    {
        $this->criteriaConnection->assertReadableBeside(streamName: $streamName, criteria: $criteria, handlerName: $handlerName);
    }

    public function loadByCriteria(DbalEventStore $eventStore, Connection $connection, string $streamName, EventCriteria $criteria): LoadedEvents
    {
        return $this->reader->loadByCriteria(eventStore: $eventStore, connection: $connection, streamName: $streamName, criteria: $criteria);
    }

    public function appendEventsWithTagCondition(
        DbalEventStore $eventStore,
        Connection $connection,
        EventStreamSchema $schema,
        string $tableName,
        string $streamName,
        array $events,
        ?AppendCondition $appendCondition,
    ): void {
        $appendCondition?->assertGuardsAppendTo($streamName, $this->streamTableRegistry->connectionReferenceFor($streamName));

        $this->appender->appendEventsWithTagCondition($eventStore, $connection, $schema, $tableName, $streamName, $events, $appendCondition);
    }

    public function backfillTagsForStream(
        DbalEventStore $eventStore,
        Connection $connection,
        EventStreamSchema $schema,
        string $tableName,
        string $streamName,
        ?string $onlyEventName,
        ?int $fromNo,
        int $batchSize,
        bool $dryRun,
        bool $skipUndeserializable,
        TagBackfillReport $report,
    ): void {
        $this->backfiller->backfillTagsForStream($eventStore, $connection, $schema, $tableName, $streamName, $onlyEventName, $fromNo, $batchSize, $dryRun, $skipUndeserializable, $report);
    }

    public function deleteTagIndexFor(Connection $connection, string $tableName): void
    {
        $this->index->deleteForStream($connection, $tableName);
    }

    public function bumpTagsGuarded(DbalEventStore $eventStore, Connection $connection, AppendCondition $appendCondition): void
    {
        $this->appender->bumpTagsGuarded($eventStore, $connection, $appendCondition);
    }
}
