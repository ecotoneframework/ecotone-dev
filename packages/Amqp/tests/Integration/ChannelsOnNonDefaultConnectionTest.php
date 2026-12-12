<?php

declare(strict_types=1);

namespace Test\Ecotone\Amqp\Integration;

use Ecotone\Api\Amqp\AmqpBackedMessageChannelBuilder;
use Ecotone\Api\Amqp\AmqpConfiguration;
use Ecotone\Api\Amqp\AmqpLibConnectionFactory;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\Gateway\CommandBus;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Interop\Amqp\Impl\AmqpQueue;
use RuntimeException;
use Test\Ecotone\Amqp\AmqpMessagingTestCase;
use Throwable;

/**
 * licence Apache-2.0
 * @internal
 */
final class ChannelsOnNonDefaultConnectionTest extends AmqpMessagingTestCase
{
    public function setUp(): void
    {
        parent::setUp();
        try {
            self::getRabbitConnectionFactory()->createContext()->deleteQueue(new AmqpQueue('lib_only_notifications'));
        } catch (Throwable) {
        }
    }

    public function test_message_is_delivered_when_the_application_registers_only_the_connection_its_channels_name(): void
    {
        $ecotone = $this->applicationRegisteringOnlyTheLibConnection([
            AmqpBackedMessageChannelBuilder::create('lib_only_notifications', AmqpLibConnectionFactory::class),
        ]);

        $ecotone->sendCommandWithRouting('notification.send', 'welcome');
        $ecotone->run('lib_only_notifications', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1, executionTimeLimitInMilliseconds: 2000));

        self::assertSame(['welcome'], $ecotone->sendQueryWithRouting('notification.sent'));
    }

    public function test_command_bus_transaction_holds_back_the_message_of_a_failed_command_on_the_connection_the_channels_name(): void
    {
        $ecotone = $this->applicationRegisteringOnlyTheLibConnection([
            AmqpConfiguration::createWithDefaults()->withTransactionOnCommandBus(true),
            AmqpBackedMessageChannelBuilder::create('lib_only_notifications', AmqpLibConnectionFactory::class)->withPublisherConfirms(false),
        ]);

        try {
            $ecotone->sendCommandWithRouting('notification.sendAndFail', 'welcome');
            self::fail('The command was expected to fail');
        } catch (RuntimeException $exception) {
            self::assertSame('failed after sending', $exception->getMessage());
        }
        $ecotone->run('lib_only_notifications', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1, executionTimeLimitInMilliseconds: 1000));

        self::assertSame([], $ecotone->sendQueryWithRouting('notification.sent'));
    }

    public function test_command_bus_transaction_delivers_the_message_of_a_successful_command_on_the_connection_the_channels_name(): void
    {
        $ecotone = $this->applicationRegisteringOnlyTheLibConnection([
            AmqpConfiguration::createWithDefaults()->withTransactionOnCommandBus(true),
            AmqpBackedMessageChannelBuilder::create('lib_only_notifications', AmqpLibConnectionFactory::class)->withPublisherConfirms(false),
        ]);

        $ecotone->sendCommandWithRouting('notification.send', 'welcome');
        $ecotone->run('lib_only_notifications', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1, executionTimeLimitInMilliseconds: 2000));

        self::assertSame(['welcome'], $ecotone->sendQueryWithRouting('notification.sent'));
    }

    /**
     * @param object[] $extensionObjects
     */
    private function applicationRegisteringOnlyTheLibConnection(array $extensionObjects): FlowTestSupport
    {
        $notifications = new class () {
            private array $sent = [];

            #[Asynchronous('lib_only_notifications')]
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

            #[QueryHandler('notification.sent')]
            public function sent(): array
            {
                return $this->sent;
            }
        };

        return $this->bootstrapFlowTesting(
            classesToResolve: [$notifications::class],
            containerOrAvailableServices: [
                $notifications,
                AmqpLibConnectionFactory::class => new AmqpLibConnectionFactory(['dsn' => getenv('RABBIT_HOST') ?: 'amqp://guest:guest@localhost:5672/%2f']),
            ],
            extensionObjects: $extensionObjects,
            enabledModules: [ModulePackageList::AMQP_PACKAGE],
        );
    }
}
