<?php

declare(strict_types=1);

namespace Test\Ecotone\Amqp\Integration;

use Ecotone\Api\Amqp\AmqpBackedMessageChannelBuilder;
use Ecotone\Api\Amqp\AmqpConfiguration;
use Ecotone\Api\Amqp\AmqpConnectionFactory;
use Ecotone\Api\Amqp\AmqpConnectionReference;
use Ecotone\Api\Amqp\AmqpExtConnectionFactory;
use Ecotone\Api\Amqp\AmqpLibConnectionFactory;
use Ecotone\Api\Amqp\AmqpQueue;
use Ecotone\Api\Amqp\AmqpStreamChannelBuilder;
use Ecotone\Api\Amqp\AmqpTransaction;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\ConsoleCommand;
use Ecotone\Api\Attribute\InternalHandler;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\Attribute\Reference;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\Gateway\CommandBus;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Messaging\Config\ConfigurationException;
use Ecotone\Test\LicenceTesting;
use Interop\Amqp\Impl\AmqpQueue as InteropAmqpQueue;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\Uid\Uuid;
use Test\Ecotone\Amqp\AmqpMessagingTestCase;
use Throwable;

/**
 * licence Apache-2.0
 * @internal
 */
final class AmqpConnectionReferenceTest extends AmqpMessagingTestCase
{
    public function setUp(): void
    {
        parent::setUp();
        try {
            self::getRabbitConnectionFactory()->createContext()->deleteQueue(new InteropAmqpQueue('default_connection_notifications'));
        } catch (Throwable) {
        }
    }

    public function test_default_connection_reference_does_not_name_a_driver(): void
    {
        self::assertSame(AmqpConnectionFactory::class, AmqpConnectionReference::DEFAULT);
        self::assertSame(AmqpConnectionFactory::class, AmqpConnectionReference::defaultConnection()->getReferenceName());
    }

    #[DataProvider('drivers')]
    public function test_message_is_delivered_over_the_driver_registered_as_the_default_connection(AmqpConnectionFactory $connectionFactory): void
    {
        $ecotone = $this->applicationWithDefaultConnection($connectionFactory, [
            AmqpBackedMessageChannelBuilder::create('default_connection_notifications'),
        ]);

        $ecotone->sendCommandWithRouting('notification.send', 'welcome');

        self::assertSame(['welcome'], $this->notificationsDeliveredTo($ecotone));
    }

    #[DataProvider('drivers')]
    public function test_command_bus_transaction_holds_back_the_message_of_a_failed_command_on_the_default_connection(AmqpConnectionFactory $connectionFactory): void
    {
        $ecotone = $this->applicationWithDefaultConnection($connectionFactory, [
            AmqpConfiguration::createWithDefaults()->withTransactionOnCommandBus(true),
            AmqpBackedMessageChannelBuilder::create('default_connection_notifications')->withPublisherConfirms(false),
        ]);

        $this->assertFailsAfterSending(fn () => $ecotone->sendCommandWithRouting('notification.sendAndFail', 'welcome'));

        self::assertSame([], $this->notificationsDeliveredTo($ecotone));
    }

    #[DataProvider('drivers')]
    public function test_command_bus_transaction_delivers_the_message_of_a_successful_command_on_the_default_connection(AmqpConnectionFactory $connectionFactory): void
    {
        $ecotone = $this->applicationWithDefaultConnection($connectionFactory, [
            AmqpConfiguration::createWithDefaults()->withTransactionOnCommandBus(true),
            AmqpBackedMessageChannelBuilder::create('default_connection_notifications')->withPublisherConfirms(false),
        ]);

        $ecotone->sendCommandWithRouting('notification.send', 'welcome');

        self::assertSame(['welcome'], $this->notificationsDeliveredTo($ecotone));
    }

    #[DataProvider('drivers')]
    public function test_amqp_transaction_attribute_holds_back_the_message_of_a_failed_handler_on_the_default_connection(AmqpConnectionFactory $connectionFactory): void
    {
        $ecotone = $this->applicationWithDefaultConnection($connectionFactory, [
            AmqpBackedMessageChannelBuilder::create('default_connection_notifications')->withPublisherConfirms(false),
        ]);

        $this->assertFailsAfterSending(fn () => $ecotone->sendCommandWithRouting('notification.sendInTransactionAndFail', 'welcome'));

        self::assertSame([], $this->notificationsDeliveredTo($ecotone));
    }

    #[DataProvider('drivers')]
    public function test_amqp_transaction_attribute_delivers_the_message_of_a_successful_handler_on_the_default_connection(AmqpConnectionFactory $connectionFactory): void
    {
        $ecotone = $this->applicationWithDefaultConnection($connectionFactory, [
            AmqpBackedMessageChannelBuilder::create('default_connection_notifications')->withPublisherConfirms(false),
        ]);

        $ecotone->sendCommandWithRouting('notification.sendInTransaction', 'welcome');

        self::assertSame(['welcome'], $this->notificationsDeliveredTo($ecotone));
    }

