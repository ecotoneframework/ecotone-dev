<?php

declare(strict_types=1);

namespace Test\Ecotone\Amqp\Integration;

use Ecotone\Api\Amqp\AmqpBackedMessageChannelBuilder;
use Ecotone\Api\Amqp\AmqpConnectionFactory;
use Ecotone\Api\Amqp\AmqpExtConnectionFactory;
use Ecotone\Api\Amqp\AmqpLibConnectionFactory;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\InternalHandler;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\PollableChannelConfiguration;
use Ecotone\Api\ExtensionObject\RetryTemplateBuilder;
use Ecotone\Api\Gateway\EventBus;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Messaging\Message;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Test\LicenceTesting;
use Interop\Amqp\AmqpQueue;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Uid\Uuid;
use Test\Ecotone\Amqp\AmqpMessagingTestCase;

/**
 * licence Apache-2.0
 * @internal
 */
final class ErrorChannelWithHeaderMappingTest extends AmqpMessagingTestCase
{
    public static function connectionFactories(): iterable
    {
        yield 'ext' => [AmqpExtConnectionFactory::class];
        yield 'lib' => [AmqpLibConnectionFactory::class];
    }

    #[DataProvider('connectionFactories')]
    public function test_failure_at_the_delivery_confirmation_brings_the_left_out_headers_of_the_refused_message_to_the_error_channel(string $connectionFactoryClass): void
    {
        $shop = new class () {
            private array $failed = [];

            #[CommandHandler('order.place')]
            public function place(string $order, EventBus $eventBus): void
            {
                $eventBus->publishWithRouting('order.placed', 'accepted order', metadata: ['tenant' => 'acme', 'secret' => 'secret of accepted']);
                $eventBus->publishWithRouting('order.placed', 'refused order', metadata: ['tenant' => 'acme', 'secret' => 'secret of refused']);
            }

            #[Asynchronous('orders')]
            #[EventHandler('order.placed', endpointId: 'order.placed.endpoint')]
            public function onPlaced(string $order): void
            {
            }

            #[InternalHandler('failed_orders')]
            public function failed(Message $message): void
            {
                $this->failed[] = [...$message->getHeaders()->headers(), 'payload' => $message->getPayload()];
            }

            #[QueryHandler('failed.headers')]
            public function failedHeaders(): array
            {
                return $this->failed;
            }
        };
        $connectionFactory = new $connectionFactoryClass(['dsn' => getenv('RABBIT_HOST') ?: 'amqp://guest:guest@localhost:5672/%2f']);
        $queueName = $this->declareQueueKeepingOneMessage($connectionFactory);
        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$shop::class],
            containerOrAvailableServices: [$shop, AmqpConnectionFactory::class => $connectionFactory],
            extensionObjects: [
                AmqpBackedMessageChannelBuilder::create('orders', queueName: $queueName)->withRequiredExistingDestination()->withHeaderMapping('tenant')->withHighThroughputPublishing(),
                PollableChannelConfiguration::create('orders', RetryTemplateBuilder::fixedBackOff(1)->maxRetries(1))->withErrorChannel('failed_orders'),
            ],
            enabledModules: [ModulePackageList::AMQP_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );

        $ecotone->sendCommandWithRouting('order.place', 'espresso', metadata: [MessageHeaders::MESSAGE_ID => 'command-id', MessageHeaders::MESSAGE_CORRELATION_ID => 'correlation-id']);

        $failed = $ecotone->sendQueryWithRouting('failed.headers');
        self::assertSame(['secret of refused'], array_column($failed, 'secret'));
        self::assertSame('acme', $failed[0]['tenant']);
        self::assertSame('correlation-id', $failed[0][MessageHeaders::MESSAGE_CORRELATION_ID]);
        self::assertSame('command-id', $failed[0][MessageHeaders::PARENT_MESSAGE_ID]);
    }

    private function declareQueueKeepingOneMessage(AmqpConnectionFactory $connectionFactory): string
    {
        $queueName = Uuid::v7()->toRfc4122();
        $context = $connectionFactory->createContext();
        $queue = $context->createQueue($queueName);
        $queue->addFlag(AmqpQueue::FLAG_DURABLE);
        $queue->setArguments(['x-max-length' => 1, 'x-overflow' => 'reject-publish']);
        $context->declareQueue($queue);

        return $queueName;
    }
}
