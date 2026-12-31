<?php

/*
 * licence Apache-2.0
 */
declare(strict_types=1);

namespace Ecotone\Projecting\InMemory;

use function array_fill_keys;
use function array_keys;
use function count;

use Ecotone\Api\EventSourcing\Event;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\EventSourcing\EventStore\InMemoryEventStore;
use Ecotone\EventSourcing\Mapping\EventMapper;
use Ecotone\Modelling\Config\Routing\BusRoutingMap;
use Ecotone\Projecting\StreamFilter;
use Ecotone\Projecting\StreamFilterRegistry;
use Ecotone\Projecting\StreamPage;
use Ecotone\Projecting\StreamSource;

use function explode;
use function in_array;

final class InMemoryEventStoreStreamSource implements StreamSource
{
    /**
     * @param string[] $tagPartitionedProjectionNames
     */
    public function __construct(
        private InMemoryEventStore $eventStore,
        private StreamFilterRegistry $streamFilterRegistry,
        private EventMapper $eventMapper,
        private array $tagPartitionedProjectionNames,
    ) {
    }

    public function canHandle(string $projectionName): bool
    {
        return ! in_array($projectionName, $this->tagPartitionedProjectionNames, true);
    }

    public function load(string $projectionName, ?string $lastPosition, int $count, ?string $partitionKey = null): StreamPage
    {
        $filtersByStream = $this->filtersByStreamOf($projectionName);
        $positions = $this->positionsOf(array_keys($filtersByStream), $lastPosition);

        $events = [];
        while (count($events) < $count) {
            $positions = $this->positionsBeforeNextMatchingEvents($filtersByStream, $positions);
            $streamName = $this->streamOfEarliestNextEvent($positions);
            if ($streamName === null) {
                break;
            }

            $positions[$streamName]++;
            $events[] = $this->eventStore->eventAt($streamName, $positions[$streamName]);
        }

        return new StreamPage($events, $this->encodePositions($positions));
    }

    /**
     * @return array<string, StreamFilter[]>
     */
    private function filtersByStreamOf(string $projectionName): array
    {
        $filtersByStream = [];
        foreach ($this->streamFilterRegistry->provide($projectionName) as $streamFilter) {
            $filtersByStream[$streamFilter->streamName][] = $streamFilter;
        }

        return $filtersByStream;
    }

    /**
     * @param array<string, StreamFilter[]> $filtersByStream
     * @param array<string, int> $positions
     * @return array<string, int>
     */
    private function positionsBeforeNextMatchingEvents(array $filtersByStream, array $positions): array
    {
        foreach ($filtersByStream as $streamName => $streamFilters) {
            $positions[$streamName] = $this->positionBeforeNextMatchingEvent(streamName: $streamName, streamFilters: $streamFilters, position: $positions[$streamName]);
        }

        return $positions;
    }

    /**
     * @param array<string, int> $positions
     */
    private function streamOfEarliestNextEvent(array $positions): ?string
    {
        $earliestStreamName = null;
        $earliestTimestamp = null;
        foreach ($positions as $streamName => $position) {
            $event = $this->eventStore->eventAt($streamName, $position + 1);
            if ($event !== null && ($earliestTimestamp === null || $this->timestampOf($event) < $earliestTimestamp)) {
                $earliestStreamName = $streamName;
                $earliestTimestamp = $this->timestampOf($event);
            }
        }

        return $earliestStreamName;
    }

    /**
     * @param StreamFilter[] $streamFilters
     */
    private function positionBeforeNextMatchingEvent(string $streamName, array $streamFilters, int $position): int
    {
        while (($event = $this->eventStore->eventAt($streamName, $position + 1)) !== null && ! $this->matchesAnyFilter($streamFilters, $event)) {
            $position++;
        }

        return $position;
    }

    /**
     * @param StreamFilter[] $streamFilters
     */
    private function matchesAnyFilter(array $streamFilters, Event $event): bool
    {
        foreach ($streamFilters as $streamFilter) {
            if ($streamFilter->aggregateType !== null && ($event->metadata[MessageHeaders::EVENT_AGGREGATE_TYPE] ?? null) !== $streamFilter->aggregateType) {
                continue;
            }
            if ($streamFilter->eventNames === [] || $this->matchesEventName($streamFilter->eventNames, $this->eventMapper->mapEventToName($event))) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param string[] $eventNames
     */
    private function matchesEventName(array $eventNames, string $eventName): bool
    {
        foreach ($eventNames as $pattern) {
            if (BusRoutingMap::globMatch($pattern, $eventName)) {
                return true;
            }
        }

        return false;
    }

    private function timestampOf(Event $event): int
    {
        return (int) $event->metadata[MessageHeaders::TIMESTAMP];
    }

    /**
     * @param string[] $streamNames
     * @return array<string, int>
     */
    private function positionsOf(array $streamNames, ?string $lastPosition): array
    {
        $positions = array_fill_keys($streamNames, 0);
        foreach (explode(';', $lastPosition ?? '') as $encodedPosition) {
            [$streamName, $position] = [...explode(separator: '=', string: $encodedPosition, limit: 2), ''];
            if (isset($positions[$streamName])) {
                $positions[$streamName] = (int) $position;
            }
        }

        return $positions;
    }

    /**
     * @param array<string, int> $positions
     */
    private function encodePositions(array $positions): string
    {
        $encoded = '';
        foreach ($positions as $streamName => $position) {
            $encoded .= "{$streamName}={$position}:;";
        }

        return $encoded;
    }
}
