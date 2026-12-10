<?php

declare(strict_types=1);

namespace Test\Ecotone\Amqp\Integration;

use Ecotone\Api\Amqp\AmqpMessagePublisherConfiguration;
use Ecotone\Api\Amqp\AmqpQueue;
use Ecotone\Api\Amqp\RabbitConsumer;
use Ecotone\Api\Attribute\Payload;
use Ecotone\Api\Attribute\WithoutDeduplication;
use Ecotone\Api\Dbal\ExtensionObject\DbalConfiguration;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Test\LicenceTesting;
use Test\Ecotone\Amqp\AmqpMessagingTestCase;

/**
 * licence Apache-2.0
 * @internal
 */
final class WithoutDeduplicationOnRabbitConsumerTest extends AmqpMessagingTestCase
{
    public const QUEUE = 'without_deduplication_orders';

    public function test_a_rabbit_consumer_handles_a_message_arriving_twice_only_once(): void
    {
        $consumer = new class () {
            /** @var string[] */
            public array $received = [];

            #[RabbitConsumer('orders_consumer', WithoutDeduplicationOnRabbitConsumerTest::QUEUE)]
            public function handle(#[Payload] string $payload): void
            {
                $this->received[] = $payload;
            }
        };
        $ecotone = $this->bootstrapWith($consumer);

        $this->publishTheSameMessageTwice($ecotone);
        $ecotone->run('orders_consumer', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 2, executionTimeLimitInMilliseconds: 3000));

        self::assertSame(['order-1'], $consumer->received);
    }

    public function test_a_rabbit_consumer_without_deduplication_handles_a_message_arriving_twice_both_times(): void
    {
        $consumer = new class () {
            /** @var string[] */
            public array $received = [];

            #[WithoutDeduplication]
            #[RabbitConsumer('orders_consumer', WithoutDeduplicationOnRabbitConsumerTest::QUEUE)]
            public function handle(#[Payload] string $payload): void
            {
                $this->received[] = $payload;
            }
        };
        $ecotone = $this->bootstrapWith($consumer);

        $this->publishTheSameMessageTwice($ecotone);
        $ecotone->run('orders_consumer', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 2, executionTimeLimitInMilliseconds: 3000));

        self::assertSame(['order-1', 'order-1'], $consumer->received);
    }

    private function publishTheSameMessageTwice(FlowTestSupport $ecotone): void
    {
        $ecotone->getMessagePublisher()->sendWithMetadata(data: 'order-1', metadata: [MessageHeaders::MESSAGE_ID => 'e0f3c1b6-5c0b-4a53-9f0e-6f0f9a3f0a11']);
        $ecotone->getMessagePublisher()->sendWithMetadata(data: 'order-1', metadata: [MessageHeaders::MESSAGE_ID => 'e0f3c1b6-5c0b-4a53-9f0e-6f0f9a3f0a11']);
    }

    private function bootstrapWith(object $consumer): FlowTestSupport
    {
        return $this->bootstrapFlowTesting(
            classesToResolve: [$consumer::class],
            containerOrAvailableServices: [$consumer, ...$this->getConnectionFactoryReferences()],
            extensionObjects: [
                AmqpQueue::createWith(self::QUEUE),
                AmqpMessagePublisherConfiguration::create()->withDefaultRoutingKey(self::QUEUE),
                DbalConfiguration::createWithDefaults()
                    ->withTransactionOnAsynchronousEndpoints(false)
                    ->withTransactionOnCommandBus(false)
                    ->withDeduplication(inMemory: true),
            ],
            enabledModules: [ModulePackageList::AMQP_PACKAGE, ModulePackageList::DBAL_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }
}
