<?php

declare(strict_types=1);

namespace Test\Ecotone\Dbal\Integration;

use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Deduplicated;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\Header;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\Attribute\Reference;
use Ecotone\Api\Composable\ComposableUnit;
use Ecotone\Api\Composable\ExposedCommandHandler;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\MediaType;
use Ecotone\Api\ExtensionObject\MessageChannelBuilder;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\Gateway\DocumentStore;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Test\LicenceTesting;
use RuntimeException;
use Test\Ecotone\Dbal\DbalMessagingTestCase;

/**
 * licence Apache-2.0
 * @internal
 */
final class ComposableDeduplicationTest extends DbalMessagingTestCase
{
    public function test_wire_message_redelivered_to_a_unit_with_the_same_id_is_handled_once(): void
    {
        $channel = SimpleMessageChannelBuilder::createQueueChannel('billing');
        $billing = $this->billing($this->chargingHandler(), $channel);

        foreach ([1, 2] as $delivery) {
            $this->deliver($billing, $channel, 'billing.charge', '0193a1c2-7b1e-7c3a-9d2e-5f6a7b8c9d0e');
        }

        self::assertSame(['order-1'], $billing->sendQueryWithRouting('billing.charged'));
    }

    public function test_wire_messages_with_one_id_for_two_handlers_of_a_unit_are_handled_once_by_each_handler(): void
    {
        $channel = SimpleMessageChannelBuilder::createQueueChannel('billing');
        $billing = $this->billing($this->chargingHandler(), $channel);

        foreach ([1, 2] as $delivery) {
            $this->deliver($billing, $channel, 'billing.charge', '0193a1c2-7b1e-7c3a-9d2e-5f6a7b8c9d0e');
            $this->deliver($billing, $channel, 'billing.refund', '0193a1c2-7b1e-7c3a-9d2e-5f6a7b8c9d0e');
        }

        self::assertSame(['order-1'], $billing->sendQueryWithRouting('billing.charged'));
        self::assertSame(['order-1'], $billing->sendQueryWithRouting('billing.refunded'));
    }

