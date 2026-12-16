<?php

declare(strict_types=1);

namespace Monorepo\CrossModuleTests\Tests\DataProtection;

use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\DataProtection\DataProtectionConfiguration;
use Ecotone\Api\DataProtection\Key;
use Ecotone\Api\DataProtection\Sensitive;
use Ecotone\Api\ExtensionObject\CombinedMessageChannel;
use Ecotone\Api\ExtensionObject\DistributedServiceMap;
use Ecotone\Api\ExtensionObject\DynamicMessageChannelBuilder;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\Gateway\CommandBus;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Symfony\SymfonyMessengerMessageChannelBuilder;
use Ecotone\Test\LicenceTesting;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Throwable;

/**
 * licence Apache-2.0
 * @internal
 */
final class ProtectedMessagesOnSymfonyMessengerChannelsTest extends TestCase
{
    public function test_a_message_with_sensitive_fields_handled_on_a_symfony_messenger_channel_is_refused_at_bootstrap(): void
    {
        $this->expectExceptionMessage($this->refusalOf(IssueInvoice::class));

        $this->bootstrap($this->invoicing(), SymfonyMessengerMessageChannelBuilder::create('invoices'));
    }

    public function test_a_message_with_sensitive_fields_handled_on_a_dynamic_channel_leading_to_a_symfony_messenger_channel_is_refused_at_bootstrap(): void
    {
        $this->expectExceptionMessage($this->refusalOf(IssueInvoice::class, 'invoices_of_messenger'));

        $this->bootstrap(
            $this->invoicing(),
            DynamicMessageChannelBuilder::createRoundRobin('invoices', ['invoices_of_messenger']),
            SymfonyMessengerMessageChannelBuilder::create('invoices_of_messenger'),
        );
    }

