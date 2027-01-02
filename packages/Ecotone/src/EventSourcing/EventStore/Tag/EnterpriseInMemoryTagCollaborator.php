<?php

declare(strict_types=1);

namespace Ecotone\EventSourcing\EventStore\Tag;

use function array_values;

use Ecotone\Api\EventSourcing\AppendCondition;
use Ecotone\Api\EventSourcing\EventCriteria;
use Ecotone\Api\EventSourcing\LoadedEvents;
use Ecotone\EventSourcing\EventStore\InMemoryEventStore;
use Ecotone\EventSourcing\Tagging\CriteriaConnection;
use Ecotone\EventSourcing\Tagging\TagConnections;
use Ecotone\EventSourcing\Tagging\TagResolver;
use Ecotone\Messaging\Handler\Logger\LoggingGateway;
use Ecotone\Modelling\AggregateFlow\SaveAggregate\AggregateResolver\AggregateDefinitionResolver;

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
final class EnterpriseInMemoryTagCollaborator implements InMemoryTagCollaborator
{
    /**
     * @var array<string, InMemoryTagVersionRegister>
     */
    private array $versionsByConnection = [];

    /**
     * @var array<string, InMemoryTagIndex>
     */
    private array $indexesByConnection = [];

    public function __construct(
        private readonly TagResolver $tagResolver,
        LoggingGateway $logger,
        private readonly TagConnections $tagConnections,
        private readonly CriteriaConnection $criteriaConnection,
    ) {
        foreach ($tagConnections->connectionNames() as $connection) {
            $this->versionsByConnection[$connection] = new InMemoryTagVersionRegister($logger);
            $this->indexesByConnection[$connection] = new InMemoryTagIndex();
        }
    }

    public function loadByCriteria(InMemoryEventStore $eventStore, EventCriteria $criteria): LoadedEvents
    {
        return $this->loadBeside(eventStore: $eventStore, streamName: $this->criteriaConnection->streamToReadBeside($criteria), criteria: $criteria);
    }

    public function loadForDecisionOn(InMemoryEventStore $eventStore, string $streamName, EventCriteria $criteria, string $handlerName): LoadedEvents
    {
        $this->criteriaConnection->assertReadableBeside(streamName: $streamName, criteria: $criteria, handlerName: $handlerName);

        return $this->loadBeside(eventStore: $eventStore, streamName: $streamName, criteria: $criteria);
    }

    private function loadBeside(InMemoryEventStore $eventStore, string $streamName, EventCriteria $criteria): LoadedEvents
    {
        $criteria = $this->tagResolver->withIdentifiersInAlphabeticalOrder($criteria);
        $connection = $this->tagConnections->connectionOfStream($streamName);
        $captured = $this->versionsByConnection[$connection]->capture($this->tagResolver->countedTagsOfCriteria($criteria));
        $events = $this->indexesByConnection[$connection]->eventsMatching(eventStore: $eventStore, criteria: $criteria, tagResolver: $this->tagResolver);

        return new LoadedEvents($events, AppendCondition::fromCapturedVersions(array_values($captured))->readOn($connection));
    }

    public function appendEventsWithTagCondition(InMemoryEventStore $eventStore, string $streamName, array $events, ?AppendCondition $appendCondition): void
    {
        $connection = $this->tagConnections->connectionOfStream($streamName);
        $versions = $this->versionsByConnection[$connection];
        $appendCondition?->assertGuardsAppendTo($streamName, $connection);

        $appended = $this->tagResolver->resolveAppend($events, $appendCondition);
        $expected = $appended->expectedVersions($versions->capture($appended->needingCapture()));

        $versions->assertUnchanged($expected);

        $firstEventNo = $eventStore->nextEventNumber($streamName);
        $eventStore->appendEventsUnconditionally($streamName, $events);
        $versions->bump($expected);
        $this->indexesByConnection[$connection]->record(streamName: $streamName, firstEventNo: $firstEventNo, sequencedTagsPerEvent: $appended->sequencedAfterBump($expected, $versions->currentVersions($appended->incremented())));
    }

    public function deleteTagIndexFor(string $streamName): void
    {
        $this->indexesByConnection[$this->tagConnections->connectionOfStream($streamName)]->deleteStream($streamName);
    }

    public function valuesOfTag(string $tagName, ?string $connection): array
    {
        return $this->indexesByConnection[$connection ?? $this->connectionOfTheDefaultStream()]->valuesOf($tagName);
    }

    public function bumpTagsGuarded(AppendCondition $appendCondition): void
    {
        $versions = $this->versionsByConnection[$this->connectionOfTheDefaultStream()];
        $appended = $this->tagResolver->resolveGuardedBump($appendCondition);
        $expected = $appended->expectedVersions($versions->capture($appended->needingCapture()));

        $versions->assertUnchanged($expected);
        $versions->bump($expected);
    }

    private function connectionOfTheDefaultStream(): string
    {
        return $this->tagConnections->connectionOfStream(AggregateDefinitionResolver::DEFAULT_STREAM);
    }
}
