<?php

declare(strict_types=1);

namespace Test;

use DateTimeImmutable;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\FinalFailureStrategy;
use Ecotone\Api\ExtensionObject\InstantRetryConfiguration;
use Ecotone\Api\ExtensionObject\MediaType;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Api\Symfony\SymfonyMessengerMessageChannelBuilder;
use Exception;
use Fixture\MessengerConsumer\ExampleCommand;
use Fixture\MessengerConsumer\ExampleEvent;
use Fixture\MessengerConsumer\MessengerAsyncCommandHandler;
use Fixture\MessengerConsumer\MessengerAsyncEventHandler;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * @internal
 */
/**
 * licence Apache-2.0
 * @internal
 */
final class MessengerIntegrationTest extends WebTestCase
{
    use RestoresGlobalHandlers;

    public function setUp(): void
    {
        $connection = self::bootKernel()->getContainer()->get('Doctrine\DBAL\Connection-public');
        foreach (['messenger_messages', 'messenger_notified_messages'] as $table) {
            try {
                $connection->executeQuery("DELETE FROM {$table}");
            } catch (Exception) {
            }
        }
    }

    public function test_no_message_in_the_channel()
    {
        $channelName = 'messenger_async';

        $messaging = EcotoneLite::bootstrapFlowTesting(
            [MessengerAsyncCommandHandler::class],
            $this->bootKernel()->getContainer(),
            extensionObjects: [SymfonyMessengerMessageChannelBuilder::create($channelName)],
            enabledModules: [],
        );

        $messaging->run($channelName, ExecutionPollingMetadata::createWithTestingSetup());

        $this->assertEquals(
            [],
            $messaging->sendQueryWithRouting('consumer.getMessages')
        );
    }

    public function test_sending_and_receiving_message_from_channel()
    {
        $channelName = 'messenger_async';
        $messagePayload = new ExampleCommand(Uuid::v7()->toRfc4122());

        $messaging = EcotoneLite::bootstrapFlowTesting(
            [MessengerAsyncCommandHandler::class],
            $this->bootKernel()->getContainer(),
            extensionObjects: [SymfonyMessengerMessageChannelBuilder::create($channelName)],
            enabledModules: [],
        );
        $metadata = [
            MessageHeaders::MESSAGE_ID => Uuid::v7()->toRfc4122(),
            MessageHeaders::TIMESTAMP => 123333,
        ];

        $messaging->sendCommandWithRouting('execute.example_command', $messagePayload, metadata: $metadata);
        /** Consumer not yet run */
        $this->assertEquals(
            [],
            $messaging->sendQueryWithRouting('consumer.getMessages')
        );

        $messaging->run($channelName, ExecutionPollingMetadata::createWithTestingSetup());

        $receivedMessage = $messaging->sendQueryWithRouting('consumer.getMessages');
        $this->assertEquals($messagePayload, $receivedMessage[0]['payload']);
        $this->assertEquals($metadata[MessageHeaders::MESSAGE_ID], $receivedMessage[0]['headers'][MessageHeaders::MESSAGE_ID]);
        $this->assertEquals($metadata[MessageHeaders::TIMESTAMP], $receivedMessage[0]['headers'][MessageHeaders::TIMESTAMP]);
        $this->assertEquals($channelName, $receivedMessage[0]['headers'][MessageHeaders::POLLED_CHANNEL_NAME]);
        $this->assertEquals(MediaType::createApplicationXPHPWithTypeParameter($messagePayload::class), $receivedMessage[0]['headers'][MessageHeaders::CONTENT_TYPE]);
    }

    public function test_a_message_sent_after_a_run_emptied_a_channel_with_postgres_notifications_is_handled_by_the_next_run(): void
    {
        $consumer = new class () {
            private array $handled = [];

            #[Asynchronous('messenger_notified')]
            #[CommandHandler('register', endpointId: 'register.endpoint')]
            public function register(string $name): void
            {
                $this->handled[] = $name;
            }

            #[QueryHandler('consumer.handled')]
            public function handled(): array
            {
                return $this->handled;
            }
        };
        self::bootKernel();
        $messaging = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [],
            containerOrAvailableServices: [$consumer, 'messenger.transport.messenger_notified' => self::getContainer()->get('messenger.transport.messenger_notified')],
            extensionObjects: [SymfonyMessengerMessageChannelBuilder::create('messenger_notified')],
            enabledModules: [],
            initialTime: new DateTimeImmutable('2026-01-01 00:00:00'),
        );
        $messaging->sendCommandWithRouting('register', 'first');
        $messaging->run('messenger_notified', ExecutionPollingMetadata::createWithTestingSetup());
        $messaging->sendCommandWithRouting('register', 'second');
        $messaging->run('messenger_notified', ExecutionPollingMetadata::createWithTestingSetup());

