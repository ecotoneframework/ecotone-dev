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
use Ecotone\Api\ExtensionObject\DynamicMessageChannelBuilder;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Symfony\SymfonyMessengerMessageChannelBuilder;
use Ecotone\Test\LicenceTesting;
use PHPUnit\Framework\TestCase;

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

    public function test_a_message_with_sensitive_fields_handled_on_a_dynamic_channel_holding_a_symfony_messenger_channel_of_its_own_is_refused_at_bootstrap(): void
    {
        $this->expectExceptionMessage($this->refusalOf(IssueInvoice::class, 'invoices_of_messenger'));

        $this->bootstrap(
            $this->invoicing(),
            DynamicMessageChannelBuilder::createRoundRobin('invoices', ['invoices_of_messenger'])
                ->withInternalChannels([SymfonyMessengerMessageChannelBuilder::create('invoices_of_messenger')]),
        );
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
