<?php

declare(strict_types=1);

namespace Ecotone\Api\EventSourcing;

use Ecotone\Api\EventSourcing\ErrorCode\DbalEventSourcingErrorCode;
use Ecotone\Api\ExtensionObject\BaseEventSourcingConfiguration;
use Ecotone\Api\Scheduling\Duration;
use Ecotone\EventSourcing\Config\StreamSettingOnEventSourcingConfigurationGuard;
use Ecotone\Messaging\Config\ConfigurationException;

/**
 * licence Apache-2.0
 */
final class EventSourcingConfiguration extends BaseEventSourcingConfiguration
{
    public const LOAD_BATCH_SIZE = 1000;
    public const DEFAULT_EVENT_STREAM_TABLE_NAME = 'ecotone_event_stream';
    public const GAP_TRACKING_MAX_POSITIONS_BEHIND = 5000;
    public const GAP_TRACKING_CUT_OFF_AFTER_IN_HOURS = 8;

    private int $loadBatchSize = self::LOAD_BATCH_SIZE;
    public readonly string $eventStoreReferenceName;
    private int $gapTrackingMaxPositionsBehind = self::GAP_TRACKING_MAX_POSITIONS_BEHIND;
    private Duration $gapTrackingCutOffAfter;

    private function __construct(string $eventStoreReferenceName = EventStore::class)
    {
        $this->eventStoreReferenceName = $eventStoreReferenceName;
        $this->gapTrackingCutOffAfter = Duration::hours(self::GAP_TRACKING_CUT_OFF_AFTER_IN_HOURS);

        parent::__construct();
    }

    public static function create(?string $connectionReferenceName = null, string $eventStoreReferenceName = EventStore::class): static
    {
        StreamSettingOnEventSourcingConfigurationGuard::assertNoConnectionIsNamed($connectionReferenceName);

        return new self($eventStoreReferenceName);
    }

    public static function createWithDefaults(): static
    {
        return new self();
    }

    public static function withDefaults(): static
    {
        return new self();
    }

    public function withLoadBatchSize(int $loadBatchSize): static
    {
        $this->loadBatchSize = $loadBatchSize;

        return $this;
    }

    public function withDefaultEventStreamTableName(string $defaultEventStreamTableName): static
    {
        throw StreamSettingOnEventSourcingConfigurationGuard::tableOfDefaultStreamIsNamed($defaultEventStreamTableName);
    }

    public function withGapTracking(int $maxPositionsBehind = self::GAP_TRACKING_MAX_POSITIONS_BEHIND, ?Duration $cutOffAfter = null): static
    {
        $cutOffAfter ??= Duration::hours(self::GAP_TRACKING_CUT_OFF_AFTER_IN_HOURS);
        if ($maxPositionsBehind < 1) {
            throw ConfigurationException::create("EventSourcingConfiguration::withGapTracking(maxPositionsBehind: {$maxPositionsBehind}) cannot track any gap: a skipped position is kept for an event committed late only while it is at most that many positions behind the newest projected event. Pass 1 or more (the default is " . self::GAP_TRACKING_MAX_POSITIONS_BEHIND . ').', DbalEventSourcingErrorCode::GapTrackingMaxPositionsBehindBelowOne);
        }
        if (! $cutOffAfter->isPositive()) {
            throw ConfigurationException::create("EventSourcingConfiguration::withGapTracking(cutOffAfter: {$cutOffAfter->inSeconds()} seconds) cannot track any gap: cutOffAfter is how long a skipped position is kept for an event committed late, before it is cut off. Pass a positive duration (the default is " . self::GAP_TRACKING_CUT_OFF_AFTER_IN_HOURS . ' hours).', DbalEventSourcingErrorCode::GapTrackingCutOffNotPositive);
        }
        $this->gapTrackingMaxPositionsBehind = $maxPositionsBehind;
        $this->gapTrackingCutOffAfter = $cutOffAfter;

        return $this;
    }

    public function getGapTrackingMaxPositionsBehind(): int
    {
        return $this->gapTrackingMaxPositionsBehind;
    }

    public function getGapTrackingCutOffAfter(): Duration
    {
        return $this->gapTrackingCutOffAfter;
    }

    public function getLoadBatchSize(): int
    {
        return $this->loadBatchSize;
    }
}
