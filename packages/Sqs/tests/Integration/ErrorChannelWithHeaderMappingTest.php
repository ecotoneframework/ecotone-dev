<?php

declare(strict_types=1);

namespace Test\Ecotone\Sqs\Integration;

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
use Ecotone\Api\Sqs\SqsBackedMessageChannelBuilder;
use Ecotone\Api\Sqs\SqsConnectionFactory;
use Ecotone\Test\LicenceTesting;
use Test\Ecotone\Sqs\ConnectionTestCase;

/**
 * licence Apache-2.0
 * @internal
 */
final class ErrorChannelWithHeaderMappingTest extends ConnectionTestCase
{
    public function test_failure_at_the_delivery_confirmation_brings_the_left_out_headers_to_the_error_channel(): void
    {
        $shop = new class () {
            private array $failed = [];

            #[CommandHandler('order.place')]
            public function place(string $order, EventBus $eventBus): void
            {
                $eventBus->publishWithRouting('order.placed', 'accepted order', metadata: ['tenant' => 'acme', 'secret' => 'secret of accepted']);
                $eventBus->publishWithRouting('order.placed', str_repeat('x', 300_000), metadata: ['tenant' => 'acme', 'secret' => 'secret of refused']);
            }

            #[Asynchronous('mapped_orders')]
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
        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$shop::class],
            containerOrAvailableServices: [$shop, SqsConnectionFactory::class => $this->getConnectionFactory()],
            extensionObjects: [
                SqsBackedMessageChannelBuilder::create('mapped_orders')->withHeaderMapping('tenant')->withHighThroughputPublishing(),
                PollableChannelConfiguration::create('mapped_orders', RetryTemplateBuilder::fixedBackOff(1)->maxRetries(1))->withErrorChannel('failed_orders'),
            ],
            enabledModules: [ModulePackageList::SQS_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );

        $ecotone->sendCommandWithRouting('order.place', 'espresso', metadata: [MessageHeaders::MESSAGE_ID => 'command-id', MessageHeaders::MESSAGE_CORRELATION_ID => 'correlation-id']);

        $failed = $ecotone->sendQueryWithRouting('failed.headers');
        self::assertSame(['secret of refused'], array_column($failed, 'secret'));
        self::assertSame('acme', $failed[0]['tenant']);
        self::assertSame('correlation-id', $failed[0][MessageHeaders::MESSAGE_CORRELATION_ID]);
        self::assertSame('command-id', $failed[0][MessageHeaders::PARENT_MESSAGE_ID]);
    }
}
