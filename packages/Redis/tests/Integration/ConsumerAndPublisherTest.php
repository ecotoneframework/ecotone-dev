<?php

declare(strict_types=1);

namespace Test\Ecotone\Redis\Integration;

use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\PollingMetadata;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Redis\RedisConnectionFactory;
use Ecotone\Api\Redis\RedisMessagePublisherConfiguration;
use Ecotone\Messaging\Attribute\MessageConsumer;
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
        $ecotoneLite = EcotoneLite::bootstrapFlowTesting(
            [$consumer::class],
            [
                $consumer::class => $consumer,
                RedisConnectionFactory::class => $this->getConnectionFactory(),
            ],
            extensionObjects: [
                RedisMessageConsumerConfiguration::create('consumer', $queueName),
                RedisMessagePublisherConfiguration::create(queueName: $queueName),
            ],
            enabledModules: [ModulePackageList::REDIS_PACKAGE],
        );

        $payloads = array_map(static fn (int $number): string => "message-{$number}", range(1, 10));
        foreach ($payloads as $payload) {
            $ecotoneLite->getMessagePublisher()->send($payload);
        }

        $ecotoneLite->run('consumer', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 10, executionTimeLimitInMilliseconds: 5000));

        $this->assertEquals($payloads, $ecotoneLite->sendQueryWithRouting('consumer.payloads'));
    }

    public function test_message_consumer_keeps_polling_at_the_fixed_rate_expression_set_for_it(): void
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
        $ecotoneLite = EcotoneLite::bootstrapFlowTesting(
            [$consumer::class],
            [
                $consumer::class => $consumer,
                RedisConnectionFactory::class => $this->getConnectionFactory(),
            ],
            extensionObjects: [
                RedisMessageConsumerConfiguration::create('consumer', $queueName),
                RedisMessagePublisherConfiguration::create(queueName: $queueName),
                PollingMetadata::create('consumer')->withFixedRateExpression('2000'),
            ],
            enabledModules: [ModulePackageList::REDIS_PACKAGE],
        );

        $payloads = array_map(static fn (int $number): string => "message-{$number}", range(1, 3));
        foreach ($payloads as $payload) {
            $ecotoneLite->getMessagePublisher()->send($payload);
        }

        $ecotoneLite->run('consumer', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 3, executionTimeLimitInMilliseconds: 1000));

        $this->assertEquals(['message-1'], $ecotoneLite->sendQueryWithRouting('consumer.payloads'));
    }
}
