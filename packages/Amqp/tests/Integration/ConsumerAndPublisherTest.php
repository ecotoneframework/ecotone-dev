<?php

declare(strict_types=1);

namespace Test\Ecotone\Amqp\Integration;

use Ecotone\Amqp\Configuration\AmqpMessageConsumerConfiguration;
use Ecotone\Api\Amqp\AmqpMessagePublisherConfiguration;
use Ecotone\Api\Amqp\AmqpQueue;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Messaging\Attribute\MessageConsumer;
use Symfony\Component\Uid\Uuid;
use Test\Ecotone\Amqp\AmqpMessagingTestCase;
use Test\Ecotone\Amqp\Fixture\AmqpConsumer\AmqpConsumerExample;

/**
 * @internal
 */
/**
 * licence Apache-2.0
 * @internal
 */
final class ConsumerAndPublisherTest extends AmqpMessagingTestCase
{
    public function testing_sending_message_using_publisher_and_receiving_using_consumer()
    {
        $endpointId = 'asynchronous_endpoint';
        $queueName = Uuid::v7()->toRfc4122();
        $ecotoneLite = $this->bootstrapFlowTesting(
            [AmqpConsumerExample::class],
            [
                new AmqpConsumerExample(),
                ...$this->getConnectionFactoryReferences(),
            ],
            extensionObjects: [
                AmqpMessageConsumerConfiguration::create($endpointId, $queueName),
                AmqpQueue::createWith($queueName),
                AmqpMessagePublisherConfiguration::create()->withDefaultRoutingKey($queueName),
            ],
            enabledModules: [ModulePackageList::AMQP_PACKAGE, ],
        );

        $payload = 'random_payload';
        $messagePublisher = $ecotoneLite->getMessagePublisher();
        $messagePublisher->send($payload);

        $ecotoneLite->run($endpointId, ExecutionPollingMetadata::createWithDefaults()->withTestingSetup());
        $this->assertEquals([$payload], $ecotoneLite->getQueryBus()->sendWithRouting('consumer.getMessagePayloads'));

        $ecotoneLite->run($endpointId, ExecutionPollingMetadata::createWithDefaults()->withTestingSetup());
        $this->assertEquals([$payload], $ecotoneLite->getQueryBus()->sendWithRouting('consumer.getMessagePayloads'));
    }

    public function test_message_consumer_handles_the_messages_waiting_in_its_queue_one_after_another_without_pausing_between_them(): void
    {
        $consumer = new class () {
            /** @var string[] */
            private array $payloads = [];

            #[MessageConsumer('consumer')]
            public function collect(string $payload): void
            {
                $this->payloads[] = $payload;
            }

            /**
             * @return string[]
             */
            #[QueryHandler('consumer.payloads')]
            public function payloads(): array
            {
                return $this->payloads;
            }
        };
        $queueName = Uuid::v7()->toRfc4122();
        $ecotoneLite = $this->bootstrapFlowTesting(
            [$consumer::class],
            [
                $consumer::class => $consumer,
                ...$this->getConnectionFactoryReferences(),
            ],
            extensionObjects: [
                AmqpMessageConsumerConfiguration::create('consumer', $queueName),
                AmqpQueue::createWith($queueName),
                AmqpMessagePublisherConfiguration::create()->withDefaultRoutingKey($queueName),
            ],
            enabledModules: [ModulePackageList::AMQP_PACKAGE],
        );

        $payloads = array_map(static fn (int $number): string => "message-{$number}", range(1, 10));
        foreach ($payloads as $payload) {
            $ecotoneLite->getMessagePublisher()->send($payload);
        }

        $ecotoneLite->run('consumer', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 10, executionTimeLimitInMilliseconds: 5000));

        $this->assertEquals($payloads, $ecotoneLite->sendQueryWithRouting('consumer.payloads'));
    }
}
