<?php

declare(strict_types=1);

namespace Test\Ecotone\Amqp\Integration;

use Ecotone\Api\Amqp\AmqpBackedMessageChannelBuilder;
use Ecotone\Api\Amqp\AmqpConfiguration;
use Ecotone\Api\Amqp\AmqpLibConnectionFactory;
use Ecotone\Api\Amqp\AmqpMessageConsumerConfiguration;
use Ecotone\Api\Amqp\AmqpMessagePublisherConfiguration;
use Ecotone\Api\Amqp\AmqpQueue;
use Ecotone\Api\Amqp\AmqpStreamChannelBuilder;
use Ecotone\Api\Amqp\AmqpTransaction;
use Ecotone\Api\Amqp\RabbitConsumer;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\MessageConsumer;
use Ecotone\Api\ExtensionObject\DynamicMessageChannelBuilder;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Messaging\Config\ConfigurationException;
use Ecotone\Test\LicenceTesting;
use PHPUnit\Framework\Attributes\DataProvider;
use Test\Ecotone\Amqp\AmqpMessagingTestCase;

/**
 * licence Apache-2.0
 * @internal
 */
final class UnregisteredAmqpConnectionTest extends AmqpMessagingTestCase
{
    private const DEFAULT_CONNECTION_IS_NOT_REGISTERED = "RabbitMQ connection 'Ecotone\\Api\\Amqp\\AmqpConnectionFactory' is not registered as a service. Register your AmqpExtConnectionFactory or AmqpLibConnectionFactory under that name. If the connection is registered under a name of your own, pass that name to every channel, publisher and consumer, and to AmqpConfiguration::createWithDefaults()->withDefaultConnectionReferenceNames().";

    public function setUp(): void
    {
    }

    #[DataProvider('usagesOfTheDefaultConnection')]
    public function test_application_is_refused_when_it_boots_without_the_default_connection_it_uses(object $handler, array $extensionObjects): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage(self::DEFAULT_CONNECTION_IS_NOT_REGISTERED);

        EcotoneLite::bootstrap(
            classesToResolve: [$handler::class],
            containerOrAvailableServices: [$handler],
            extensionObjects: $extensionObjects,
            enabledModules: [ModulePackageList::AMQP_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }

    public function test_application_is_refused_when_it_boots_with_its_connection_registered_only_under_a_name_the_transactions_do_not_know(): void
    {
        $handler = self::handlerOf('lib_only_channel');

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage(self::DEFAULT_CONNECTION_IS_NOT_REGISTERED);

        EcotoneLite::bootstrap(
            classesToResolve: [$handler::class],
            containerOrAvailableServices: [$handler, AmqpLibConnectionFactory::class => new AmqpLibConnectionFactory(['dsn' => self::dsn()])],
            extensionObjects: [AmqpBackedMessageChannelBuilder::create('lib_only_channel', AmqpLibConnectionFactory::class)],
            enabledModules: [ModulePackageList::AMQP_PACKAGE],
        );
    }

    public function test_application_boots_with_its_connection_registered_only_under_its_own_name_when_the_transactions_are_given_that_name(): void
    {
        $handler = self::handlerOf('own_name_channel');

        $ecotone = EcotoneLite::bootstrap(
            classesToResolve: [$handler::class],
            containerOrAvailableServices: [$handler, 'billing_broker' => new AmqpLibConnectionFactory(['dsn' => self::dsn()])],
            extensionObjects: [
                AmqpConfiguration::createWithDefaults()->withDefaultConnectionReferenceNames(['billing_broker']),
                AmqpBackedMessageChannelBuilder::create('own_name_channel', 'billing_broker'),
            ],
            enabledModules: [ModulePackageList::AMQP_PACKAGE],
        );

        self::assertNotNull($ecotone->getCommandBus());
    }

    public function test_application_without_any_rabbitmq_usage_boots_without_a_connection(): void
    {
        $handler = new class () {
            #[CommandHandler('order.place')]
            public function place(string $order): void
            {
            }
        };

        $ecotone = EcotoneLite::bootstrap(
            classesToResolve: [$handler::class],
            containerOrAvailableServices: [$handler],
            enabledModules: [ModulePackageList::AMQP_PACKAGE],
        );

        self::assertNotNull($ecotone->getCommandBus());
    }

    public function test_consuming_a_queue_channel_is_refused_naming_the_ways_out_when_the_default_connection_is_not_registered(): void
    {
        $handler = self::handlerOf('unregistered_queue_channel');
        $ecotone = $this->bootstrapFlowTesting(
            classesToResolve: [$handler::class],
            containerOrAvailableServices: [$handler],
            extensionObjects: [AmqpBackedMessageChannelBuilder::create('unregistered_queue_channel')],
            enabledModules: [ModulePackageList::AMQP_PACKAGE],
        );

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage(self::DEFAULT_CONNECTION_IS_NOT_REGISTERED);

        $ecotone->run('unregistered_queue_channel', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1, executionTimeLimitInMilliseconds: 1000));
    }

