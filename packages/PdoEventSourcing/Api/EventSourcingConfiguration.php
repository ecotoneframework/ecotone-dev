<?php

declare(strict_types=1);

namespace Ecotone\Api\EventSourcing;

use Ecotone\Api\Dbal\ExtensionObject\DbalConnectionReference;
use Ecotone\Api\ExtensionObject\BaseEventSourcingConfiguration;
use Ecotone\Api\Scheduling\Duration;
use InvalidArgumentException;

/**
 * licence Apache-2.0
 */
final class EventSourcingConfiguration extends BaseEventSourcingConfiguration
{
    public const LOAD_BATCH_SIZE = 1000;
    public const DEFAULT_EVENT_STREAM_TABLE_NAME = 'ecotone_event_stream';
    public const GAP_TRACKING_MAX_OFFSET = 5000;
    public const GAP_TRACKING_TIMEOUT_IN_SECONDS = 60;

    private int $loadBatchSize = self::LOAD_BATCH_SIZE;
    private string $defaultEventStreamTableName = self::DEFAULT_EVENT_STREAM_TABLE_NAME;
    public readonly string $eventStoreReferenceName;
    private string $connectionReferenceName;
    private bool $isInMemory = false;
    private int $gapTrackingMaxOffset = self::GAP_TRACKING_MAX_OFFSET;
    private Duration $gapTrackingTimeout;

    private function __construct(string $connectionReferenceName = DbalConnectionReference::DEFAULT, string $eventStoreReferenceName = EventStore::class)
    {
        $this->eventStoreReferenceName = $eventStoreReferenceName;
        $this->connectionReferenceName = $connectionReferenceName;
        $this->gapTrackingTimeout = Duration::seconds(self::GAP_TRACKING_TIMEOUT_IN_SECONDS);

        parent::__construct();
    }

    public static function create(string $connectionReferenceName = DbalConnectionReference::DEFAULT, string $eventStoreReferenceName = EventStore::class): static
    {
        return new self($connectionReferenceName, $eventStoreReferenceName);
    }

    public static function createWithDefaults(): static
    {
        return new self();
    }

    public static function withDefaults(): static
    {
        return new self();
    }

    public static function createInMemory(): static
    {
        $eventSourcingConfiguration = new self();
        $eventSourcingConfiguration->isInMemory = true;

        return $eventSourcingConfiguration;
    }

    public function withLoadBatchSize(int $loadBatchSize): static
    {
        $this->loadBatchSize = $loadBatchSize;

        return $this;
    }

    public function withDefaultEventStreamTableName(string $defaultEventStreamTableName): static
    {
        $this->defaultEventStreamTableName = $defaultEventStreamTableName;

        return $this;
    }

    public function withGapTracking(int $maxOffset = self::GAP_TRACKING_MAX_OFFSET, ?Duration $timeout = null): static
    {
        $timeout ??= Duration::seconds(self::GAP_TRACKING_TIMEOUT_IN_SECONDS);
        if ($maxOffset < 1) {
            throw new InvalidArgumentException("EventSourcingConfiguration::withGapTracking(maxOffset: {$maxOffset}) cannot track any gap: maxOffset is how many positions behind the newest projected event a gap is still waited for. Pass a maxOffset of 1 or more (the default is " . self::GAP_TRACKING_MAX_OFFSET . ').');
        }
        if (! $timeout->isPositive()) {
            throw new InvalidArgumentException("EventSourcingConfiguration::withGapTracking(timeout: {$timeout->inSeconds()} seconds) cannot track any gap: timeout is how long a gap is waited for before it is given up. Pass a positive timeout (the default is " . self::GAP_TRACKING_TIMEOUT_IN_SECONDS . ' seconds).');
        }
        $this->gapTrackingMaxOffset = $maxOffset;
        $this->gapTrackingTimeout = $timeout;

        return $this;
    }

    public function getGapTrackingMaxOffset(): int
    {
        return $this->gapTrackingMaxOffset;
    }

    public function getGapTrackingTimeout(): Duration
    {
        return $this->gapTrackingTimeout;
    }

    public function getLoadBatchSize(): int
    {
        return $this->loadBatchSize;
    }

    public function getDefaultEventStreamTableName(): string
    {
        return $this->defaultEventStreamTableName;
    }

    public function getConnectionReferenceName(): string
    {
        return $this->connectionReferenceName;
    }

    public function isInMemory(): bool
    {
        return $this->isInMemory;
    }
}
