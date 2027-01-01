<?php

declare(strict_types=1);

namespace Ecotone\Kafka\Inbound;

use Ecotone\Api\ExtensionObject\PollingMetadata;
use Ecotone\Api\Kafka\ErrorCode\KafkaErrorCode;
use Ecotone\Api\Messaging\Message;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Api\Messaging\MessagePoller;
use Ecotone\Api\Scheduling\Duration;
use Ecotone\Api\Scheduling\SleepInterface;
use Ecotone\Kafka\Configuration\KafkaAdmin;
use Ecotone\Messaging\Conversion\ConversionService;
use Ecotone\Messaging\Execution\ExecutionScope;
use Ecotone\Messaging\Handler\Logger\LoggingGateway;
use Ecotone\Messaging\MessagingException;
use RdKafka\KafkaConsumer;
use RdKafka\Message as KafkaMessage;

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
final class KafkaInboundChannelAdapter implements MessagePoller
{
    public const MINIMUM_REQUIRED_TIME_FOR_LOAD_BALANCING = 10000;
    private const PAUSE_BETWEEN_POLLS_ON_COROUTINES_IN_MILLISECONDS = 5;
    private const SERVING_THE_GROUP_POLL_IN_MILLISECONDS = 10;

    public function __construct(
        protected KafkaAdmin                 $kafkaAdmin,
        protected InboundMessageConverter    $inboundMessageConverter,
        protected ConversionService          $conversionService,
        protected ?int                      $receiveTimeoutInMilliseconds,
        private LoggingGateway $loggingGateway,
        private int $commitIntervalInMessages,
        public readonly string $channelName,
        private SleepInterface $sleep,
    ) {
    }

    public function receiveWithTimeout(PollingMetadata $pollingMetadata): ?Message
    {
        $endpointId = $pollingMetadata->getEndpointId();
        $channelName = $pollingMetadata->polledChannelName ?? $this->channelName;
        $consumption = ExecutionScope::stateOf($this, static fn (): KafkaConsumptionOfExecution => KafkaConsumptionOfExecution::onCoroutines($pollingMetadata->coroutines));
        $consumption->consumes(endpointId: $endpointId, channelName: $channelName);
        $consumer = $this->kafkaAdmin->getConsumer(endpointId: $endpointId, channelName: $channelName, groupMember: $consumption->groupMember, consumersInTheProcess: $consumption->coroutines);
        $batchCommitCoordinator = $this->kafkaAdmin->getBatchCommitCoordinator(consumer: $consumer, endpointId: $endpointId, channelName: $channelName, groupMember: $consumption->groupMember, commitIntervalInMessages: $this->commitIntervalInMessages, intervalCommit: $consumption->intervalCommit);

        $receiveTimeoutInMilliseconds = $this->receiveTimeoutInMilliseconds ?? $this->kafkaAdmin->getRdKafkaConfiguration($channelName)->getReceiveTimeoutInMilliseconds();
        $timeoutInMilliseconds = $pollingMetadata->executionTimeLimitInMilliseconds > 0
            ? min($pollingMetadata->executionTimeLimitInMilliseconds, $receiveTimeoutInMilliseconds)
            : $receiveTimeoutInMilliseconds;
        if ($timeoutInMilliseconds <= self::MINIMUM_REQUIRED_TIME_FOR_LOAD_BALANCING && $consumer->getAssignment() === []) {
            $timeoutInMilliseconds = self::MINIMUM_REQUIRED_TIME_FOR_LOAD_BALANCING;
        }
        $message = $this->consumeUntilAMessageOrTheEndOfEveryAssignedPartition(
            consumer: $consumer,
            partitionsReadToTheEnd: $this->kafkaAdmin->getPartitionsReadToTheEnd(consumer: $consumer, endpointId: $endpointId, channelName: $channelName, groupMember: $consumption->groupMember),
            timeoutInMilliseconds: $timeoutInMilliseconds,
            sharesTheProcessWithOtherCoroutines: $consumption->sharesTheProcessWithOtherCoroutines,
        );

        // RD_KAFKA_RESP_ERR__ALL_BROKERS_DOWN, RD_KAFKA_RESP_ERR__ASSIGN_PARTITIONS, RD_KAFKA_RESP_ERR__REVOKE_PARTITIONS
        if (in_array($message->err, [RD_KAFKA_RESP_ERR__TIMED_OUT, RD_KAFKA_RESP_ERR__PARTITION_EOF,  RD_KAFKA_RESP_ERR__TRANSPORT])) {
            // This does happen when there is no topic, can't connect to broker, or simply consumer poll has reach time out
            return null;
        }

        if ($message->err === RD_KAFKA_RESP_ERR_NO_ERROR) {
            return $this->inboundMessageConverter->toMessage(
                $endpointId,
                $channelName,
                $consumer,
                $message,
                $this->conversionService,
                $batchCommitCoordinator
            )
                ->setHeader(MessageHeaders::INBOUND_REQUEST_CHANNEL, $channelName)
                ->build();
        }

        if (in_array($message->err, [RD_KAFKA_MSG_PARTITIONER_RANDOM, RD_KAFKA_MSG_PARTITIONER_CONSISTENT, RD_KAFKA_MSG_PARTITIONER_CONSISTENT_RANDOM, RD_KAFKA_MSG_PARTITIONER_MURMUR2, RD_KAFKA_MSG_PARTITIONER_MURMUR2_RANDOM])) {
            $this->loggingGateway->info(
                sprintf(
                    '%s hashing key is used for related topic',
                    match ($message->err) {
                        RD_KAFKA_MSG_PARTITIONER_RANDOM => 'Random',
                        RD_KAFKA_MSG_PARTITIONER_CONSISTENT => 'Consistent',
                        RD_KAFKA_MSG_PARTITIONER_CONSISTENT_RANDOM => 'Consistent random',
                        RD_KAFKA_MSG_PARTITIONER_MURMUR2 => 'MurMur2',
                        RD_KAFKA_MSG_PARTITIONER_MURMUR2_RANDOM => 'MurMur2 random',
                        default => 'Unknown'
                    }
                )
            );

            return null;
        }

        throw MessagingException::create("Unhandled error code: {$message->err}", KafkaErrorCode::UnhandledConsumerError);
    }

