<?php

/*
 * licence Apache-2.0
 */
declare(strict_types=1);

namespace Ecotone\Projecting;

/**
 * Value object representing a filter for stream-based projections.
 * Contains stream name, optional aggregate type, event names, and the tag with the connection it is read on.
 */
final class StreamFilter
{
    /**
     * @param array<string> $eventNames Event names to filter, empty array means no filtering
     */
    public function __construct(
        public readonly string $streamName,
        public readonly ?string $aggregateType = null,
        public readonly array $eventNames = [],
        public readonly ?string $tag = null,
        public readonly ?string $connection = null,
    ) {
    }
}
