<?php

/*
 * licence Apache-2.0
 */
declare(strict_types=1);

namespace Ecotone\EventSourcing\Projecting\StreamSource;

use function count;

use DateTimeZone;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Ecotone\Api\EventSourcing\ErrorCode\DbalProjectingErrorCode;
use Ecotone\Api\Gateway\EcotoneClockInterface;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Api\Scheduling\DatePoint;
use Ecotone\Api\Scheduling\Duration;
use Ecotone\EventSourcing\Dbal\DbalEventStore;
use Ecotone\EventSourcing\Dbal\EventStreamSchemaFactory;
use Ecotone\EventSourcing\Projecting\StreamEvent;
use Ecotone\EventSourcing\StreamTableRegistry;
use Ecotone\Messaging\Support\Assert;
use Ecotone\Modelling\Config\Routing\BusRoutingMap;
use Ecotone\Projecting\StreamFilter;
use Ecotone\Projecting\StreamFilterRegistry;
use Ecotone\Projecting\StreamPage;
use Ecotone\Projecting\StreamSource;

use function in_array;
use function strlen;

class EventStoreGlobalStreamSource implements StreamSource
{
    /**
     * @param string[] $handledProjectionNames
     */
    public function __construct(
        private DbalEventStore $eventStore,
        private EcotoneClockInterface $clock,
        private StreamTableRegistry $streamTableRegistry,
        private StreamFilterRegistry $streamFilterRegistry,
        private TablesReadUnderSeveralReferenceNames $tablesReadUnderSeveralReferenceNames,
        private array $handledProjectionNames,
        private int $maxPositionsBehind = 5_000,
        private ?Duration $gapCutOffAfter = null,
    ) {
    }

    public function canHandle(string $projectionName): bool
    {
        return in_array($projectionName, $this->handledProjectionNames, true);
    }

    public function load(string $projectionName, ?string $lastPosition, int $count, ?string $partitionKey = null): StreamPage
    {
        Assert::null($partitionKey, 'Partition key is not supported for EventStoreGlobalStreamSource', code: DbalProjectingErrorCode::GlobalStreamWithPartitionKey);

        $streamFilters = $this->streamFilterRegistry->provide($projectionName);
        Assert::isTrue(count($streamFilters) > 0, "No stream filter found for projection: {$projectionName}", code: DbalProjectingErrorCode::StreamFilterNotFound);

        return $this->loadFromMultipleStreams(projectionName: $projectionName, streamFilters: $streamFilters, lastPosition: $lastPosition, count: $count);
    }

    /**
     * @return StreamEvent[]
     */
    private function loadTableEvents(string $streamName, GapAwarePosition $tracking, int $count): array
    {
        $connection = $this->eventStore->getConnectionForStream($streamName);
        $streamTable = $this->streamTableRegistry->tableFor($streamName);
        $quotedTable = EventStreamSchemaFactory::for($connection)->quoteIdentifier($streamTable);
        [$gapQueryPart, $gapQueryPartParams, $gapQueryPartParamTypes] = match (($gaps = $tracking->getGaps()) > 0) {
            true => ['OR no IN (:gaps)', ['gaps' => $gaps], ['gaps' => ArrayParameterType::INTEGER]],
            false => ['', [], []],
        };

        try {
            $query = $connection->executeQuery(<<<SQL
                SELECT no, event_name, payload, metadata, created_at
                    FROM {$quotedTable}
                    WHERE no > :position {$gapQueryPart}
                ORDER BY no
                LIMIT {$count}
                SQL, [
                'position' => $tracking->getPosition(),
                ...$gapQueryPartParams,
            ], $gapQueryPartParamTypes);

            $events = [];
            foreach ($query->iterateAssociative() as $row) {
                $events[] = new StreamEvent(
                    $row['event_name'],
                    json_decode($row['payload'], true),
                    json_decode($row['metadata'], true) ?? [],
                    (int) $row['no'],
                    $this->getTimestamp($row['created_at'])
                );
            }
        } catch (TableNotFoundException) {
            throw $this->eventStore->missingStreamTableException($streamTable, $streamName);
        }

        return $events;
    }

    /**
     * @param StreamFilter[] $streamFilters
     * @param array<string, mixed> $metadata
     */
    private function matchesAnyFilter(array $streamFilters, string $eventName, array $metadata): bool
    {
        foreach ($streamFilters as $streamFilter) {
            if ($streamFilter->aggregateType !== null && ($metadata[MessageHeaders::EVENT_AGGREGATE_TYPE] ?? null) !== $streamFilter->aggregateType) {
                continue;
            }
            if ($streamFilter->eventNames !== [] && ! $this->matchesEventName($streamFilter->eventNames, $eventName)) {
                continue;
            }

            return true;
        }

        return false;
    }

