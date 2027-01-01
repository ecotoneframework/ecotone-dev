<?php

declare(strict_types=1);

namespace Ecotone\EventSourcing\Dbal\Tag;

use Doctrine\DBAL\Connection;
use Ecotone\Api\EventSourcing\AppendCondition;
use Ecotone\Api\EventSourcing\EventCriteria;
use Ecotone\Api\EventSourcing\LoadedEvents;
use Ecotone\EventSourcing\Dbal\DbalEventStore;
use Ecotone\EventSourcing\Dbal\EventStreamSchema;
use Ecotone\EventSourcing\Tagging\DynamicConsistencyBoundaryDisabled;

/**
 * licence Apache-2.0
 */
final class OpenCoreDbalTagCollaborator implements DbalTagCollaborator
{
    public function streamToReadBeside(EventCriteria $criteria): string
    {
        throw DynamicConsistencyBoundaryDisabled::exception();
    }

    public function assertReadableBeside(string $streamName, EventCriteria $criteria, string $handlerName): void
    {
        throw DynamicConsistencyBoundaryDisabled::exception();
    }

    public function loadByCriteria(DbalEventStore $eventStore, Connection $connection, string $streamName, EventCriteria $criteria): LoadedEvents
    {
        throw DynamicConsistencyBoundaryDisabled::exception();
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
        throw DynamicConsistencyBoundaryDisabled::exception();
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
        throw DynamicConsistencyBoundaryDisabled::exception();
    }

    public function deleteTagIndexFor(Connection $connection, string $tableName): void
    {
    }

    public function bumpTagsGuarded(DbalEventStore $eventStore, Connection $connection, AppendCondition $appendCondition): void
    {
        throw DynamicConsistencyBoundaryDisabled::exception();
    }
}
