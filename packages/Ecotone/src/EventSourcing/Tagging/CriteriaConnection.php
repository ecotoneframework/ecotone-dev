<?php

declare(strict_types=1);

namespace Ecotone\EventSourcing\Tagging;

use Ecotone\Api\ErrorCode\EventSourcingErrorCode;
use Ecotone\Api\EventSourcing\EventCriteria;
use Ecotone\Messaging\Config\ConfigurationException;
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
final class CriteriaConnection
{
    private const WHY_ONE_CONNECTION = 'Each connection counts its tags on its own and commits on its own, so no append could be guarded by all of them.';
    private const STORED_EVENTS_STAY = 'Changing the connection of a stream leaves the events it already holds on the old connection: move them first, otherwise the next decision reads an empty history.';
    private const TWO_NAMES_OF_ONE_DATABASE = 'Two reference names count as two connections, also when they lead to one database.';

    public function __construct(
        private readonly TagConnections $tagConnections,
        private readonly AggregateCounterTags $aggregateCounterTags,
    ) {
    }

    public function streamToReadBeside(EventCriteria $criteria): string
    {
        $streamNames = $this->streamNamesByPart($criteria, AggregateDefinitionResolver::DEFAULT_STREAM);

        if ($this->reachesOverSeveralConnections($streamNames)) {
            throw ConfigurationException::create(sprintf(
                'The criteria given to EventStore::loadByCriteria() reach over more than one connection: %s. %s '
                . 'Load the criteria of each connection with a loadByCriteria() of its own and guard an append of its own with each condition%s. %s%s %s',
                $this->describe($criteria, $streamNames),
                self::WHY_ONE_CONNECTION,
                $this->orOneConnectionFor($this->eventSourcedAggregatesIn($criteria)),
                $this->streamsToAdd($criteria, $streamNames),
                self::STORED_EVENTS_STAY,
                self::TWO_NAMES_OF_ONE_DATABASE,
            ), EventSourcingErrorCode::EventCriteriaOverSeveralConnections);
        }

        return array_values($streamNames)[0] ?? AggregateDefinitionResolver::DEFAULT_STREAM;
    }

    public function assertReadableBeside(string $streamName, EventCriteria $criteria, string $handlerName): void
    {
        $streamNames = $this->streamNamesByPart($criteria, $streamName);

        if ($this->reachesOverSeveralConnections([$streamName, ...array_values($streamNames)])) {
            throw ConfigurationException::create(sprintf(
                "%s appends to stream '%s' on %s, but the criteria it decides on reach over another connection: %s. %s "
                . 'Split the decision into two separate handlers, one for each connection%s. %s%s %s',
                $handlerName,
                $streamName,
                $this->tagConnections->describeConnectionOfStream($streamName),
                $this->describe($criteria, $streamNames),
                self::WHY_ONE_CONNECTION,
                $this->orOneConnectionFor([$handlerName, ...$this->eventSourcedAggregatesIn($criteria)]),
                $this->streamsToAdd($criteria, [$streamName, ...array_values($streamNames)]),
                self::STORED_EVENTS_STAY,
                self::TWO_NAMES_OF_ONE_DATABASE,
            ), EventSourcingErrorCode::EventCriteriaOverSeveralConnections);
        }
    }

    /**
     * @return array<string, string>
     */
    private function streamNamesByPart(EventCriteria $criteria, string $streamNameOfPlainTags): array
    {
        $streamNames = [];
        foreach ($this->aggregateClassesByTagName($criteria) as $tagName => $aggregateClass) {
            $streamNames[$tagName] = $aggregateClass === null ? $streamNameOfPlainTags : $this->tagConnections->streamCountingSavesOf($aggregateClass);
        }

        return $streamNames;
    }

    /**
     * @return array<string, ?class-string>
     */
    private function aggregateClassesByTagName(EventCriteria $criteria): array
    {
        $aggregateClasses = [];
        foreach ($criteria->branches() as $branch) {
            foreach ($branch->tags as $tag) {
                $aggregateClasses[$tag['name']] = $this->aggregateCounterTags->aggregateClassCountedBy($tag['name']);
            }
        }

        return $aggregateClasses;
    }

    /**
     * @param array<int|string, string> $streamNames
     */
    private function reachesOverSeveralConnections(array $streamNames): bool
    {
        return count(array_unique(array_map($this->tagConnections->connectionOfStream(...), $streamNames))) > 1;
    }

    /**
     * @param array<string, string> $streamNamesByPart
     */
    private function describe(EventCriteria $criteria, array $streamNamesByPart): string
    {
        $places = [];
        foreach ($this->aggregateClassesByTagName($criteria) as $tagName => $aggregateClass) {
            $places[] = $aggregateClass === null
                ? "tag '{$tagName}' is read on {$this->tagConnections->describeConnectionOfStream($streamNamesByPart[$tagName])}"
                : "changes of {$aggregateClass} are tracked {$this->tagConnections->describePlaceCountingSavesOf($aggregateClass)}";
        }

        return implode(', ', $places);
    }

    /**
     * @return class-string[]
     */
    private function eventSourcedAggregatesIn(EventCriteria $criteria): array
    {
        return array_values(array_filter($this->aggregateClassesByTagName($criteria), fn (?string $aggregateClass): bool => $aggregateClass !== null && $this->tagConnections->countsSavesBesideTheStreamOf($aggregateClass)));
    }

    /**
     * @param string[] $ownersOfStreams
     */
    private function orOneConnectionFor(array $ownersOfStreams): string
    {
        return ", or bring them to one connection with StreamConfiguration::create('<stream>')->withConnection('<connection>') for the stream of " . implode(' and of ', $ownersOfStreams);
    }

    /**
     * @param array<int|string, string> $streamNames
     */
    private function streamsToAdd(EventCriteria $criteria, array $streamNames): string
    {
        $connections = array_map($this->tagConnections->connectionOfStream(...), $streamNames);

        $sentences = '';
        foreach (array_filter($this->eventSourcedAggregatesIn($criteria), $this->tagConnections->declaresNoStream(...)) as $aggregateClass) {
            $otherConnection = array_values(array_diff($connections, [$this->tagConnections->connectionOfStream($this->tagConnections->streamCountingSavesOf($aggregateClass))]))[0];
            $sentences .= "{$aggregateClass} has no #[Stream], so it is in the default stream: to bring it to connection '{$otherConnection}', give it a stream of its own with #[Stream('<stream>')] and configure it with StreamConfiguration::create('<stream>')->withConnection('{$otherConnection}'). ";
        }

        return $sentences;
    }
}