    public function test_event_of_the_application_fanned_out_to_two_handlers_of_a_unit_is_two_messages_with_their_own_ids_and_both_are_handled(): void
    {
        $channel = SimpleMessageChannelBuilder::createQueueChannel('billing');
        $billing = $this->billing(new class () {
            private array $handled = [];

            #[Asynchronous('billing')]
            #[EventHandler('order.was_placed', endpointId: 'billing.whenOrderWasPlaced')]
            public function charge(string $orderId, #[Header(MessageHeaders::MESSAGE_ID)] string $messageId): void
            {
                $this->handled['charge'][$messageId] = $orderId;
            }

            #[Asynchronous('billing')]
            #[EventHandler('order.was_placed', endpointId: 'billing.invoiceWhenOrderWasPlaced')]
            public function invoice(string $orderId, #[Header(MessageHeaders::MESSAGE_ID)] string $messageId): void
            {
                $this->handled['invoice'][$messageId] = $orderId;
            }

            #[QueryHandler('billing.handled')]
            public function handled(): array
            {
                return $this->handled;
            }
        }, $channel);
        $billing->runConsoleCommand('ecotone:composable:config', []);
        $shop = EcotoneLite::bootstrapFlowTesting(
            containerOrAvailableServices: [DbalConnectionFactory::class => $this->getConnectionFactory()],
            extensionObjects: [
                ServiceConfiguration::createWithDefaults()->withServiceName('shop'),
                $channel,
                ComposableUnit::fromJson($billing->getInMemoryConsoleWriter()->getWrittenContent()),
            ],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );

        $shop->publishEventWithRouting('order.was_placed', 'order-1', MediaType::TEXT_PLAIN);
        $billing->run('billing', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $handled = $billing->sendQueryWithRouting('billing.handled');

        self::assertSame(['order-1'], array_values($handled['charge']));
        self::assertSame(['order-1'], array_values($handled['invoice']));
        self::assertNotSame(array_keys($handled['charge']), array_keys($handled['invoice']));
    }

    public function test_two_wire_messages_with_one_deduplication_key_are_handled_once_by_a_deduplicated_handler_of_a_unit(): void
    {
        $channel = SimpleMessageChannelBuilder::createQueueChannel('billing');
        $billing = $this->billing(new class () {
            private array $charged = [];

            #[Asynchronous('billing')]
            #[Deduplicated('paymentAttempt')]
            #[CommandHandler('billing.charge', endpointId: 'billing.charge.endpoint')]
            public function charge(string $orderId): void
            {
                $this->charged[] = $orderId;
            }

            #[QueryHandler('billing.charged')]
            public function charged(): array
            {
                return $this->charged;
            }
        }, $channel);

        $this->deliver($billing, $channel, 'billing.charge', '0193a1c2-7b1e-7c3a-9d2e-5f6a7b8c9d0e', ['paymentAttempt' => 'attempt-1']);
        $this->deliver($billing, $channel, 'billing.charge', '0193a1c2-7b1e-7c3a-9d2e-5f6a7b8c9d0f', ['paymentAttempt' => 'attempt-1']);

        self::assertSame(['order-1'], $billing->sendQueryWithRouting('billing.charged'));
    }

    public function test_two_wire_messages_with_one_custom_header_are_both_handled_by_a_handler_of_a_unit_that_is_not_deduplicated(): void
    {
        $channel = SimpleMessageChannelBuilder::createQueueChannel('billing');
        $billing = $this->billing($this->chargingHandler(), $channel);

        $this->deliver($billing, $channel, 'billing.charge', '0193a1c2-7b1e-7c3a-9d2e-5f6a7b8c9d0e', ['paymentAttempt' => 'attempt-1']);
        $this->deliver($billing, $channel, 'billing.charge', '0193a1c2-7b1e-7c3a-9d2e-5f6a7b8c9d0f', ['paymentAttempt' => 'attempt-1']);

        self::assertSame(['order-1', 'order-1'], $billing->sendQueryWithRouting('billing.charged'));
    }

    public function test_command_of_a_unit_redelivered_with_the_same_id_is_handled_once_by_an_exposed_synchronous_handler(): void
    {
        $channel = SimpleMessageChannelBuilder::createQueueChannel('billing');
        $shop = $this->shopExposingItsHandlers($channel);

        foreach ([1, 2] as $delivery) {
            $this->deliver($shop, $channel, 'ticket.issue', '0193a1c2-7b1e-7c3a-9d2e-5f6a7b8c9d0e');
        }

        self::assertSame(['issue order-1'], $shop->sendQueryWithRouting('ticket.handled'));
    }

    public function test_commands_with_one_id_for_two_exposed_synchronous_handlers_on_one_queue_are_handled_once_by_each(): void
    {
        $channel = SimpleMessageChannelBuilder::createQueueChannel('billing');
        $shop = $this->shopExposingItsHandlers($channel);

        foreach ([1, 2] as $delivery) {
            $this->deliver($shop, $channel, 'ticket.issue', '0193a1c2-7b1e-7c3a-9d2e-5f6a7b8c9d0e');
            $this->deliver($shop, $channel, 'ticket.cancel', '0193a1c2-7b1e-7c3a-9d2e-5f6a7b8c9d0e');
        }

        self::assertSame(['issue order-1', 'cancel order-1'], $shop->sendQueryWithRouting('ticket.handled'));
    }

    public function test_exposed_synchronous_handler_failing_for_a_command_of_a_unit_leaves_nothing_it_stored(): void
    {
        $tickets = new class () {
            #[CommandHandler('ticket.issue', endpointId: 'ticket.issuing')]
            public function issue(string $orderId, #[Reference] DocumentStore $documentStore): void
            {
                $documentStore->addDocument('tickets', $orderId, '{}');

                throw new RuntimeException('printer out of paper');
            }

            #[QueryHandler('ticket.count')]
            public function count(#[Reference] DocumentStore $documentStore): int
            {
                return $documentStore->countDocuments('tickets');
            }
        };
        $channel = SimpleMessageChannelBuilder::createQueueChannel('billing');
        $shop = EcotoneLite::bootstrapFlowTesting(
            [$tickets::class],
            [$tickets, DbalConnectionFactory::class => $this->getConnectionFactory()],
            extensionObjects: [
                ServiceConfiguration::createWithDefaults()->withServiceName('shop'),
                $channel,
                ExposedCommandHandler::create('ticket.issuing', 'billing'),
            ],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );

        try {
            $this->deliver($shop, $channel, 'ticket.issue', '0193a1c2-7b1e-7c3a-9d2e-5f6a7b8c9d0e');
            self::fail();
        } catch (RuntimeException $exception) {
            self::assertSame('printer out of paper', $exception->getMessage());
        }

        self::assertSame(0, $shop->sendQueryWithRouting('ticket.count'));
    }

    private function shopExposingItsHandlers(MessageChannelBuilder $channel): FlowTestSupport
    {
        $tickets = new class () {
            private array $handled = [];

            #[CommandHandler('ticket.issue', endpointId: 'ticket.issuing')]
            public function issue(string $orderId): void
            {
                $this->handled[] = "issue {$orderId}";
            }

            #[CommandHandler('ticket.cancel', endpointId: 'ticket.cancelling')]
            public function cancel(string $orderId): void
            {
                $this->handled[] = "cancel {$orderId}";
            }

            #[QueryHandler('ticket.handled')]
            public function handled(): array
            {
                return $this->handled;
            }
        };

        return EcotoneLite::bootstrapFlowTesting(
            [$tickets::class],
            [$tickets, DbalConnectionFactory::class => $this->getConnectionFactory()],
            extensionObjects: [
                ServiceConfiguration::createWithDefaults()->withServiceName('shop'),
                $channel,
                ExposedCommandHandler::create('ticket.issuing', 'billing'),
                ExposedCommandHandler::create('ticket.cancelling', 'billing'),
            ],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }

    /**
     * @param array<string, string> $headers
     */
    private function deliver(FlowTestSupport $billing, MessageChannelBuilder $channel, string $handlerName, string $messageId, array $headers = []): void
    {
        EcotoneLite::bootstrapFlowTesting(extensionObjects: [$channel], enabledModules: [], licenceKey: LicenceTesting::VALID_LICENCE)->sendDirectToChannel('billing', 'order-1', [
            MessageHeaders::MESSAGE_ID => $messageId,
            MessageHeaders::CONTENT_TYPE => MediaType::TEXT_PLAIN,
            MessageHeaders::ROUTING_SLIP => $handlerName,
            ...$headers,
        ]);
        $billing->run('billing', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
    }

    private function chargingHandler(): object
    {
        return new class () {
            private array $charged = [];

            private array $refunded = [];

            #[Asynchronous('billing')]
            #[CommandHandler('billing.charge', endpointId: 'billing.charge.endpoint')]
            public function charge(string $orderId): void
            {
                $this->charged[] = $orderId;
            }

            #[Asynchronous('billing')]
            #[CommandHandler('billing.refund', endpointId: 'billing.refund.endpoint')]
            public function refund(string $orderId): void
            {
                $this->refunded[] = $orderId;
            }

            #[QueryHandler('billing.charged')]
            public function charged(): array
            {
                return $this->charged;
            }

            #[QueryHandler('billing.refunded')]
            public function refunded(): array
            {
                return $this->refunded;
            }
        };
    }

    private function billing(object $handler, MessageChannelBuilder $channel): FlowTestSupport
    {
        return EcotoneLite::composableUnitFlowTesting(
            'billing',
            [$handler::class],
            [$handler, DbalConnectionFactory::class => $this->getConnectionFactory()],
            extensionObjects: [
                ServiceConfiguration::createWithDefaults()->withServiceName('shop'),
                $channel,
            ],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }
}
