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
        $this->assertEveryNamedConnectionHasAStream($criteria, 'The criteria given to EventStore::loadByCriteria() read', AggregateDefinitionResolver::DEFAULT_STREAM, 'the default stream');
        $places = $this->placesOf($criteria, AggregateDefinitionResolver::DEFAULT_STREAM);

        if ($this->reachesOverSeveralConnections(array_values($places))) {
            throw ConfigurationException::create(sprintf(
                'The criteria given to EventStore::loadByCriteria() reach over more than one connection: %s. %s '
                . 'Load the criteria of each connection with a loadByCriteria() of its own and guard an append of its own with each condition%s%s. %s%s %s',
                implode(', ', array_keys($places)),
                self::WHY_ONE_CONNECTION,
                $this->readsAPlainTagOrNamesAConnection($criteria) ? ', or name one and the same connection with EventCriteria::onConnection()' : '',
                $this->orOneConnectionFor($this->eventSourcedAggregatesIn($criteria)),
                $this->streamsToAdd($criteria, array_values($places)),
                self::STORED_EVENTS_STAY,
                self::TWO_NAMES_OF_ONE_DATABASE,
            ), EventSourcingErrorCode::EventCriteriaOverSeveralConnections);
        }

        return array_values($places)[0] ?? AggregateDefinitionResolver::DEFAULT_STREAM;
    }

    public function assertReadableBeside(string $streamName, EventCriteria $criteria, string $handlerName): void
    {
        $this->assertEveryNamedConnectionHasAStream($criteria, "The criteria {$handlerName} decides on read", $streamName, 'the stream it appends to');
        $places = $this->placesOf($criteria, $streamName);

        if ($this->reachesOverSeveralConnections([$streamName, ...array_values($places)])) {
            throw ConfigurationException::create(sprintf(
                "%s appends to stream '%s' on %s, but the criteria it decides on reach over another connection: %s. %s "
                . 'Split the decision into two separate handlers, one for each connection%s%s. %s%s %s',
                $handlerName,
                $streamName,
                $this->tagConnections->describeConnectionOfStream($streamName),
                implode(', ', array_keys($places)),
                self::WHY_ONE_CONNECTION,
                $this->connectionsNamedBy($criteria) === [] ? '' : ', or leave EventCriteria::onConnection() out to read where the handler appends',
                $this->orOneConnectionFor([$handlerName, ...$this->eventSourcedAggregatesIn($criteria)]),
                $this->streamsToAdd($criteria, [$streamName, ...array_values($places)]),
                self::STORED_EVENTS_STAY,
                self::TWO_NAMES_OF_ONE_DATABASE,
            ), EventSourcingErrorCode::EventCriteriaOverSeveralConnections);
        }
    }

    private function assertEveryNamedConnectionHasAStream(EventCriteria $criteria, string $reader, string $streamReadWithoutIt, string $describedStreamReadWithoutIt): void
    {
        foreach ($this->connectionsNamedBy($criteria) as $connection) {
            if ($this->tagConnections->streamOn($connection) === null) {
                throw ConfigurationException::create(
                    "{$reader} on connection '{$connection}', with EventCriteria::onConnection('{$connection}'), " . $this->tagConnections->describeWaysToReadWhereAStreamIs(
                        connection: $connection,
                        settingName: 'onConnection()',
                        connectionReadWithoutIt: $this->tagConnections->connectionOfStream($streamReadWithoutIt),
                        streamReadWithoutIt: $describedStreamReadWithoutIt,
                    ),
                    EventSourcingErrorCode::TaggedReadOfUnknownConnection,
                );
            }
        }
    }

    /**
     * @return string[]
     */
    private function connectionsNamedBy(EventCriteria $criteria): array
    {
        return array_values(array_unique(array_filter(array_map(static fn (EventCriteria $branch): ?string => $branch->connection, $criteria->branches()), is_string(...))));
    }

    private function readsAPlainTagOrNamesAConnection(EventCriteria $criteria): bool
    {
        return $this->connectionsNamedBy($criteria) !== [] || in_array(null, $this->aggregateClassesByTagName($criteria), true);
    }

    /**
     * @return array<string, string>
     */
    private function placesOf(EventCriteria $criteria, string $streamNameOfPlainTags): array
    {
        $streamNamesByPlace = [];
        foreach ($criteria->branches() as $branch) {
            $streamNameOfBranch = $branch->connection === null ? $streamNameOfPlainTags : $this->tagConnections->streamOn($branch->connection);
            foreach ($this->aggregateClassesByTagName($branch) as $tagName => $aggregateClass) {
                if ($aggregateClass === null) {
                    $streamNamesByPlace["tag '{$tagName}' is read on {$this->tagConnections->describeConnectionOfStream($streamNameOfBranch)}"] = $streamNameOfBranch;
                    continue;
                }

                $streamNamesByPlace["changes of {$aggregateClass} are tracked {$this->tagConnections->describePlaceCountingSavesOf($aggregateClass)}"] = $this->tagConnections->streamCountingSavesOf($aggregateClass);
                if ($branch->connection !== null) {
                    $streamNamesByPlace["EventCriteria::onConnection() names connection '{$branch->connection}'"] = $streamNameOfBranch;
                }
            }
        }

        return $streamNamesByPlace;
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
     * @param string[] $streamNames
     */
    private function reachesOverSeveralConnections(array $streamNames): bool
    {
        return count(array_unique(array_map($this->tagConnections->connectionOfStream(...), $streamNames))) > 1;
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
        if ($ownersOfStreams === []) {
            return '';
        }

        return ", or bring them to one connection with StreamConfiguration::create('<stream>')->withConnection('<connection>') for the stream of " . implode(' and of ', $ownersOfStreams);
    }

    /**
     * @param string[] $streamNames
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