    /**
     * @param array<string> $eventNames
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

    /**
     * @param StreamFilter[] $streamFilters
     */
    private function loadFromMultipleStreams(string $projectionName, array $streamFilters, ?string $lastPosition, int $count): StreamPage
    {
        $positions = $this->decodeMultiStreamPositions($lastPosition);
        $cutoffTimestamp = $this->gapCutOffAfter ? $this->clock->now()->sub($this->gapCutOffAfter)->getTimestamp() : 0;

        $filtersByTable = [];
        foreach ($streamFilters as $streamFilter) {
            $filtersByTable[$this->tableOnItsConnection($streamFilter->streamName)][] = $streamFilter;
        }
        $filtersByTable = $this->joinReferenceNamesOfOneTable($projectionName, $filtersByTable);
        $limit = count($filtersByTable) <= 1 ? $count : (int) ceil($count / count($filtersByTable)) + 5;

        $tracking = [];
        $tableEvents = [];
        $offsets = [];
        foreach ($filtersByTable as $streamTable => $tableFilters) {
            $tracking[$streamTable] = $this->furthestPositionOf($tableFilters, $positions);
            $tableEvents[$streamTable] = $this->loadTableEvents(streamName: $tableFilters[0]->streamName, tracking: $tracking[$streamTable], count: $limit);
            $offsets[$streamTable] = 0;
        }

        $events = [];
        while (count($events) < $count) {
            $nextEvent = null;
            $nextTable = null;
            foreach ($filtersByTable as $streamTable => $tableFilters) {
                while (true) {
                    $candidate = $tableEvents[$streamTable][$offsets[$streamTable]] ?? null;
                    if ($candidate === null && count($tableEvents[$streamTable]) === $limit) {
                        $tableEvents[$streamTable] = $this->loadTableEvents(streamName: $tableFilters[0]->streamName, tracking: $tracking[$streamTable], count: $limit);
                        $offsets[$streamTable] = 0;
                        continue;
                    }
                    if ($candidate === null || $this->matchesAnyFilter($tableFilters, $candidate->eventName, $candidate->metadata)) {
                        break;
                    }

                    $tracking[$streamTable]->advanceTo($candidate->no, $candidate->timestamp > $cutoffTimestamp);
                    $offsets[$streamTable]++;
                }

                if ($candidate !== null && ($nextEvent === null || $candidate->timestamp < $nextEvent->timestamp)) {
                    $nextEvent = $candidate;
                    $nextTable = $streamTable;
                }
            }

            if ($nextEvent === null) {
                break;
            }

            $events[] = $nextEvent;
            $tracking[$nextTable]->advanceTo($nextEvent->no, $nextEvent->timestamp > $cutoffTimestamp);
            $offsets[$nextTable]++;
        }

        $newPositions = array_intersect_key($positions, array_flip(array_map(static fn (StreamFilter $streamFilter): string => $streamFilter->streamName, $streamFilters)));
        foreach ($tracking as $streamTable => $tableTracking) {
            $unprojectedFilledGaps = [];
            foreach (array_slice($tableEvents[$streamTable], $offsets[$streamTable]) as $unprojectedEvent) {
                if ($unprojectedEvent->no <= $tableTracking->getPosition()) {
                    $unprojectedFilledGaps[] = $unprojectedEvent->no;
                }
            }

            $tableTracking->cutOffGapsFurtherBehindThan($this->maxPositionsBehind);
            $this->cutOffGapsKeptTooLong($tableTracking, $filtersByTable[$streamTable][0]->streamName);
            $newPosition = (string) new GapAwarePosition(
                $tableTracking->getPosition(),
                [...$tableTracking->getGaps(), ...$unprojectedFilledGaps],
            );
            foreach ($filtersByTable[$streamTable] as $streamFilter) {
                $newPositions[$streamFilter->streamName] = $newPosition;
            }
        }

        return new StreamPage($events, $this->encodeMultiStreamPositions($newPositions));
    }

    private function tableOnItsConnection(string $streamName): string
    {
        return $this->streamTableRegistry->connectionReferenceFor($streamName) . ':' . $this->streamTableRegistry->tableFor($streamName);
    }

