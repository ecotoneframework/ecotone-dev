<?php

declare(strict_types=1);

namespace Monorepo\CrossModuleTests\Tests;

use Ecotone\Api\Amqp\AmqpBackedMessageChannelBuilder;
use Ecotone\Api\Amqp\AmqpConnectionFactory;
use Ecotone\Api\Amqp\RabbitConsumer;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Distributed;
use Ecotone\Api\Attribute\Headers;
use Ecotone\Api\Attribute\InternalHandler;
use Ecotone\Api\Dbal\Attribute\WithTenantResolver;
use Ecotone\Api\Dbal\ExtensionObject\MultiTenantConfiguration;
use Ecotone\Api\Dbal\MultiTenantConnectionFactory;
use Ecotone\Api\ExtensionObject\DistributedServiceMap;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\MessageChannelBuilder;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\PollableChannelConfiguration;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Api\Gateway\DistributedBus;
use Ecotone\Api\Gateway\DistributedBusHeader;
use Ecotone\Api\Kafka\KafkaBrokerConfiguration;
use Ecotone\Api\Kafka\KafkaConsumer;
use Ecotone\Api\Kafka\KafkaMessageChannelBuilder;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Messaging\BatchMessage;
use Ecotone\Api\Sqs\SqsBackedMessageChannelBuilder;
use Ecotone\Api\Sqs\SqsConnectionFactory;
use Ecotone\Kafka\Configuration\TopicConfiguration;
use Ecotone\Test\LicenceTesting;
use Interop\Amqp\AmqpContext;
use Interop\Amqp\AmqpQueue;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;
use Test\Ecotone\Amqp\AmqpMessagingTestCase;
use Test\Ecotone\Dbal\DbalMessagingTestCase;
use Test\Ecotone\Kafka\ConnectionTestCase as KafkaConnectionTestCase;
use Test\Ecotone\Sqs\ConnectionTestCase as SqsConnectionTestCase;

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
final class TargetTenantOverBrokersTest extends TestCase
{
    public const QUEUE_OF_RABBIT_CONSUMER = 'target_tenant_of_rabbit_consumer';

    protected function setUp(): void
    {
        DbalMessagingTestCase::cleanUpDbalTables(DbalMessagingTestCase::prepareConnection()->createContext()->getDbalConnection());
        $this->deleteQueueLeftByAnotherRun(AmqpMessagingTestCase::getRabbitConnectionFactory()->createContext());
    }

    public static function brokers(): iterable
    {
        yield 'RabbitMQ' => ['rabbit'];
        yield 'Kafka' => ['kafka'];
        yield 'SQS' => ['sqs'];
    }

    #[DataProvider('brokers')]
    public function test_message_from_a_broker_is_handled_for_its_target_tenant(string $broker): void
    {
        $channel = $this->channel($broker);

        $this->sender($channel)->getDistributedBus()->sendCommand(targetServiceName: 'ticket_service', routingKey: 'ticket.register', command: 'printer', metadata: ['tenant' => 'tenant_a'], targetTenant: 'south');

        $this->assertSame([['printer', 'south', 'south', null]], $this->handledBy($channel, expected: 1));
    }

    #[DataProvider('brokers')]
    public function test_target_tenant_passes_a_header_mapping_that_names_it(string $broker): void
    {
        $channel = $this->channel($broker)->withHeaderMapping('routingSlip,contentType,__TypeId__,ecotone_retry_number,ecotone.distributed.*');

        $this->sender($channel)->getDistributedBus()->sendCommand(targetServiceName: 'ticket_service', routingKey: 'ticket.register', command: 'printer', targetTenant: 'south');

        $this->assertSame([['printer', 'south', 'south', null]], $this->handledBy($channel, expected: 1));
    }

    #[DataProvider('brokers')]
    public function test_entries_of_a_batch_are_handled_for_the_target_tenant_of_the_batch_or_their_own(string $broker): void
    {
        $channel = $this->channel($broker)->withHighThroughputPublishing();

        $this->sender($channel)->getDistributedBus()->convertAndSendCommand(
            targetServiceName: 'ticket_service',
            routingKey: 'ticket.register',
            command: BatchMessage::constructEmpty()
                ->append('printer', ['tenant' => 'tenant_a'])
                ->append('scanner', [DistributedBusHeader::DISTRIBUTED_TARGET_TENANT => 'north']),
            metadata: ['tenant' => 'tenant_a'],
            targetTenant: 'south',
        );

        $this->assertEqualsCanonicalizing([['printer', 'south', 'south', null], ['scanner', 'north', 'north', null]], $this->handledBy($channel, expected: 2));
    }

