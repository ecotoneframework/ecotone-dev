<?php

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
declare(strict_types=1);

namespace Ecotone\Projecting\Config;

use Ecotone\Api\Messaging\Message;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Messaging\Handler\ParameterConverter;
use Ecotone\Projecting\AggregatePartitionKey;
use Ecotone\Projecting\StreamFilterRegistry;
use Ecotone\Projecting\StreamSourceRegistry;

class PartitionHeaderConverter implements ParameterConverter
{
    private const PARTITION_HEADERS = [MessageHeaders::EVENT_STREAM_NAME, MessageHeaders::EVENT_AGGREGATE_TYPE, MessageHeaders::EVENT_AGGREGATE_ID];

    public function __construct(
        private StreamFilterRegistry $streamFilterRegistry,
        private StreamSourceRegistry $streamSourceRegistry,
        private string $projectionName,
    ) {
    }

    /**
     * @return string[]
     */
    public function getArgumentFrom(Message $message): array
    {
        $headers = $message->getHeaders();
        if (array_filter(self::PARTITION_HEADERS, $headers->containsKey(...)) === []) {
            return [];
        }

        $streamName = $headers->get(MessageHeaders::EVENT_STREAM_NAME);
        $aggregateType = $headers->get(MessageHeaders::EVENT_AGGREGATE_TYPE);
        $partitionKey = AggregatePartitionKey::compose(streamName: $streamName, aggregateType: $aggregateType, aggregateId: $headers->get(MessageHeaders::EVENT_AGGREGATE_ID));

        return $this->streamSourceRegistry->isReadByUserlandSource($this->projectionName) || $this->isDeclared(streamName: $streamName, aggregateType: $aggregateType)
            ? [$partitionKey]
            : [];
    }

    private function isDeclared(string $streamName, string $aggregateType): bool
    {
        foreach ($this->streamFilterRegistry->provide($this->projectionName) as $streamFilter) {
            if ($streamFilter->streamName === $streamName && $streamFilter->aggregateType === $aggregateType) {
                return true;
            }
        }

        return false;
    }
}
