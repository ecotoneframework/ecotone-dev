<?php

declare(strict_types=1);

namespace Test\Ecotone\Sqs\Integration;

use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Sqs\SqsConnectionFactory;
use Ecotone\Api\Sqs\SqsMessagePublisherConfiguration;
use Ecotone\Messaging\Attribute\MessageConsumer;
use Ecotone\Sqs\Configuration\SqsMessageConsumerConfiguration;
use Symfony\Component\Uid\Uuid;
use Test\Ecotone\Sqs\ConnectionTestCase;
use Test\Ecotone\Sqs\Fixture\SqsConsumer\SqsConsumerExample;

/**
 * @internal
 */
/**
 * licence Apache-2.0
 * @internal
 */
final class ConsumerAndPublisherTest extends ConnectionTestCase
{
    public function testing_sending_message_using_publisher_and_receiving_using_consumer()
    {
        $endpointId = 'sqs_consumer';
        $queueName = Uuid::v7()->toRfc4122();
        $ecotoneLite = EcotoneLite::bootstrapFlowTesting(
            [],
            [
                new SqsConsumerExample(),
                SqsConnectionFactory::class => $this->getConnectionFactory(),
            ],
            extensionObjects: [
                SqsMessageConsumerConfiguration::create($endpointId, $queueName),
                SqsMessagePublisherConfiguration::create(queueName:$queueName),
            ],
            enabledModules: [ModulePackageList::SQS_PACKAGE],
        );

        $payload = 'random_payload';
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
                SqsConnectionFactory::class => $this->getConnectionFactory(),
            ],
            extensionObjects: [
                SqsMessageConsumerConfiguration::create('consumer', $queueName),
                SqsMessagePublisherConfiguration::create(queueName: $queueName),
            ],
            enabledModules: [ModulePackageList::SQS_PACKAGE],
        );

        $payloads = array_map(static fn (int $number): string => "message-{$number}", range(1, 10));
        foreach ($payloads as $payload) {
            $ecotoneLite->getMessagePublisher()->send($payload);
        }

        $ecotoneLite->run('consumer', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 10, executionTimeLimitInMilliseconds: 5000));

        $this->assertEqualsCanonicalizing($payloads, $ecotoneLite->sendQueryWithRouting('consumer.payloads'));
    }
}