    /**
     * @param array<string, StreamFilter[]> $filtersByTable
     * @return array<string, StreamFilter[]>
     */
    private function joinReferenceNamesOfOneTable(string $projectionName, array $filtersByTable): array
    {
        foreach ($this->tablesReadUnderSeveralReferenceNames->of($projectionName) as $tableName) {
            $tableStartingWith = [];
            foreach ($filtersByTable as $streamTable => $tableFilters) {
                if ($this->streamTableRegistry->tableFor($tableFilters[0]->streamName) !== $tableName) {
                    continue;
                }
                $firstRow = $this->firstRowOf($tableFilters[0]->streamName);
                if ($firstRow === null) {
                    unset($filtersByTable[$streamTable]);
                    continue;
                }
                if (! isset($tableStartingWith[$firstRow])) {
                    $tableStartingWith[$firstRow] = $streamTable;
                    continue;
                }

                $filtersByTable[$tableStartingWith[$firstRow]] = [...$filtersByTable[$tableStartingWith[$firstRow]], ...$tableFilters];
                unset($filtersByTable[$streamTable]);
            }
        }

        return $filtersByTable;
    }

    private function firstRowOf(string $streamName): ?string
    {
        $connection = $this->eventStore->getConnectionForStream($streamName);
        $streamTable = $this->streamTableRegistry->tableFor($streamName);
        $quotedTable = EventStreamSchemaFactory::for($connection)->quoteIdentifier($streamTable);

        try {
            $row = $connection->executeQuery("SELECT no, event_id FROM {$quotedTable} ORDER BY no LIMIT 1")->fetchAssociative();
        } catch (TableNotFoundException) {
            throw $this->eventStore->missingStreamTableException($streamTable, $streamName);
        }

        return $row === false ? null : "{$row['no']}:{$row['event_id']}";
    }

    /**
     * @param StreamFilter[] $tableFilters
     * @param array<string, string> $positions
     */
    private function furthestPositionOf(array $tableFilters, array $positions): GapAwarePosition
    {
        $furthest = GapAwarePosition::fromString(null);
        foreach ($tableFilters as $streamFilter) {
            $stored = GapAwarePosition::fromString($positions[$streamFilter->streamName] ?? null);
            if ($stored->getPosition() > $furthest->getPosition()) {
                $furthest = $stored;
            }
        }

        return $furthest;
    }

    private function encodeMultiStreamPositions(array $positions): string
    {
        $encoded = '';
        foreach ($positions as $stream => $pos) {
            $encoded .= "{$stream}={$pos};";
        }
        return $encoded;
    }

    /**
     * @return array<string, string>
     */
    private function decodeMultiStreamPositions(?string $position): array
    {
        $result = [];
        if ($position === null || $position === '') {
            return $result;
        }
        $pairs = explode(';', $position);
        foreach ($pairs as $pair) {
            if ($pair === '' || ! str_contains($pair, '=')) {
                continue;
            }
            [$stream, $pos] = explode('=', $pair, 2);
            $result[$stream] = $pos;
        }
        return $result;
    }

    private function cutOffGapsKeptTooLong(GapAwarePosition $tracking, string $streamName): void
    {
        if ($this->gapCutOffAfter === null) {
            return;
        }
        $gaps = $tracking->getGaps();
        if (empty($gaps)) {
            return;
        }

        $minGap = $gaps[0];
        $maxGap = $gaps[count($gaps) - 1];

        $connection = $this->eventStore->getConnectionForStream($streamName);
        $quotedTable = EventStreamSchemaFactory::for($connection)->quoteIdentifier($this->streamTableRegistry->tableFor($streamName));
        $interleavedEvents = $connection->executeQuery(<<<SQL
            SELECT no, created_at
                FROM {$quotedTable}
                WHERE no >= :minPosition and no <= :maxPosition
            ORDER BY no
            LIMIT 100
            SQL, [
            'minPosition' => $minGap,
            'maxPosition' => $maxGap + 1,
        ])->iterateAssociative();

        $timestampThreshold = $this->clock->now()->sub($this->gapCutOffAfter)->unixTime()->inSeconds();

        $cutoffPosition = $minGap;
        foreach ($interleavedEvents as $event) {
            $interleavedEventPosition = $event['no'];
            $timestamp = $this->getTimestamp($event['created_at']);

            if ($timestamp > $timestampThreshold) {
                break;
            }
            if (in_array($interleavedEventPosition, $gaps, true)) {
                break;
            }
            if ($timestamp < $timestampThreshold && $interleavedEventPosition > $cutoffPosition) {
                $cutoffPosition = $interleavedEventPosition + 1;
            }
        }

        $tracking->cutoffGapsBelow($cutoffPosition);
    }

    private function getTimestamp(string $dateString): int
    {
        $dateString = str_replace('T', ' ', $dateString);
        if (strlen($dateString) === 19) {
            $dateString = $dateString . '.000';
        }
        return DatePoint::createFromFormat(
            'Y-m-d H:i:s.u',
            $dateString,
            new DateTimeZone('UTC')
        )->getTimestamp();
    }
}