        $this->assertSame(['first', 'second'], $messaging->sendQueryWithRouting('consumer.handled'));
    }

    public function test_acking_messages()
    {
        $channelName = 'messenger_async';
        $messagePayload = new ExampleCommand(Uuid::v7()->toRfc4122());

        $messaging = EcotoneLite::bootstrapFlowTesting(
            [MessengerAsyncCommandHandler::class],
            $this->bootKernel()->getContainer(),
            extensionObjects: [SymfonyMessengerMessageChannelBuilder::create($channelName)],
            enabledModules: [],
        );

        $messaging->sendCommandWithRouting('execute.example_command', $messagePayload);
        $this->assertCount(0, $messaging->sendQueryWithRouting('consumer.getMessages'));

        $messaging->run($channelName, ExecutionPollingMetadata::createWithTestingSetup());
        $messaging->run($channelName, ExecutionPollingMetadata::createWithTestingSetup());

        $this->assertCount(1, $messaging->sendQueryWithRouting('consumer.getMessages'));
    }

    public function test_requeing_message_when_fails()
    {
        $channelName = 'messenger_async';
        $messagePayload = new ExampleCommand(Uuid::v7()->toRfc4122());

        $messaging = EcotoneLite::bootstrapFlowTesting(
            [MessengerAsyncCommandHandler::class],
            $this->bootKernel()->getContainer(),
            extensionObjects: [
                SymfonyMessengerMessageChannelBuilder::create($channelName),
                InstantRetryConfiguration::createWithDefaults()->withAsynchronousEndpointsRetry(false),
            ],
            enabledModules: [],
        );

        $messaging->sendCommandWithRouting('execute.fail', $messagePayload);
        $messaging->run($channelName, ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1, stopOnError: false));
        $this->assertCount(1, $messaging->sendQueryWithRouting('consumer.getMessages'));

        $messaging->run($channelName, ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1, stopOnError: false));
        $this->assertCount(2, $messaging->sendQueryWithRouting('consumer.getMessages'));
    }

    public function test_using_custom_failure_strategy()
    {
        $channelName = 'messenger_async';
        $messagePayload = new ExampleCommand(Uuid::v7()->toRfc4122());

        $messaging = EcotoneLite::bootstrapFlowTesting(
            [MessengerAsyncCommandHandler::class],
            $this->bootKernel()->getContainer(),
            extensionObjects: [
                SymfonyMessengerMessageChannelBuilder::create($channelName)->withFinalFailureStrategy(FinalFailureStrategy::IGNORE),
                InstantRetryConfiguration::createWithDefaults()->withAsynchronousEndpointsRetry(false),
            ],
            enabledModules: [],
        );

        $messaging->sendCommandWithRouting('execute.fail', $messagePayload);
        $messaging->run($channelName, ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1, stopOnError: false));
        $this->assertCount(1, $messaging->sendQueryWithRouting('consumer.getMessages'));

        $messaging->run($channelName, ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1, stopOnError: false));
        $this->assertCount(1, $messaging->sendQueryWithRouting('consumer.getMessages'));
    }

    public function test_sending_via_routing_without_payload()
    {
        $channelName = 'messenger_async';

        $messaging = EcotoneLite::bootstrapFlowTesting(
            [MessengerAsyncCommandHandler::class],
            $this->bootKernel()->getContainer(),
            extensionObjects: [SymfonyMessengerMessageChannelBuilder::create($channelName)],
            enabledModules: [],
        );

        $messaging->sendCommandWithRouting('execute.noPayload');
        $this->assertCount(0, $messaging->sendQueryWithRouting('consumer.getMessages'));

        $messaging->run($channelName, ExecutionPollingMetadata::createWithTestingSetup());

        $this->assertCount(1, $messaging->sendQueryWithRouting('consumer.getMessages'));
    }

    public function test_sending_via_routing_with_array_payload()
    {
        $channelName = 'messenger_async';
        $payload = ['token' => 'test'];

        $messaging = EcotoneLite::bootstrapFlowTesting(
            [MessengerAsyncCommandHandler::class],
            $this->bootKernel()->getContainer(),
            extensionObjects: [SymfonyMessengerMessageChannelBuilder::create($channelName)],
            enabledModules: [],
        );

        $messaging->sendCommandWithRouting('execute.arrayPayload', $payload);
        $this->assertCount(0, $messaging->sendQueryWithRouting('consumer.getMessages'));

        $messaging->run($channelName, ExecutionPollingMetadata::createWithTestingSetup());

        $this->assertCount(1, $messaging->sendQueryWithRouting('consumer.getMessages'));
        $this->assertEquals($payload, $messaging->sendQueryWithRouting('consumer.getMessages')[0]['payload']);
    }

    public function test_keeping_content_type_when_non_object_payload()
    {
        $channelName = 'messenger_async';
        $payload = '{"name":"johny"}';

        $messaging = EcotoneLite::bootstrapFlowTesting(
            [MessengerAsyncCommandHandler::class],
            $this->bootKernel()->getContainer(),
            extensionObjects: [SymfonyMessengerMessageChannelBuilder::create($channelName)],
            enabledModules: [],
        );

        $messaging->sendCommandWithRouting('execute.stringPayload', $payload, MediaType::APPLICATION_JSON);

        $messaging->run($channelName, ExecutionPollingMetadata::createWithTestingSetup());

        $headers = $messaging->sendQueryWithRouting('consumer.getMessages')[0]['headers'];
        $this->assertEquals(
            $headers[MessageHeaders::CONTENT_TYPE],
            MediaType::APPLICATION_JSON
        );
    }

    public function test_adding_type_id_header()
    {
        $channelName = 'messenger_async';
        $messagePayload = new ExampleCommand(Uuid::v7()->toRfc4122());

        $messaging = EcotoneLite::bootstrapFlowTesting(
            [MessengerAsyncCommandHandler::class],
            $this->bootKernel()->getContainer(),
            extensionObjects: [SymfonyMessengerMessageChannelBuilder::create($channelName)],
            enabledModules: [],
        );

        $messaging->sendCommandWithRouting('execute.example_command', $messagePayload);
        $messaging->run($channelName, ExecutionPollingMetadata::createWithTestingSetup());

        $this->assertEquals(
            ExampleCommand::class,
            $messaging->sendQueryWithRouting('consumer.getMessages')[0]['headers'][MessageHeaders::TYPE_ID]
        );
    }

    public function test_sending_and_receiving_events()
    {
        $channelName = 'messenger_async';
        $messagePayload = new ExampleEvent(Uuid::v7()->toRfc4122());

        $messaging = EcotoneLite::bootstrapFlowTesting(
            [MessengerAsyncEventHandler::class],
            $this->bootKernel()->getContainer(),
            extensionObjects: [SymfonyMessengerMessageChannelBuilder::create($channelName)],
            enabledModules: [],
        );

        $messaging->publishEvent($messagePayload);
        /** Consumer not yet run */
        $this->assertEquals(
            [],
            $messaging->sendQueryWithRouting('consumer.getEvents')
        );

        $messaging->run($channelName, ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1));
        $this->assertEquals(
            [$messagePayload],
            $messaging->sendQueryWithRouting('consumer.getEvents')
        );

        $messaging->run($channelName, ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1));
        $this->assertEquals(
            [$messagePayload, $messagePayload],
            $messaging->sendQueryWithRouting('consumer.getEvents')
        );
    }

    public function test_sending_with_delay()
    {
        $channelName = 'messenger_async';
        $messagePayload = new ExampleCommand(Uuid::v7()->toRfc4122());

        $messaging = EcotoneLite::bootstrapFlowTesting(
            [MessengerAsyncCommandHandler::class],
            $this->bootKernel()->getContainer(),
            extensionObjects: [SymfonyMessengerMessageChannelBuilder::create($channelName)],
            enabledModules: [],
        );

        $messaging->sendCommandWithRouting('execute.example_command', $messagePayload, metadata: [
            MessageHeaders::DELIVERY_DELAY => 1000,
        ]);
        $messaging->run($channelName, ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1, executionTimeLimitInMilliseconds: 5000));
        $this->assertCount(1, $messaging->sendQueryWithRouting('consumer.getMessages'));
    }

    public function test_sending_with_delay_using_datetime()
    {
        $channelName = 'messenger_async';
        $messagePayload = new ExampleCommand(Uuid::v7()->toRfc4122());

        $messaging = EcotoneLite::bootstrapFlowTesting(
            [MessengerAsyncCommandHandler::class],
            $this->bootKernel()->getContainer(),
            extensionObjects: [SymfonyMessengerMessageChannelBuilder::create($channelName)],
            enabledModules: [],
        );

        $messaging->sendCommandWithRouting('execute.example_command', $messagePayload, metadata: [
            MessageHeaders::DELIVERY_DELAY => (new DateTimeImmutable())->modify('+1 second'),
        ]);
        $messaging->run($channelName, ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1, executionTimeLimitInMilliseconds: 5000));
        $this->assertCount(1, $messaging->sendQueryWithRouting('consumer.getMessages'));
    }
}