    public static function brokersRefusingAfterTheSend(): iterable
    {
        foreach (['outside a handler' => false, 'inside a handler' => true] as $place => $insideHandler) {
            yield "RabbitMQ, {$place}" => ['rabbit', $insideHandler];
            yield "Kafka, {$place}" => ['kafka', $insideHandler];
        }
    }

    #[DataProvider('brokersRefusingAfterTheSend')]
    public function test_message_a_broker_refuses_after_the_send_has_the_tenant_of_the_sender_again(string $broker, bool $insideHandler): void
    {
        $tickets = new class () {
            public array $refused = [];

            #[CommandHandler('relay')]
            public function relay(string $ticket, DistributedBus $bus): void
            {
                $bus->sendCommand(targetServiceName: 'ticket_service', routingKey: 'ticket.register', command: $ticket, targetTenant: 'south');
            }

            #[InternalHandler('refused')]
            public function refused(string $ticket, #[Headers] array $headers): void
            {
                $this->refused[$ticket] = [$headers['tenant'] ?? null, $headers[DistributedBusHeader::DISTRIBUTED_TARGET_TENANT] ?? null];
            }
        };
        $sender = $this->sender(
            channel: $broker === 'rabbit' ? $this->rabbitQueueKeepingOneMessage() : $this->channel($broker)->withHighThroughputPublishing(confirmationTimeoutInMilliseconds: 1500),
            handlers: [$tickets],
            extensionObjects: [PollableChannelConfiguration::neverRetry('tickets')->withErrorChannel('refused')],
            kafka: KafkaBrokerConfiguration::createWithDefaults(['localhost:1']),
        );

        foreach (['scanner', 'printer'] as $ticket) {
            if ($insideHandler) {
                $sender->sendCommandWithRouting(routingKey: 'relay', command: $ticket, metadata: ['tenant' => 'tenant_a']);
            } else {
                $sender->getDistributedBus()->sendCommand(targetServiceName: 'ticket_service', routingKey: 'ticket.register', command: $ticket, metadata: ['tenant' => 'tenant_a'], targetTenant: 'south');
            }
        }

        $this->assertSame(['tenant_a', 'south'], $tickets->refused['printer'] ?? null);
    }

    public function test_target_tenant_wins_over_the_tenant_resolver_of_a_rabbit_consumer(): void
    {
        $tickets = new class () {
            public array $handled = [];

            #[RabbitConsumer('tickets_consumer', TargetTenantOverBrokersTest::QUEUE_OF_RABBIT_CONSUMER)]
            #[WithTenantResolver(expression: "'north'")]
            public function handle(string $ticket, #[Headers] array $headers, MultiTenantConnectionFactory $tenants): void
            {
                $this->handled[] = [$ticket, $headers['customer'] ?? null, $tenants->currentActiveTenant()];
            }
        };

        $this->sender(AmqpBackedMessageChannelBuilder::create(channelName: 'tickets', queueName: self::QUEUE_OF_RABBIT_CONSUMER))
            ->getDistributedBus()->sendCommand(targetServiceName: 'ticket_service', routingKey: 'ticket.register', command: 'printer', targetTenant: 'south');
        $this->receiver(handler: $tickets, extensionObjects: [])->run('tickets_consumer', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1, executionTimeLimitInMilliseconds: 10000));

        $this->assertSame([['printer', 'south', 'south']], $tickets->handled);
    }

    public function test_target_tenant_wins_over_the_tenant_resolver_of_a_kafka_consumer(): void
    {
        $topicName = 'target_tenant_' . Uuid::v7()->toRfc4122();
        $tickets = new class () {
            public array $handled = [];

            #[KafkaConsumer('tickets_consumer', 'tickets_topic')]
            #[WithTenantResolver(expression: "'north'")]
            public function handle(string $ticket, #[Headers] array $headers, MultiTenantConnectionFactory $tenants): void
            {
                $this->handled[] = [$ticket, $headers['customer'] ?? null, $tenants->currentActiveTenant()];
            }
        };

        $this->sender(KafkaMessageChannelBuilder::create('tickets', topicName: $topicName, messageGroupId: $topicName))
            ->getDistributedBus()->sendCommand(targetServiceName: 'ticket_service', routingKey: 'ticket.register', command: 'printer', targetTenant: 'south');
        $this->receiver(handler: $tickets, extensionObjects: [TopicConfiguration::createWithReferenceName('tickets_topic', $topicName)])
            ->run('tickets_consumer', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1, executionTimeLimitInMilliseconds: 30000));

        $this->assertSame([['printer', 'south', 'south']], $tickets->handled);
    }

    private function deleteQueueLeftByAnotherRun(AmqpContext $context): void
    {
        $context->deleteQueue($context->createQueue(self::QUEUE_OF_RABBIT_CONSUMER));
        $context->close();
    }

    private function channel(string $broker): AmqpBackedMessageChannelBuilder|KafkaMessageChannelBuilder|SqsBackedMessageChannelBuilder
    {
        $name = 'target_tenant_' . Uuid::v7()->toBase58();

        return match ($broker) {
            'rabbit' => AmqpBackedMessageChannelBuilder::create(channelName: 'tickets', queueName: $name),
            'kafka' => KafkaMessageChannelBuilder::create(channelName: 'tickets', topicName: $name, messageGroupId: $name),
            'sqs' => SqsBackedMessageChannelBuilder::create($name),
        };
    }

    private function handledBy(MessageChannelBuilder $channel, int $expected): array
    {
        $tickets = new class () {
            public array $handled = [];

            #[Distributed]
            #[CommandHandler('ticket.register')]
            public function register(string $ticket, #[Headers] array $headers, MultiTenantConnectionFactory $tenants): void
            {
                $this->handled[] = [$ticket, $headers['customer'] ?? null, $tenants->currentActiveTenant(), $headers['tenant'] ?? null];
            }
        };
        $this->receiver(handler: $tickets, extensionObjects: [$channel])->run($channel->getMessageChannelName(), ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: $expected, executionTimeLimitInMilliseconds: 30000));

        return $tickets->handled;
    }

    private function rabbitQueueKeepingOneMessage(): AmqpBackedMessageChannelBuilder
    {
        $context = AmqpMessagingTestCase::getRabbitConnectionFactory()->createContext();
        assert($context instanceof AmqpContext);
        $queue = $context->createQueue('target_tenant_' . Uuid::v7()->toBase58());
        $queue->addFlag(AmqpQueue::FLAG_DURABLE);
        $queue->setArguments(['x-max-length' => 1, 'x-overflow' => 'reject-publish']);
        $context->declareQueue($queue);

        return AmqpBackedMessageChannelBuilder::create(channelName: 'tickets', queueName: $queue->getQueueName())->withRequiredExistingDestination()->withHighThroughputPublishing();
    }

    private function sender(MessageChannelBuilder $channel, array $handlers = [], array $extensionObjects = [], ?KafkaBrokerConfiguration $kafka = null): FlowTestSupport
    {
        return $this->service(serviceName: 'billing', handlers: $handlers, extensionObjects: [
            $channel,
            ...$extensionObjects,
            DistributedServiceMap::initialize()->withCommandMapping(targetServiceName: 'ticket_service', channelName: $channel->getMessageChannelName()),
            MultiTenantConfiguration::create(tenantHeaderName: 'tenant', tenantToConnectionMapping: ['tenant_a' => 'connection']),
        ], kafka: $kafka);
    }

    private function receiver(object $handler, array $extensionObjects): FlowTestSupport
    {
        return $this->service(serviceName: 'ticket_service', handlers: [$handler], extensionObjects: [
            ...$extensionObjects,
            MultiTenantConfiguration::create(tenantHeaderName: 'customer', tenantToConnectionMapping: ['north' => 'connection', 'south' => 'connection']),
        ]);
    }

    private function service(string $serviceName, array $handlers, array $extensionObjects, ?KafkaBrokerConfiguration $kafka = null): FlowTestSupport
    {
        $service = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: array_map(static fn (object $handler): string => $handler::class, $handlers),
            containerOrAvailableServices: [
                ...$handlers,
                AmqpConnectionFactory::class => AmqpMessagingTestCase::getRabbitConnectionFactory(),
                KafkaBrokerConfiguration::class => $kafka ?? KafkaConnectionTestCase::getConnection(),
                SqsConnectionFactory::class => SqsConnectionTestCase::getConnection(),
                'connection' => DbalMessagingTestCase::prepareConnection(),
            ],
            extensionObjects: [...$extensionObjects, ServiceConfiguration::createWithDefaults()->withServiceName($serviceName)],
            enabledModules: [ModulePackageList::DBAL_PACKAGE, ModulePackageList::AMQP_PACKAGE, ModulePackageList::KAFKA_PACKAGE, ModulePackageList::SQS_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
        $service->runConsoleCommand('ecotone:migration:database:setup', ['initialize' => true]);

        return $service;
    }
}