    public function test_consuming_a_stream_channel_is_refused_naming_the_ways_out_when_the_default_connection_is_not_registered(): void
    {
        $handler = self::handlerOf('unregistered_stream_channel');
        $ecotone = $this->bootstrapFlowTesting(
            classesToResolve: [$handler::class],
            containerOrAvailableServices: [$handler],
            extensionObjects: [
                AmqpQueue::createStreamQueue('unregistered_stream_queue'),
                AmqpStreamChannelBuilder::create(channelName: 'unregistered_stream_channel', startPosition: 'first', queueName: 'unregistered_stream_queue'),
            ],
            enabledModules: [ModulePackageList::AMQP_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage(self::DEFAULT_CONNECTION_IS_NOT_REGISTERED);

        $ecotone->run('unregistered_stream_channel', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1, executionTimeLimitInMilliseconds: 1000));
    }

    #[DataProvider('channelsSetUpByTheConsoleCommand')]
    public function test_setting_a_channel_up_from_the_console_is_refused_naming_the_ways_out_when_the_default_connection_is_not_registered(object $handler, array $extensionObjects): void
    {
        $ecotone = $this->bootstrapFlowTesting(
            classesToResolve: [$handler::class],
            containerOrAvailableServices: [$handler],
            extensionObjects: $extensionObjects,
            enabledModules: [ModulePackageList::AMQP_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage(self::DEFAULT_CONNECTION_IS_NOT_REGISTERED);

        $ecotone->runConsoleCommand('ecotone:migration:channel:setup', ['initialize' => true]);
    }

    public function test_amqp_transaction_attribute_naming_a_connection_the_transactions_do_not_know_is_refused_when_the_application_boots(): void
    {
        $handler = new class () {
            #[AmqpTransaction(['reporting_broker'])]
            #[CommandHandler('report.publish')]
            public function publish(string $report): void
            {
            }
        };

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage(
            '#[AmqpTransaction] on ' . $handler::class . '::publish() names the connection "reporting_broker", but Ecotone opens RabbitMQ transactions only on the connections in AmqpConfiguration::withDefaultConnectionReferenceNames(): "Ecotone\\Api\\Amqp\\AmqpConnectionFactory". Either add "reporting_broker" to AmqpConfiguration::createWithDefaults()->withDefaultConnectionReferenceNames([...]) in a #[ServiceContext] method, or name one of the configured connections in #[AmqpTransaction([...])].'
        );

        $this->bootstrapFlowTesting(
            classesToResolve: [$handler::class],
            containerOrAvailableServices: [$handler, ...$this->getConnectionFactoryReferences(), 'reporting_broker' => new AmqpLibConnectionFactory(['dsn' => self::dsn()])],
            enabledModules: [ModulePackageList::AMQP_PACKAGE],
        );
    }

    public function test_amqp_transaction_attribute_on_a_class_naming_a_connection_the_transactions_do_not_know_is_refused_when_the_application_boots(): void
    {
        $handler = new #[AmqpTransaction(['reporting_broker'])] class () {
            #[CommandHandler('report.publish')]
            public function publish(string $report): void
            {
            }
        };

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage(
            '#[AmqpTransaction] on ' . $handler::class . ' names the connection "reporting_broker", but Ecotone opens RabbitMQ transactions only on the connections in AmqpConfiguration::withDefaultConnectionReferenceNames(): "Ecotone\\Api\\Amqp\\AmqpConnectionFactory". Either add "reporting_broker" to AmqpConfiguration::createWithDefaults()->withDefaultConnectionReferenceNames([...]) in a #[ServiceContext] method, or name one of the configured connections in #[AmqpTransaction([...])].'
        );

        $this->bootstrapFlowTesting(
            classesToResolve: [$handler::class],
            containerOrAvailableServices: [$handler, ...$this->getConnectionFactoryReferences(), 'reporting_broker' => new AmqpLibConnectionFactory(['dsn' => self::dsn()])],
            enabledModules: [ModulePackageList::AMQP_PACKAGE],
        );
    }

    public static function channelsSetUpByTheConsoleCommand(): iterable
    {
        yield 'queue channel' => [self::handlerOf('unregistered_queue_channel'), [AmqpBackedMessageChannelBuilder::create('unregistered_queue_channel')]];
        yield 'stream channel' => [self::handlerOf('unregistered_stream_channel'), [
            AmqpQueue::createStreamQueue('unregistered_stream_queue'),
            AmqpStreamChannelBuilder::create(channelName: 'unregistered_stream_channel', startPosition: 'first', queueName: 'unregistered_stream_queue'),
        ]];
    }

    public static function usagesOfTheDefaultConnection(): iterable
    {
        yield 'queue channel' => [self::handlerOf('refused_queue_channel'), [AmqpBackedMessageChannelBuilder::create('refused_queue_channel')]];
        yield 'stream channel' => [self::handlerOf('refused_stream_channel'), [
            AmqpQueue::createStreamQueue('refused_stream_queue'),
            AmqpStreamChannelBuilder::create(channelName: 'refused_stream_channel', startPosition: 'first', queueName: 'refused_stream_queue'),
        ]];
        yield 'queue channel inside a dynamic channel' => [self::handlerOf('refused_dynamic_channel'), [
            DynamicMessageChannelBuilder::createRoundRobin('refused_dynamic_channel', ['refused_internal_channel'])
                ->withInternalChannels([AmqpBackedMessageChannelBuilder::create('refused_internal_channel')]),
        ]];
        yield 'publisher' => [new class () {
        }, [AmqpMessagePublisherConfiguration::create()]];
        yield 'message consumer' => [new class () {
            #[MessageConsumer('refused_consumer')]
            public function consume(string $payload): void
            {
            }
        }, [AmqpMessageConsumerConfiguration::create('refused_consumer', 'refused_consumer_queue')]];
        yield 'rabbit consumer' => [new class () {
            #[RabbitConsumer('refused_rabbit_consumer', 'refused_rabbit_consumer_queue')]
            public function consume(string $payload): void
            {
            }
        }, []];
        yield 'transaction on the command bus' => [new class () {
            #[CommandHandler('order.place')]
            public function place(string $order): void
            {
            }
        }, [AmqpConfiguration::createWithDefaults()->withTransactionOnCommandBus(true)]];
        yield 'amqp transaction attribute' => [new class () {
            #[AmqpTransaction]
            #[CommandHandler('order.place')]
            public function place(string $order): void
            {
            }
        }, []];
    }

    private static function handlerOf(string $channelName): object
    {
        return match ($channelName) {
            'refused_queue_channel' => new class () {
                #[Asynchronous('refused_queue_channel')]
                #[CommandHandler('order.place', endpointId: 'order.place.endpoint')]
                public function place(string $order): void
                {
                }
            },
            'refused_stream_channel' => new class () {
                #[Asynchronous('refused_stream_channel')]
                #[CommandHandler('order.place', endpointId: 'order.place.endpoint')]
                public function place(string $order): void
                {
                }
            },
            'refused_dynamic_channel' => new class () {
                #[Asynchronous('refused_dynamic_channel')]
                #[CommandHandler('order.place', endpointId: 'order.place.endpoint')]
                public function place(string $order): void
                {
                }
            },
            'lib_only_channel' => new class () {
                #[Asynchronous('lib_only_channel')]
                #[CommandHandler('order.place', endpointId: 'order.place.endpoint')]
                public function place(string $order): void
                {
                }
            },
            'own_name_channel' => new class () {
                #[Asynchronous('own_name_channel')]
                #[CommandHandler('order.place', endpointId: 'order.place.endpoint')]
                public function place(string $order): void
                {
                }
            },
            'unregistered_queue_channel' => new class () {
                #[Asynchronous('unregistered_queue_channel')]
                #[CommandHandler('order.place', endpointId: 'order.place.endpoint')]
                public function place(string $order): void
                {
                }
            },
            'unregistered_stream_channel' => new class () {
                #[Asynchronous('unregistered_stream_channel')]
                #[CommandHandler('order.place', endpointId: 'order.place.endpoint')]
                public function place(string $order): void
                {
                }
            },
        };
    }

    private static function dsn(): string
    {
        return getenv('RABBIT_HOST') ?: 'amqp://guest:guest@localhost:5672/%2f';
    }
}
