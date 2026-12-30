<?php

declare(strict_types=1);

namespace Ecotone\Kafka\Inbound;

use RdKafka\KafkaConsumer;
use RdKafka\Message as KafkaMessage;
use RdKafka\TopicPartition;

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
final class PartitionsReadToTheEnd
{
    /**
     * @var array<string, true>
     */
    private array $readToTheEnd = [];

    public function __construct(public readonly KafkaConsumer $consumer)
    {
    }

    public function record(KafkaMessage $message): void
    {
        $partition = self::partitionOf(topicName: (string) $message->topic_name, partition: $message->partition);
        if ($message->err === RD_KAFKA_RESP_ERR__PARTITION_EOF) {
            $this->readToTheEnd[$partition] = true;

            return;
        }
        if ($message->err === RD_KAFKA_RESP_ERR_NO_ERROR) {
            unset($this->readToTheEnd[$partition]);
        }
    }

    /**
     * @param TopicPartition[] $partitions
     */
    public function forget(array $partitions): void
    {
        foreach ($partitions as $partition) {
            unset($this->readToTheEnd[self::partitionOf(topicName: (string) $partition->getTopic(), partition: $partition->getPartition())]);
        }
    }

    public function everyAssignedPartitionIsReadToTheEnd(): bool
    {
        $assignment = $this->consumer->getAssignment();
        if ($assignment === []) {
            return false;
        }
        foreach ($assignment as $partition) {
            if (! isset($this->readToTheEnd[self::partitionOf(topicName: (string) $partition->getTopic(), partition: $partition->getPartition())])) {
                return false;
            }
        }

        return true;
    }

    private static function partitionOf(string $topicName, int $partition): string
    {
        return $topicName . "\0" . $partition;
    }
}