    #[DataProvider('drivers')]
    public function test_console_command_transaction_holds_back_the_message_of_a_failed_command_on_the_default_connection(AmqpConnectionFactory $connectionFactory): void
    {
        $ecotone = $this->applicationWithDefaultConnection($connectionFactory, [
            AmqpConfiguration::createWithDefaults()->withTransactionOnConsoleCommands(true),
            AmqpBackedMessageChannelBuilder::create('default_connection_notifications')->withPublisherConfirms(false),
        ]);

        $this->assertFailsAfterSending(fn () => $ecotone->runConsoleCommand('notification:sendAndFail', ['notification' => 'welcome']));

        self::assertSame([], $this->notificationsDeliveredTo($ecotone));
    }

    #[DataProvider('drivers')]
    public function test_console_command_transaction_delivers_the_message_of_a_successful_command_on_the_default_connection(AmqpConnectionFactory $connectionFactory): void
    {
        $ecotone = $this->applicationWithDefaultConnection($connectionFactory, [
            AmqpConfiguration::createWithDefaults()->withTransactionOnConsoleCommands(true),
            AmqpBackedMessageChannelBuilder::create('default_connection_notifications')->withPublisherConfirms(false),
        ]);

        $ecotone->runConsoleCommand('notification:send', ['notification' => 'welcome']);

        self::assertSame(['welcome'], $this->notificationsDeliveredTo($ecotone));
    }

    public function test_message_is_delivered_over_a_connection_registered_only_under_the_applications_own_name(): void
    {
        $notifications = new class () {
            private array $sent = [];

            #[Asynchronous('default_connection_notifications')]
            #[CommandHandler('notification.send', endpointId: 'notification.send.endpoint')]
            public function send(string $notification): void
            {
                $this->sent[] = $notification;
            }

            #[AmqpTransaction(['billing_broker'])]
            #[CommandHandler('notification.sendInTransaction')]
            public function sendInTransaction(string $notification, CommandBus $commandBus): void
            {
                $commandBus->sendWithRouting('notification.send', $notification);
            }

            #[QueryHandler('notification.sent')]
            public function sent(): array
            {
                return $this->sent;
            }
        };
        $ecotone = $this->bootstrapFlowTesting(
            classesToResolve: [$notifications::class],
            containerOrAvailableServices: [$notifications, 'billing_broker' => new AmqpLibConnectionFactory(['dsn' => self::dsn()])],
            extensionObjects: [
                AmqpConfiguration::createWithDefaults()->withDefaultConnectionReferenceNames(['billing_broker']),
                AmqpBackedMessageChannelBuilder::create('default_connection_notifications', 'billing_broker')->withPublisherConfirms(false),
            ],
            enabledModules: [ModulePackageList::AMQP_PACKAGE],
        );

        $ecotone->sendCommandWithRouting('notification.sendInTransaction', 'welcome');

        self::assertSame(['welcome'], $this->notificationsDeliveredTo($ecotone));
    }

    public function test_sending_is_refused_naming_the_ways_out_when_the_default_connection_is_not_registered(): void
    {
        $ecotone = $this->application(
            services: [AmqpLibConnectionFactory::class => new AmqpLibConnectionFactory(['dsn' => self::dsn()])],
            extensionObjects: [
                AmqpBackedMessageChannelBuilder::create('default_connection_notifications', AmqpLibConnectionFactory::class),
            ],
        );

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage(
            "RabbitMQ connection 'Ecotone\\Api\\Amqp\\AmqpConnectionFactory' is not registered as a service. Register your AmqpExtConnectionFactory or AmqpLibConnectionFactory under that name. If the connection is registered under a name of your own, pass that name to every channel, publisher and consumer, and to AmqpConfiguration::createWithDefaults()->withDefaultConnectionReferenceNames()."
        );

        $ecotone->sendCommandWithRouting('notification.send', 'welcome');
    }

