<?php

declare(strict_types=1);

namespace Ecotone\Kafka\Configuration;

use Closure;
use Ecotone\Api\Kafka\ErrorCode\KafkaErrorCode;
use Ecotone\Api\Kafka\KafkaBrokerConfiguration;
use Ecotone\Api\Kafka\KafkaConsumer as KafkaConsumerAttribute;
use Ecotone\Api\Kafka\KafkaConsumerConfiguration;
use Ecotone\Api\Kafka\KafkaPublisherConfiguration;
use Ecotone\Kafka\Inbound\BatchCommitCoordinator;
use Ecotone\Kafka\Inbound\IntervalCommit;
use Ecotone\Kafka\Inbound\PartitionsReadToTheEnd;
use Ecotone\Kafka\Outbound\KafkaDeliveryTracker;
use Ecotone\Messaging\Config\ConfigurationException;
use Ecotone\Messaging\Handler\ExpressionEvaluationService;
use Ecotone\Messaging\Handler\Logger\LoggingGateway;
use Exception;
use RdKafka\KafkaConsumer;
use RdKafka\Producer;
use RdKafka\ProducerTopic;
use RdKafka\TopicConf;
use RdKafka\TopicPartition;
use WeakReference;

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
final class KafkaAdmin
{
    public const PROCESS_GROUP_MEMBER = '';
    private const LEAVING_THE_GROUP_TIMEOUT_IN_MILLISECONDS = 5000;
    private const SERVING_THE_REVOKE_POLL_IN_MILLISECONDS = 10;
    private const PREFETCH_CONFIGURATION = 'queued.max.messages.kbytes';
    private const PREFETCH_OF_THE_PROCESS_IN_KILOBYTES = 65536;
    private const LEAST_PREFETCH_OF_A_CONSUMER_IN_KILOBYTES = 1024;

    /**
     * @var Producer[]
     */
    private array $initializedProducers = [];

    /**
     * @var KafkaConsumer[]
     */
    private array $initializedConsumers = [];

    /**
     * @var BatchCommitCoordinator[]
     */
    private array $batchCommitCoordinators = [];

    /**
     * @var PartitionsReadToTheEnd[]
     */
    private array $partitionsReadToTheEnd = [];

    /**
     * @var KafkaDeliveryTracker[]
     */
    private array $deliveryTrackers = [];

    /**
     * @param KafkaConsumerAttribute[] $consumerConfigurations
     * @param KafkaConsumerConfiguration[] $rdKafkaConsumerConfigurations
     * @param TopicConfiguration[] $topicConfigurations
     * @param KafkaPublisherConfiguration[] $publisherConfigurations
     * @param array<string, string> $topicReferenceMapping
     * @param array<string, KafkaBrokerConfiguration> $kafkaBrokerConfigurations
     */
    public function __construct(
        private array          $consumerConfigurations,
        private array          $rdKafkaConsumerConfigurations,
        private array          $topicConfigurations,
        private array          $publisherConfigurations,
        private array          $kafkaBrokerConfigurations,
        private array          $topicReferenceMapping,
        private LoggingGateway $loggingGateway,
        private ExpressionEvaluationService $expressionEvaluationService,
    ) {
    }

    public function __destruct()
    {
        $this->closeAllConsumers();
        $this->initializedProducers = [];
        $this->deliveryTrackers = [];
    }

    public function getRdKafkaConfiguration(string $channelName): KafkaConsumerConfiguration
    {
        if (! array_key_exists($channelName, $this->rdKafkaConsumerConfigurations)) {
            return KafkaConsumerConfiguration::createWithDefaults($channelName);
        }

        return $this->rdKafkaConsumerConfigurations[$channelName];
    }

    public function getConfigurationForTopic(string $referenceName): TopicConf
    {
        if (! array_key_exists($referenceName, $this->topicConfigurations)) {
            return TopicConfiguration::createWithDefaults($referenceName)->getConfig();
        }

        return $this->topicConfigurations[$referenceName]->getConfig();
    }