    public function test_a_dynamic_channel_holding_a_symfony_messenger_channel_as_an_internal_channel_is_refused_at_bootstrap_once_a_class_has_sensitive_fields(): void
    {
        $this->expectExceptionMessage('The dynamic channel `invoices` holds the Symfony Messenger channel `invoices_of_messenger` as an internal channel, where a message with sensitive fields cannot be refused, and a Symfony Messenger channel stores such a message unencrypted. Register `invoices_of_messenger` as a channel of its own in a #[ServiceContext] and name it in the dynamic channel, or give the dynamic channel an internal channel Ecotone serializes, as a DBAL, AMQP, SQS, Redis, Kafka or Laravel queue channel is.');

        EcotoneLite::bootstrapFlowTesting(
            [IssueInvoice::class],
            [],
            [
                DataProtectionConfiguration::create('primary', Key::createNewRandomKey()),
                DynamicMessageChannelBuilder::createRoundRobin('invoices', ['invoices_of_messenger'])
                    ->withInternalChannels([SymfonyMessengerMessageChannelBuilder::create('invoices_of_messenger')]),
            ],
            enabledModules: [ModulePackageList::DATA_PROTECTION_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }

    public function test_a_message_with_sensitive_fields_handled_on_a_dynamic_channel_sending_to_a_symfony_messenger_channel_is_refused_at_bootstrap(): void
    {
        $this->expectExceptionMessage($this->refusalOf(IssueInvoice::class, 'invoices_of_messenger'));

        $this->bootstrap(
            $this->invoicing(),
            DynamicMessageChannelBuilder::createRoundRobinWithDifferentChannels('invoices', ['invoices_of_messenger'], ['queue']),
            SimpleMessageChannelBuilder::createQueueChannel('queue'),
            SymfonyMessengerMessageChannelBuilder::create('invoices_of_messenger'),
        );
    }

    public function test_a_message_with_sensitive_fields_handled_on_a_dynamic_channel_whose_default_target_is_a_symfony_messenger_channel_is_refused_at_bootstrap(): void
    {
        $this->expectExceptionMessage($this->refusalOf(IssueInvoice::class, 'invoices_of_messenger'));

        $this->bootstrap(
            $this->invoicing(),
            DynamicMessageChannelBuilder::createWithHeaderBasedStrategy('invoices', 'region', ['eu' => 'queue'], 'invoices_of_messenger'),
            SimpleMessageChannelBuilder::createQueueChannel('queue'),
            SymfonyMessengerMessageChannelBuilder::create('invoices_of_messenger'),
        );
    }

    public function test_a_message_with_sensitive_fields_sent_through_an_asynchronous_command_bus_on_a_symfony_messenger_channel_is_refused_when_sent(): void
    {
        $ecotone = $this->bootstrapWithATransport([InvoicingBus::class], [new class () {
            #[CommandHandler]
            public function issue(IssueInvoice $command): void
            {
            }
        }]);

        $this->expectExceptionMessage($this->refusalWhenSent());

        $ecotone->getGateway(InvoicingBus::class)->send(new IssueInvoice(invoiceId: 'invoice-1', taxNumber: 'PL5260001246'));
    }

    public function test_a_command_with_sensitive_fields_sent_to_another_service_through_a_symfony_messenger_channel_is_refused_when_sent(): void
    {
        $ecotone = $this->bootstrapWithATransport([], [], DistributedServiceMap::initialize()->withCommandMapping(targetServiceName: 'billing', channelName: 'invoices'));

        $this->expectExceptionMessage($this->refusalWhenSent());

        $ecotone->getDistributedBus()->convertAndSendCommand(targetServiceName: 'billing', routingKey: 'invoice.issue', command: new IssueInvoice(invoiceId: 'invoice-1', taxNumber: 'PL5260001246'));
    }

    public function test_an_event_with_sensitive_fields_published_to_other_services_through_a_symfony_messenger_channel_is_refused_when_published(): void
    {
        $ecotone = $this->bootstrapWithATransport([], [], DistributedServiceMap::initialize()->withEventMapping(channelName: 'invoices', subscriptionKeys: ['invoice.*']));

        $this->expectExceptionMessage($this->refusalWhenSent());

        $ecotone->getDistributedBus()->convertAndPublishEvent(routingKey: 'invoice.issued', event: new IssueInvoice(invoiceId: 'invoice-1', taxNumber: 'PL5260001246'));
    }

    public function test_a_dynamic_channel_that_only_sends_to_a_symfony_messenger_channel_refuses_a_message_with_sensitive_fields_and_passes_the_others(): void
    {
        $transport = new InMemoryTransport();
        $ecotone = EcotoneLite::bootstrapFlowTesting(
            [IssueInvoice::class],
            [
                new class () {
                    #[Asynchronous('invoices')]
                    #[CommandHandler('invoice.remind', endpointId: 'remindOfInvoice')]
                    public function remind(RemindOfInvoice $command): void
                    {
                    }

                    #[Asynchronous('invoices')]
                    #[CommandHandler('invoice.issue', endpointId: 'issueInvoiceByRoutingKey')]
                    public function issue(array $command): void
                    {
                    }
                },
                'messenger.transport.invoices' => $transport,
            ],
            [
                DataProtectionConfiguration::create('primary', Key::createNewRandomKey()),
                DynamicMessageChannelBuilder::createWithSendOnlyStrategy(SymfonyMessengerMessageChannelBuilder::create('invoices')),
            ],
            enabledModules: [ModulePackageList::DATA_PROTECTION_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );

        $ecotone->sendCommandWithRouting('invoice.remind', new RemindOfInvoice(invoiceId: 'invoice-1'));
        $sentBeforeTheRefusal = count($transport->getSent());
        try {
            $ecotone->sendCommandWithRouting('invoice.issue', new IssueInvoice(invoiceId: 'invoice-1', taxNumber: 'PL5260001246'));
            self::fail('The message with sensitive fields was expected to be refused');
        } catch (Throwable $refused) {
            self::assertSame($this->refusalWhenSent(), $refused->getMessage());
        }

        self::assertSame(1, $sentBeforeTheRefusal);
        self::assertCount(1, $transport->getSent());
    }

    public function test_a_message_with_sensitive_fields_handled_on_a_combined_channel_leading_to_a_symfony_messenger_channel_is_refused_at_bootstrap(): void
    {
        $this->expectExceptionMessage($this->refusalOf(IssueInvoice::class, 'invoices_of_messenger'));

        $this->bootstrap(
            $this->invoicing(),
            CombinedMessageChannel::create('invoices', ['outbox', 'invoices_of_messenger']),
            SimpleMessageChannelBuilder::createQueueChannel('outbox'),
            SymfonyMessengerMessageChannelBuilder::create('invoices_of_messenger'),
        );
    }

    public function test_a_handler_on_a_symfony_messenger_channel_typed_by_an_interface_of_a_message_with_sensitive_fields_is_refused_at_bootstrap(): void
    {
        $this->expectExceptionMessage($this->refusalOf(InvoiceCancelled::class));

        EcotoneLite::bootstrapFlowTesting(
            [InvoiceCancelled::class],
            [new class () {
                #[Asynchronous('invoices')]
                #[EventHandler(endpointId: 'whenInvoiceChanged')]
                public function whenChanged(InvoiceChange $event): void
                {
                }
            }],
            [DataProtectionConfiguration::create('primary', Key::createNewRandomKey()), SymfonyMessengerMessageChannelBuilder::create('invoices')],
            enabledModules: [ModulePackageList::DATA_PROTECTION_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }

    private function refusalOf(string $messageClass, string $channel = 'invoices'): string
    {
        return $messageClass . ' has sensitive fields and is handled asynchronously on the Symfony Messenger channel `' . $channel . '`. A Symfony Messenger channel leaves serialization to its Symfony transport, so those fields would be stored unencrypted there and a data subject could not be forgotten. Handle ' . $messageClass . ' on a channel Ecotone serializes, as a DBAL, AMQP, SQS, Redis, Kafka or Laravel queue channel is.';
    }

    private function refusalWhenSent(): string
    {
        return IssueInvoice::class . ' has sensitive fields and was sent to the Symfony Messenger channel `invoices`. A Symfony Messenger channel leaves serialization to its Symfony transport, so those fields would be stored unencrypted there and a data subject could not be forgotten. Send ' . IssueInvoice::class . ' through a channel Ecotone serializes, as a DBAL, AMQP, SQS, Redis, Kafka or Laravel queue channel is.';
    }

    private function bootstrapWithATransport(array $classes, array $services, object ...$extensions): FlowTestSupport
    {
        return EcotoneLite::bootstrapFlowTesting(
            [IssueInvoice::class, ...$classes],
            [...$services, 'messenger.transport.invoices' => new InMemoryTransport()],
            [
                DataProtectionConfiguration::create('primary', Key::createNewRandomKey()),
                SymfonyMessengerMessageChannelBuilder::create('invoices'),
                ServiceConfiguration::createWithDefaults()->withServiceName('invoicing'),
                ...$extensions,
            ],
            enabledModules: [ModulePackageList::DATA_PROTECTION_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }

    private function invoicing(): object
    {
        return new class () {
            #[Asynchronous('invoices')]
            #[CommandHandler(endpointId: 'issueInvoice')]
            public function issue(IssueInvoice $command): void
            {
            }
        };
    }

    private function bootstrap(object $handler, object ...$channels): void
    {
        EcotoneLite::bootstrapFlowTesting(
            [],
            [$handler],
            [DataProtectionConfiguration::create('primary', Key::createNewRandomKey()), ...$channels],
            enabledModules: [ModulePackageList::DATA_PROTECTION_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }
}

#[Asynchronous('invoices')]
interface InvoicingBus extends CommandBus
{
}

final class RemindOfInvoice
{
    public function __construct(public string $invoiceId)
    {
    }
}

interface InvoiceChange
{
}

final class InvoiceCancelled implements InvoiceChange
{
    public function __construct(public string $invoiceId, #[Sensitive] public string $taxNumber)
    {
    }
}

final class IssueInvoice
{
    public function __construct(public string $invoiceId, #[Sensitive] public string $taxNumber)
    {
    }
}