    public function test_stream_channel_consumes_over_a_lib_connection_registered_under_its_own_name_beside_the_ext_default(): void
    {
        $handler = new class () {
            private array $handled = [];

            #[Asynchronous('own_name_stream_channel')]
            #[CommandHandler('stream.publish', endpointId: 'own_name_stream_consumer')]
            public function handle(string $payload): void
            {
                $this->handled[] = $payload;
            }

            #[QueryHandler('stream.handled')]
            public function handled(): array
            {
                return $this->handled;
            }
        };
        $queue = 'own_name_stream_queue_' . Uuid::v7()->toRfc4122();

        $ecotone = $this->bootstrapFlowTesting(
            classesToResolve: [$handler::class],
            containerOrAvailableServices: [
                $handler,
                AmqpConnectionFactory::class => new AmqpExtConnectionFactory(['dsn' => self::dsn()]),
                'stream_broker' => new AmqpLibConnectionFactory(['dsn' => self::dsn()]),
            ],
            extensionObjects: [
                AmqpQueue::createStreamQueue($queue),
                AmqpStreamChannelBuilder::create(channelName: 'own_name_stream_channel', startPosition: 'first', amqpConnectionReferenceName: 'stream_broker', queueName: $queue),
            ],
            enabledModules: [ModulePackageList::AMQP_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );

        $ecotone->sendCommandWithRouting('stream.publish', 'welcome');
        $ecotone->run('own_name_stream_channel', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertSame(['welcome'], $ecotone->sendQueryWithRouting('stream.handled'));
    }

    public function test_stream_channel_is_refused_when_its_connection_is_not_the_amqp_lib_driver(): void
    {
        $handler = new class () {
            #[InternalHandler(inputChannelName: 'ext_stream_channel', endpointId: 'ext_stream_consumer')]
            public function handle(string $payload): void
            {
            }
        };
        $queue = 'ext_stream_queue_' . Uuid::v7()->toRfc4122();

        $ecotone = $this->bootstrapFlowTesting(
            classesToResolve: [$handler::class],
            containerOrAvailableServices: [
                $handler,
                AmqpConnectionFactory::class => new AmqpExtConnectionFactory(['dsn' => self::dsn()]),
            ],
            extensionObjects: [
                AmqpQueue::createStreamQueue($queue),
                AmqpStreamChannelBuilder::create(channelName: 'ext_stream_channel', startPosition: 'first', queueName: $queue),
            ],
            enabledModules: [ModulePackageList::AMQP_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage(
            "Stream channel 'ext_stream_channel' cannot consume over the connection registered as 'Ecotone\\Api\\Amqp\\AmqpConnectionFactory': RabbitMQ Streams work only with Ecotone\\Api\\Amqp\\AmqpLibConnectionFactory. Register an AmqpLibConnectionFactory under that name, or pass the name of a connection that is one as amqpConnectionReferenceName to AmqpStreamChannelBuilder::create()."
        );

        $ecotone->run('ext_stream_channel', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1, executionTimeLimitInMilliseconds: 1000));
    }

    public function test_amqp_lib_connection_factory_establishes_a_real_broker_connection(): void
    {
        $connection_factory = new AmqpLibConnectionFactory(['dsn' => self::dsn()]);

        $context = $connection_factory->createContext();

        self::assertTrue($context->getLibChannel()->is_open());
    }

    public static function drivers(): iterable
    {
        yield 'ext' => [new AmqpExtConnectionFactory(['dsn' => self::dsn()])];
        yield 'lib' => [new AmqpLibConnectionFactory(['dsn' => self::dsn()])];
    }

    private static function dsn(): string
    {
        return getenv('RABBIT_HOST') ?: 'amqp://guest:guest@localhost:5672/%2f';
    }

    private function assertFailsAfterSending(callable $action): void
    {
        try {
            $action();
            self::fail('The action was expected to fail');
        } catch (RuntimeException $exception) {
            self::assertSame('failed after sending', $exception->getMessage());
        }
    }

    private function notificationsDeliveredTo(FlowTestSupport $ecotone): array
    {
        $ecotone->run('default_connection_notifications', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1, executionTimeLimitInMilliseconds: 1000));

        return $ecotone->sendQueryWithRouting('notification.sent');
    }

    private function applicationWithDefaultConnection(AmqpConnectionFactory $connectionFactory, array $extensionObjects): FlowTestSupport
    {
        return $this->application(services: [AmqpConnectionFactory::class => $connectionFactory], extensionObjects: $extensionObjects);
    }

    private function application(array $services, array $extensionObjects): FlowTestSupport
    {
        $notifications = new class () {
            private array $sent = [];

            #[Asynchronous('default_connection_notifications')]
            #[CommandHandler('notification.send', endpointId: 'notification.send.endpoint')]
            public function send(string $notification): void
            {
                $this->sent[] = $notification;
            }

            #[CommandHandler('notification.sendAndFail')]
            public function sendAndFail(string $notification, CommandBus $commandBus): void
            {
                $commandBus->sendWithRouting('notification.send', $notification);

                throw new RuntimeException('failed after sending');
            }

            #[AmqpTransaction]
            #[CommandHandler('notification.sendInTransaction')]
            public function sendInTransaction(string $notification, CommandBus $commandBus): void
            {
                $commandBus->sendWithRouting('notification.send', $notification);
            }

            #[AmqpTransaction]
            #[CommandHandler('notification.sendInTransactionAndFail')]
            public function sendInTransactionAndFail(string $notification, CommandBus $commandBus): void
            {
                $commandBus->sendWithRouting('notification.send', $notification);

                throw new RuntimeException('failed after sending');
            }

            #[ConsoleCommand('notification:send')]
            public function sendFromConsole(string $notification, #[Reference] CommandBus $commandBus): void
            {
                $commandBus->sendWithRouting('notification.send', $notification);
            }

            #[ConsoleCommand('notification:sendAndFail')]
            public function sendFromConsoleAndFail(string $notification, #[Reference] CommandBus $commandBus): void
            {
                $commandBus->sendWithRouting('notification.send', $notification);

                throw new RuntimeException('failed after sending');
            }

            #[QueryHandler('notification.sent')]
            public function sent(): array
            {
                return $this->sent;
            }
        };

        return $this->bootstrapFlowTesting(
            classesToResolve: [$notifications::class],
            containerOrAvailableServices: [$notifications, ...$services],
            extensionObjects: $extensionObjects,
            enabledModules: [ModulePackageList::AMQP_PACKAGE],
        );
    }
}