    public function getConfigurationForPublisher(string $referenceName): KafkaPublisherConfiguration
    {
        return $this->publisherConfigurations[$referenceName] ?? throw ConfigurationException::create("Publisher configuration for {$referenceName} not found", KafkaErrorCode::PublisherConfigurationNotFound);
    }

    public function getConsumer(string $endpointId, string $channelName, string $groupMember = self::PROCESS_GROUP_MEMBER, int $consumersInTheProcess = 1): KafkaConsumer
    {
        $consumerKey = $this->consumerKey(endpointId: $endpointId, channelName: $channelName, groupMember: $groupMember);
        if (! array_key_exists($consumerKey, $this->initializedConsumers)) {
            $configuration = $this->getRdKafkaConfiguration($channelName);
            $kafkaBrokerConfiguration = $this->kafkaBrokerConfigurations[$configuration->getBrokerConfigurationReference()];
            $conf = $configuration->getConfig();
            $kafkaConsumerConfig = $this->getConsumerConfiguration($endpointId, $channelName);

            $conf->set('group.id', $kafkaConsumerConfig->groupId);
            $conf->set('metadata.broker.list', implode(',', $kafkaBrokerConfiguration->bootstrapServers));
            if ($consumersInTheProcess > 1 && ! $configuration->isConfigured(self::PREFETCH_CONFIGURATION)) {
                $conf->set(self::PREFETCH_CONFIGURATION, (string) max(self::LEAST_PREFETCH_OF_A_CONSUMER_IN_KILOBYTES, intdiv(self::PREFETCH_OF_THE_PROCESS_IN_KILOBYTES, $consumersInTheProcess)));
            }
            $this->setLoggerCallbacks($conf, $endpointId);
            $this->setRebalanceCallback($conf, $consumerKey);
            $this->setOffsetCommitCallback($conf, $consumerKey);
            $consumer = new KafkaConsumer($conf);

            $topics = $this->getMappedTopicNames($this->resolveExpressions($kafkaConsumerConfig->getTopics()));
            $consumer->subscribe($topics);

            $this->initializedConsumers[$consumerKey] = $consumer;
        }

        return $this->initializedConsumers[$consumerKey];
    }

    public function getBatchCommitCoordinator(KafkaConsumer $consumer, string $endpointId, string $channelName, string $groupMember, int $commitIntervalInMessages, IntervalCommit $intervalCommit): BatchCommitCoordinator
    {
        $consumerKey = $this->consumerKey(endpointId: $endpointId, channelName: $channelName, groupMember: $groupMember);
        $batchCommitCoordinator = $this->batchCommitCoordinators[$consumerKey] ?? null;
        if ($batchCommitCoordinator === null || $batchCommitCoordinator->consumer !== $consumer) {
            $batchCommitCoordinator = new BatchCommitCoordinator(
                commitInterval: $commitIntervalInMessages,
                consumer: $consumer,
                loggingGateway: $this->loggingGateway,
                endpointId: $endpointId,
                intervalCommit: $intervalCommit,
            );
            $this->batchCommitCoordinators[$consumerKey] = $batchCommitCoordinator;
        }

        return $batchCommitCoordinator;
    }

    public function getPartitionsReadToTheEnd(KafkaConsumer $consumer, string $endpointId, string $channelName, string $groupMember): PartitionsReadToTheEnd
    {
        $consumerKey = $this->consumerKey(endpointId: $endpointId, channelName: $channelName, groupMember: $groupMember);
        $partitionsReadToTheEnd = $this->partitionsReadToTheEnd[$consumerKey] ?? null;
        if ($partitionsReadToTheEnd === null || $partitionsReadToTheEnd->consumer !== $consumer) {
            $partitionsReadToTheEnd = new PartitionsReadToTheEnd($consumer);
            $this->partitionsReadToTheEnd[$consumerKey] = $partitionsReadToTheEnd;
        }

        return $partitionsReadToTheEnd;
    }

