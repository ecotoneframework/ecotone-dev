<?php

/*
 * licence Apache-2.0
 */
declare(strict_types=1);

namespace Ecotone\Projecting\InMemory;

use function array_fill_keys;
use function array_keys;
use function count;

use Ecotone\Api\ErrorCode\ProjectingErrorCode;
use Ecotone\Api\EventSourcing\Event;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\EventSourcing\EventStore\InMemoryEventStore;
use Ecotone\EventSourcing\Mapping\EventMapper;
use Ecotone\Messaging\Support\Assert;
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
            $nextEvent = null;
            $nextStream = null;
            foreach ($filtersByStream as $streamName => $streamFilters) {
                $positions[$streamName] = $this->positionBeforeNextMatchingEvent($streamName, $streamFilters, $positions[$streamName]);
                $candidate = $this->eventStore->eventAt($streamName, $positions[$streamName] + 1);

                if ($candidate !== null && ($nextEvent === null || $this->timestampOf($candidate) < $this->timestampOf($nextEvent))) {
                    $nextEvent = $candidate;
                    $nextStream = $streamName;
                }
            }

            if ($nextEvent === null) {
                break;
            }

            $events[] = $nextEvent;
            $positions[$nextStream]++;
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
        Assert::isTrue(
            $filtersByStream !== [],
            "Projection '{$projectionName}' declares no stream, so there is nothing to read from the in-memory event store. Name the streams it reads with #[FromStream] or #[FromAggregateStream] on the projection class.",
            code: ProjectingErrorCode::ProjectionWithoutStreamSource,
        );

        return $filtersByStream;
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
            [$streamName, $position] = [...explode('=', $encodedPosition, 2), ''];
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