    public function onConsumerStop(): void
    {
        $consumption = ExecutionScope::existingStateOf($this, KafkaConsumptionOfExecution::class);
        $stoppingConsumer = $consumption?->takeConsumerThatPolledLast();
        if ($stoppingConsumer === null) {
            return;
        }

        foreach ($stoppingConsumer['channelNames'] as $channelName) {
            $this->kafkaAdmin->closeConsumer(
                endpointId: $stoppingConsumer['endpointId'],
                channelName: $channelName,
                groupMember: $consumption->groupMember,
                servingTheGroup: $consumption->sharesTheProcessWithOtherCoroutines
                    ? function (KafkaConsumer $consumer): void {
                        $this->consumeLettingOtherCoroutinesRun(consumer: $consumer, timeoutInMilliseconds: self::SERVING_THE_GROUP_POLL_IN_MILLISECONDS);
                    }
                : static function (KafkaConsumer $consumer): void {
                    $consumer->consume(self::SERVING_THE_GROUP_POLL_IN_MILLISECONDS);
                },
            );
        }
    }

    private function consumeUntilAMessageOrTheEndOfEveryAssignedPartition(KafkaConsumer $consumer, PartitionsReadToTheEnd $partitionsReadToTheEnd, int $timeoutInMilliseconds, bool $sharesTheProcessWithOtherCoroutines): KafkaMessage
    {
        $deadline = hrtime(true) + $timeoutInMilliseconds * 1_000_000;
        while (true) {
            $remainingInMilliseconds = max(0, intdiv($deadline - hrtime(true), 1_000_000));
            $message = $sharesTheProcessWithOtherCoroutines
                ? $this->consumeLettingOtherCoroutinesRun(consumer: $consumer, timeoutInMilliseconds: $remainingInMilliseconds)
                : $consumer->consume($remainingInMilliseconds);
            $partitionsReadToTheEnd->record($message);
            if ($message->err !== RD_KAFKA_RESP_ERR__PARTITION_EOF || $remainingInMilliseconds === 0 || $partitionsReadToTheEnd->everyAssignedPartitionIsReadToTheEnd()) {
                return $message;
            }
        }
    }

    private function consumeLettingOtherCoroutinesRun(KafkaConsumer $consumer, int $timeoutInMilliseconds): KafkaMessage
    {
        $deadline = hrtime(true) + $timeoutInMilliseconds * 1_000_000;
        while (true) {
            $message = $consumer->consume(0);
            if ($message->err !== RD_KAFKA_RESP_ERR__TIMED_OUT || hrtime(true) >= $deadline) {
                return $message;
            }
            $this->sleep->sleep(Duration::milliseconds(self::PAUSE_BETWEEN_POLLS_ON_COROUTINES_IN_MILLISECONDS));
        }
    }
}