    /**
     * @return array{consumer: KafkaConsumer, topics: string[]}
     */
    public function createGroupInspector(string $channelName): array
    {
        $configuration = $this->getRdKafkaConfiguration($channelName);
        $kafkaBrokerConfiguration = $this->kafkaBrokerConfigurations[$configuration->getBrokerConfigurationReference()];
        $conf = $configuration->getConfig();
        $kafkaConsumerConfig = $this->getConsumerConfiguration($channelName, $channelName);

        $conf->set('group.id', $kafkaConsumerConfig->groupId);
        $conf->set('metadata.broker.list', implode(',', $kafkaBrokerConfiguration->bootstrapServers));

        return [
            'consumer' => new KafkaConsumer($conf),
            'topics' => $this->getMappedTopicNames($this->resolveExpressions($kafkaConsumerConfig->getTopics())),
        ];
    }

    public function closeAllConsumers(): void
    {
        foreach (array_keys($this->initializedConsumers) as $consumerKey) {
            $this->closeConsumerByKey(consumerKey: $consumerKey, servingTheGroup: self::pollingTheConsumer(...));
        }
    }

    /**
     * @param Closure(KafkaConsumer): void $servingTheGroup
     */
    public function closeConsumer(string $endpointId, string $channelName, string $groupMember, Closure $servingTheGroup): void
    {
        $this->closeConsumerByKey(consumerKey: $this->consumerKey(endpointId: $endpointId, channelName: $channelName, groupMember: $groupMember), servingTheGroup: $servingTheGroup);
    }

    public function closeGivenConsumer(KafkaConsumer $consumer): void
    {
        $consumerKey = array_search($consumer, $this->initializedConsumers, strict: true);
        if ($consumerKey !== false) {
            $this->closeConsumerByKey(consumerKey: $consumerKey, servingTheGroup: self::pollingTheConsumer(...));
        }
    }

    /**
     * @param Closure(KafkaConsumer): void $servingTheGroup
     */
    private function closeConsumerByKey(string $consumerKey, Closure $servingTheGroup): void
    {
        if (! array_key_exists($consumerKey, $this->initializedConsumers)) {
            return;
        }

        try {
            $batchCommitCoordinator = $this->batchCommitCoordinators[$consumerKey] ?? null;
            if ($batchCommitCoordinator !== null) {
                $this->commitHandledMessagesBeforeLeaving(consumer: $this->initializedConsumers[$consumerKey], batchCommitCoordinator: $batchCommitCoordinator, servingTheGroup: $servingTheGroup);
            }
            $this->leaveTheGroup(consumer: $this->initializedConsumers[$consumerKey], servingTheGroup: $servingTheGroup);
        } catch (Exception $exception) {
            $this->loggingGateway->info('Failed to close consumer: ' . $exception->getMessage(), ['exception' => $exception]);
        } finally {
            unset($this->initializedConsumers[$consumerKey], $this->batchCommitCoordinators[$consumerKey], $this->partitionsReadToTheEnd[$consumerKey]);
        }
    }

    private function commitHandledMessagesBeforeLeaving(KafkaConsumer $consumer, BatchCommitCoordinator $batchCommitCoordinator, Closure $servingTheGroup): void
    {
        $batchCommitCoordinator->forceCommitAll();
        $deadline = hrtime(true) + self::LEAVING_THE_GROUP_TIMEOUT_IN_MILLISECONDS * 1_000_000;
        while ($batchCommitCoordinator->hasUncommittedMessages() && hrtime(true) < $deadline) {
            $servingTheGroup($consumer);
            $batchCommitCoordinator->forceCommitAll();
        }
    }

    private function leaveTheGroup(KafkaConsumer $consumer, Closure $servingTheGroup): void
    {
        $consumer->unsubscribe();
        $deadline = hrtime(true) + self::LEAVING_THE_GROUP_TIMEOUT_IN_MILLISECONDS * 1_000_000;
        while ($consumer->getAssignment() !== [] && hrtime(true) < $deadline) {
            $servingTheGroup($consumer);
        }
    }

    private static function pollingTheConsumer(KafkaConsumer $consumer): void
    {
        $consumer->consume(self::SERVING_THE_REVOKE_POLL_IN_MILLISECONDS);
    }

