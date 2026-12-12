<?php

declare(strict_types=1);

namespace Ecotone\Kafka\Inbound;

use Ecotone\Messaging\Handler\Logger\LoggingGateway;
use RdKafka\KafkaConsumer;
use RdKafka\Message as KafkaMessage;
use RdKafka\TopicPartition;

/**
 * Coordinates batch commits for Kafka offset tracking
 *
 * Tracks messages processed in the current batch and determines when to commit
 * based on the configured commit interval.
 *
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
class BatchCommitCoordinator
{
    /**
     * @var array<string, array<int, int>>
     */
    private array $messagesHandledInBatch = [];
    /**
     * @var array<string, array<int, int>>
     */
    private array $nextOffsetsCommitted = [];
    private int $messagesHandledTotal = 0;

    public function __construct(
        private int $commitInterval,
        public readonly KafkaConsumer $consumer,
        private LoggingGateway $loggingGateway,
        private string $endpointId,
        private IntervalCommit $intervalCommit,
    ) {
    }

    public function getEndpointId(): string
    {
        return $this->endpointId;
    }

    /**
     * Record that a message was processed and commit if interval reached
     *
     * @param KafkaMessage $message The Kafka message that was processed
     */
    public function increaseMessageHandling(KafkaMessage $message): void
    {
        $this->messagesHandledTotal++;
        $this->messagesHandledInBatch[$message->topic_name][$message->partition] = $message->offset;

        if (! $this->shouldCommit()) {
            return;
        }

        $nextOffsetsToConsume = $this->nextOffsetsToConsume($this->messagesHandledInBatch);
        try {
            $this->recordCommitted($this->intervalCommit->commit(consumer: $this->consumer, nextOffsetsToConsume: $nextOffsetsToConsume));
            $this->messagesHandledTotal = 0;
        } catch (\RdKafka\Exception $exception) {
            $this->recordCommitFailure(reason: $exception->getMessage(), context: ['exception' => $exception, 'topic_partitions' => $nextOffsetsToConsume]);
        }
    }

    /**
     * @param TopicPartition[] $partitions
     */
    public function recordAnswerOfTheBroker(int $error, array $partitions): void
    {
        $answer = $this->intervalCommit->answerOfTheBroker(error: $error, partitions: $partitions);
        if ($answer->error !== RD_KAFKA_RESP_ERR_NO_ERROR) {
            $this->recordCommitFailure(reason: rd_kafka_err2str($answer->error), context: ['error' => $answer->error, 'topic_partitions' => $answer->refused]);
        }
        $this->recordCommitted($answer->committed);
    }

    /**
     * @param TopicPartition[] $committedPartitions
     */
    private function recordCommitted(array $committedPartitions): void
    {
        $committedForTheFirstTime = [];
        foreach ($committedPartitions as $committedPartition) {
            $topic = $committedPartition->getTopic();
            $partition = $committedPartition->getPartition();
            if (isset($this->messagesHandledInBatch[$topic][$partition]) && $this->messagesHandledInBatch[$topic][$partition] < $committedPartition->getOffset()) {
                unset($this->messagesHandledInBatch[$topic][$partition]);
            }
            if (($this->nextOffsetsCommitted[$topic][$partition] ?? -1) < $committedPartition->getOffset()) {
                $this->nextOffsetsCommitted[$topic][$partition] = $committedPartition->getOffset();
                $committedForTheFirstTime[] = $committedPartition;
            }
        }
        $this->messagesHandledInBatch = array_filter($this->messagesHandledInBatch);
        if ($committedForTheFirstTime === []) {
            return;
        }

        $this->loggingGateway->info('Message batch committed', [
            'topic_partitions' => $committedForTheFirstTime,
        ]);
    }

    /**
     * @param array<string, mixed> $context
     */
    private function recordCommitFailure(string $reason, array $context): void
    {
        $this->loggingGateway->error('Failed to commit message batch, it is committed with the next commit or when its partitions are taken: ' . $reason, $context);
    }

    public function forceCommitAll(): void
    {
        if ($this->commit($this->messagesHandledInBatch)) {
            $this->reset();
        }
    }

    public function hasUncommittedMessages(): bool
    {
        return $this->messagesHandledInBatch !== [];
    }

    /**
     * @param TopicPartition[] $revokedPartitions
     */
    public function commitRevokedPartitions(array $revokedPartitions): void
    {
        $handledInRevokedPartitions = [];
        foreach ($revokedPartitions as $revokedPartition) {
            $topic = $revokedPartition->getTopic();
            $partition = $revokedPartition->getPartition();
            if (isset($this->messagesHandledInBatch[$topic][$partition])) {
                $handledInRevokedPartitions[$topic][$partition] = $this->messagesHandledInBatch[$topic][$partition];
                unset($this->messagesHandledInBatch[$topic][$partition]);
            }
        }
        $this->messagesHandledInBatch = array_filter($this->messagesHandledInBatch);
        if ($this->messagesHandledInBatch === []) {
            $this->reset();
        }

        $this->commit($handledInRevokedPartitions);
    }

    /**
     * @param array<string, array<int, int>> $handledOffsets
     * @return TopicPartition[]
     */
    private function nextOffsetsToConsume(array $handledOffsets): array
    {
        $topicPartitions = [];
        foreach ($handledOffsets as $topic => $partitions) {
            foreach ($partitions as $partition => $offset) {
                $topicPartitions[] = new TopicPartition(topic: $topic, partition: $partition, offset: $offset + 1);
            }
        }

        return $topicPartitions;
    }

    /**
     * @param array<string, array<int, int>> $handledOffsets
     */
    private function commit(array $handledOffsets): bool
    {
        $topicPartitions = $this->nextOffsetsToConsume($handledOffsets);

        if (count($topicPartitions) === 0) {
            return true;
        }

        try {
            $this->consumer->commit($topicPartitions);
            $this->recordCommitted($topicPartitions);

            return true;
        } catch (\RdKafka\Exception $exception) {
            $this->recordCommitFailure(reason: $exception->getMessage(), context: ['exception' => $exception, 'topic_partitions' => $topicPartitions]);

            return false;
        }
    }

    /**
     * Check if we should commit based on the interval
     */
    private function shouldCommit(): bool
    {
        return $this->messagesHandledTotal >= $this->commitInterval;
    }

    /**
     * Reset the batch counter (used after failures)
     */
    private function reset(): void
    {
        $this->messagesHandledInBatch = [];
        $this->messagesHandledTotal = 0;
    }
}
