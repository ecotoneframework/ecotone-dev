<?php

declare(strict_types=1);

namespace Test\Ecotone\Redis\Integration;

use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Redis\RedisConnectionFactory;
use Ecotone\Api\Redis\RedisMessagePublisherConfiguration;
use Ecotone\Redis\Configuration\RedisMessageConsumerConfiguration;
use Symfony\Component\Uid\Uuid;
use Test\Ecotone\Redis\ConnectionTestCase;
use Test\Ecotone\Redis\Fixture\RedisConsumer\RedisConsumerExample;

/**
 * @internal
 */
/**
 * licence Apache-2.0
 * @internal
 */
final class ConsumerAndPublisherTest extends ConnectionTestCase
{
    public function testing_sending_message_using_publisher_and_receiving_using_consumer(): void
    {
        $endpointId = 'redis_consumer';
        $queueName = Uuid::v7()->toRfc4122();
        $ecotoneLite = EcotoneLite::bootstrapFlowTesting(
            [],
            [
                new RedisConsumerExample(),
                RedisConnectionFactory::class => $this->getConnectionFactory(),
            ],
            extensionObjects: [
                RedisMessageConsumerConfiguration::create($endpointId, $queueName),
                RedisMessagePublisherConfiguration::create(queueName:$queueName),
            ],
            enabledModules: [ModulePackageList::REDIS_PACKAGE],
        );

        $payload = Uuid::v7()->toRfc4122();
        $messagePublisher = $ecotoneLite->getMessagePublisher();
        $messagePublisher->send($payload);

        $ecotoneLite->run($endpointId, ExecutionPollingMetadata::createWithDefaults()->withHandledMessageLimit(1)->withExecutionTimeLimitInMilliseconds(1));
        $this->assertEquals([$payload], $ecotoneLite->getQueryBus()->sendWithRouting('consumer.getMessagePayloads'));

        $ecotoneLite->run($endpointId, ExecutionPollingMetadata::createWithDefaults()->withHandledMessageLimit(1)->withExecutionTimeLimitInMilliseconds(1));
        $this->assertEquals([$payload], $ecotoneLite->getQueryBus()->sendWithRouting('consumer.getMessagePayloads'));
    }

    public function test_message_consumer_handles_the_messages_waiting_in_its_queue_one_after_another_without_pausing_between_them(): void
    {
        $endpointId = 'redis_consumer';
        $queueName = Uuid::v7()->toRfc4122();
        $ecotoneLite = EcotoneLite::bootstrapFlowTesting(
            [],
            [
                new RedisConsumerExample(),
                RedisConnectionFactory::class => $this->getConnectionFactory(),
            ],
            extensionObjects: [
                RedisMessageConsumerConfiguration::create($endpointId, $queueName),
                RedisMessagePublisherConfiguration::create(queueName:$queueName),
            ],
            enabledModules: [ModulePackageList::REDIS_PACKAGE],
        );

        $payloads = array_map(static fn (int $number): string => "message-{$number}", range(1, 10));
        foreach ($payloads as $payload) {
            $ecotoneLite->getMessagePublisher()->send($payload);
        }

        $ecotoneLite->run($endpointId, ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 10, executionTimeLimitInMilliseconds: 5000));

        $this->assertEquals($payloads, $ecotoneLite->getQueryBus()->sendWithRouting('consumer.getMessagePayloads'));
    }
}