    private function consumerKey(string $endpointId, string $channelName, string $groupMember): string
    {
        return $endpointId . "\0" . $channelName . "\0" . $groupMember;
    }

    private function setRebalanceCallback(\RdKafka\Conf $conf, string $consumerKey): void
    {
        $isCooperative = str_contains($conf->dump()['partition.assignment.strategy'] ?? '', 'cooperative');
        if ($isCooperative && ! method_exists(KafkaConsumer::class, 'incrementalAssign')) {
            return;
        }
        $kafkaAdmin = WeakReference::create($this);
        $conf->setRebalanceCb(
            static function (KafkaConsumer $consumer, int $error, ?array $partitions = null) use ($kafkaAdmin, $consumerKey, $isCooperative): void {
                $partitions ??= [];
                $kafkaAdmin->get()?->forgetTheEndOfRebalancedPartitions(consumerKey: $consumerKey, consumer: $consumer, partitions: $partitions);
                if ($error === RD_KAFKA_RESP_ERR__ASSIGN_PARTITIONS) {
                    if ($isCooperative) {
                        assert(method_exists($consumer, 'incrementalAssign'));
                        $consumer->incrementalAssign($partitions);

                        return;
                    }
                    $consumer->assign($partitions);

                    return;
                }

                $kafkaAdmin->get()?->commitHandledMessagesOfRevokedPartitions(consumerKey: $consumerKey, consumer: $consumer, partitions: $partitions);
                if ($error === RD_KAFKA_RESP_ERR__REVOKE_PARTITIONS && $isCooperative) {
                    assert(method_exists($consumer, 'incrementalUnassign'));
                    $consumer->incrementalUnassign($partitions);

                    return;
                }
                $consumer->assign(null);
            }
        );
    }

    private function setOffsetCommitCallback(\RdKafka\Conf $conf, string $consumerKey): void
    {
        $kafkaAdmin = WeakReference::create($this);
        $conf->setOffsetCommitCb(
            static function (KafkaConsumer $consumer, int $error, array $partitions) use ($kafkaAdmin, $consumerKey): void {
                $kafkaAdmin->get()?->recordCommitResult(consumerKey: $consumerKey, consumer: $consumer, error: $error, partitions: $partitions);
            }
        );
    }

    /**
     * @param TopicPartition[] $partitions
     */
    private function recordCommitResult(string $consumerKey, KafkaConsumer $consumer, int $error, array $partitions): void
    {
        $batchCommitCoordinator = $this->batchCommitCoordinators[$consumerKey] ?? null;
        if ($batchCommitCoordinator === null || $batchCommitCoordinator->consumer !== $consumer) {
            return;
        }

        $batchCommitCoordinator->recordAnswerOfTheBroker(error: $error, partitions: $partitions);
    }

    /**
     * @param TopicPartition[] $partitions
     */
    private function forgetTheEndOfRebalancedPartitions(string $consumerKey, KafkaConsumer $consumer, array $partitions): void
    {
        $partitionsReadToTheEnd = $this->partitionsReadToTheEnd[$consumerKey] ?? null;
        if ($partitionsReadToTheEnd === null || $partitionsReadToTheEnd->consumer !== $consumer) {
            return;
        }

        $partitionsReadToTheEnd->forget($partitions);
    }

    /**
     * @param TopicPartition[] $partitions
     */
    private function commitHandledMessagesOfRevokedPartitions(string $consumerKey, KafkaConsumer $consumer, array $partitions): void
    {
        $batchCommitCoordinator = $this->batchCommitCoordinators[$consumerKey] ?? null;
        if ($batchCommitCoordinator === null || $batchCommitCoordinator->consumer !== $consumer) {
            return;
        }

        $batchCommitCoordinator->commitRevokedPartitions($partitions);
    }

