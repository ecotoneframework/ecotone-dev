<?php

declare(strict_types=1);

namespace Monorepo\CrossModuleTests\Tests;

use DateTimeImmutable;
use Ecotone\Api\Amqp\AmqpConnectionFactory;
use Ecotone\Api\Amqp\AmqpMessagePublisherConfiguration;
use Ecotone\Api\Amqp\AmqpQueue;
use Ecotone\Api\Amqp\RabbitConsumer;
use Ecotone\Api\Attribute\OnConsumerStop;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\Attribute\Reference;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\PollingMetadata;
use Ecotone\Api\Gateway\EcotoneClockInterface;
use Ecotone\Api\Kafka\KafkaBrokerConfiguration;
use Ecotone\Api\Kafka\KafkaConsumer;
use Ecotone\Api\Kafka\KafkaPublisherConfiguration;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Kafka\Configuration\TopicConfiguration;
use Ecotone\Test\LicenceTesting;
use Interop\Amqp\AmqpContext;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;
use Test\Ecotone\Amqp\AmqpMessagingTestCase;
use Test\Ecotone\Kafka\ConnectionTestCase;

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
 *
 * @internal
 */
#[RunTestsInSeparateProcesses]
final class FinishWhenNoMessagesOnInboundAdapterWithCronTest extends TestCase
{
    protected function setUp(): void
    {
        $this->deleteQueueLeftByAnotherRun(AmqpMessagingTestCase::getRabbitConnectionFactory()->createContext());
    }

    public static function inboundAdapters(): iterable
    {
        yield 'KafkaConsumer' => ['kafka_prices'];
        yield 'RabbitConsumer' => ['rabbit_prices'];
    }

    #[DataProvider('inboundAdapters')]
    public function test_every_waiting_message_is_handled_at_the_first_time_of_the_cron(string $endpointId): void
    {
        $prices = new class () {
            private array $log = [];

            #[KafkaConsumer('kafka_prices', topics: ['prices_topic'])]
            public function fromKafka(string $price): void
            {
                $this->log[] = $price;
            }

            #[RabbitConsumer('rabbit_prices', 'scheduled_prices')]
            public function fromRabbit(string $price): void
            {
                $this->log[] = $price;
            }

            #[OnConsumerStop]
            public function stopped(string $endpointId, #[Reference] EcotoneClockInterface $clock): void
            {
                $this->log[] = 'stopped at ' . $clock->now()->format('H:i:s.v');
            }

            #[QueryHandler('price.log')]
            public function log(): array
            {
                return $this->log;
            }
        };
        $topic = 'prices_' . Uuid::v7()->toRfc4122();
        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$prices::class],
            containerOrAvailableServices: [
                $prices,
                KafkaBrokerConfiguration::class => ConnectionTestCase::getConnection(),
                AmqpConnectionFactory::class => AmqpMessagingTestCase::getRabbitConnectionFactory(),
            ],
            extensionObjects: [
                TopicConfiguration::createWithReferenceName('prices_topic', $topic),
                KafkaPublisherConfiguration::createWithDefaults($topic, 'publisher_of_kafka_prices'),
                AmqpQueue::createWith('scheduled_prices'),
                AmqpMessagePublisherConfiguration::create('publisher_of_rabbit_prices')->withDefaultRoutingKey('scheduled_prices')->withAutoDeclareQueueOnSend(true),
                PollingMetadata::create($endpointId)->withCron('5 * * * *'),
            ],
            enabledModules: [ModulePackageList::KAFKA_PACKAGE, ModulePackageList::AMQP_PACKAGE],
            initialTime: new DateTimeImmutable('2026-01-01 00:00:00'),
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
        $publisher = $ecotone->getGateway('publisher_of_' . $endpointId);
        $publisher->send('milk');
        $publisher->send('bread');

        $ecotone->run($endpointId, ExecutionPollingMetadata::createWithFinishWhenNoMessages()->withExecutionAmountLimit(10));

        $this->assertSame(['milk', 'bread', 'stopped at 00:05:00.000'], $ecotone->sendQueryWithRouting('price.log'));
    }

    private function deleteQueueLeftByAnotherRun(AmqpContext $context): void
    {
        $context->deleteQueue($context->createQueue('scheduled_prices'));
        $context->close();
    }
}
