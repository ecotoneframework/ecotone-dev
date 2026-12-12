<?php

declare(strict_types=1);

namespace Monorepo\CrossModuleTests\Tests\DataProtection;

use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\DataProtection\DataProtectionConfiguration;
use Ecotone\Api\DataProtection\Key;
use Ecotone\Api\DataProtection\Sensitive;
use Ecotone\Api\ExtensionObject\ModulePackageList;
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
        $this->expectExceptionMessage(IssueInvoice::class . ' has sensitive fields and is handled asynchronously on the Symfony Messenger channel `invoices`. A Symfony Messenger channel leaves serialization to its Symfony transport, so those fields would be stored unencrypted there and a data subject could not be forgotten. Handle ' . IssueInvoice::class . ' on a channel Ecotone serializes, as a DBAL, AMQP, SQS, Redis, Kafka or Laravel queue channel is.');

        EcotoneLite::bootstrapFlowTesting(
            [],
            [new class () {
                #[Asynchronous('invoices')]
                #[CommandHandler(endpointId: 'issueInvoice')]
                public function issue(IssueInvoice $command): void
                {
                }
            }],
            [
                DataProtectionConfiguration::create('primary', Key::createNewRandomKey()),
                SymfonyMessengerMessageChannelBuilder::create('invoices'),
            ],
            enabledModules: [ModulePackageList::DATA_PROTECTION_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }
}

final class IssueInvoice
{
    public function __construct(public string $invoiceId, #[Sensitive] public string $taxNumber)
    {
    }
}