    public function getProducer(string $referenceName): Producer
    {
        if (! array_key_exists($referenceName, $this->initializedProducers)) {
            $configuration = $this->getConfigurationForPublisher($referenceName);
            $conf = $configuration->getAsKafkaConfig();
            $conf->set('metadata.broker.list', implode(',', $this->kafkaBrokerConfigurations[$configuration->brokerConfigurationReference]->bootstrapServers));
            $this->setLoggerCallbacks($conf, $referenceName);
            $deliveryTracker = $this->getDeliveryTracker($referenceName);
            $conf->setDrMsgCb(
                static function ($producer, $kafkaMessage) use ($deliveryTracker): void {
                    $deliveryTracker->recordDeliveryReport($kafkaMessage);
                }
            );
            $producer = new Producer($conf);
            $producer->addBrokers(implode(',', $this->kafkaBrokerConfigurations[$configuration->brokerConfigurationReference]->bootstrapServers));

            $this->initializedProducers[$referenceName] = $producer;
        }

        return $this->initializedProducers[$referenceName];
    }

    public function getDeliveryTracker(string $referenceName): KafkaDeliveryTracker
    {
        return $this->deliveryTrackers[$referenceName] ??= new KafkaDeliveryTracker();
    }

    public function getTopicNameForProducer(string $referenceName): string
    {
        return $this->getMappedTopicNames($this->getConfigurationForPublisher($referenceName)->defaultTopicName);
    }

    public function getTopicForProducer(string $referenceName): ProducerTopic
    {
        $producer = $this->getProducer($referenceName);
        $topicName = $this->getTopicNameForProducer($referenceName);
        $publisherConfiguration = $this->getConfigurationForPublisher($referenceName);
        $topicConfiguration = $this->getConfigurationForTopic($topicName);
        $topicConfiguration->set('message.timeout.ms', (string) $publisherConfiguration->getMessageTimeout());
        $topicConfiguration->set('request.timeout.ms', (string) $publisherConfiguration->getRequestTimeout());

        return $producer->newTopic($topicName, $topicConfiguration);
    }

    /**
     * @param string[] $topics
     * @return string[]
     */
    private function resolveExpressions(array $topics): array
    {
        $resolved = [];
        foreach ($topics as $topic) {
            if (str_contains($topic, '(')) {
                $result = $this->expressionEvaluationService->evaluateWithContext($topic, []);
                $resolved = array_merge($resolved, is_array($result) ? $result : [$result]);
            } else {
                $resolved[] = $topic;
            }
        }

        return $resolved;
    }

    private function getMappedTopicNames(string|array $topicName): string|array
    {
        if (is_array($topicName)) {
            return array_map(
                fn (string $topicName) => $this->getMappedTopicNames($topicName),
                $topicName
            );
        }

        return $this->topicReferenceMapping[$topicName] ?? $topicName;
    }

    private function setLoggerCallbacks(\RdKafka\Conf $conf, string $endpointId): void
    {
        $loggingGateway = $this->loggingGateway;
        $conf->setLogCb(
            static function ($producerOrConsumer, int $level, string $facility, string $message) use ($loggingGateway, $endpointId): void {
                $loggingGateway->info("Kafka log in {$endpointId}: {$message}");
            }
        );
        $conf->setErrorCb(
            static function ($producerOrConsumer, int $err, string $reason) use ($loggingGateway, $endpointId): void {
                $loggingGateway->error("Kafka error in {$endpointId}: {$reason}", ['error' => $err]);
            }
        );
    }

    public function getConsumerConfiguration(string $endpointId, string $channelName): KafkaConsumerAttribute
    {
        if (array_key_exists($channelName, $this->consumerConfigurations)) {
            $defaultChannelConfig = $this->consumerConfigurations[$channelName];

            if ($this->isUsedAsInputChannelForDifferentEndpoint($defaultChannelConfig, $endpointId)) {
                return $defaultChannelConfig->changeGroupId($defaultChannelConfig->groupId . '_' . $endpointId);
            }

            return $defaultChannelConfig;
        }

        throw ConfigurationException::create("Consumer configuration for {$channelName} not found", KafkaErrorCode::ConsumerConfigurationNotFound);
    }

    public function isUsedAsInputChannelForDifferentEndpoint(KafkaConsumerAttribute $defaultChannelConfig, string $endpointId): bool
    {
        return $defaultChannelConfig->getEndpointId() !== $endpointId;
    }
}
