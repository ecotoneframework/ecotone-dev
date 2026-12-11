<?php

declare(strict_types=1);

namespace Test\Ecotone\DataProtection\Integration;

use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\DataProtection\ChannelProtectionConfiguration;
use Ecotone\Api\DataProtection\DataProtectionConfiguration;
use Ecotone\Api\DataProtection\Key;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\JMSConverter\JMSConverterConfiguration;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Test\LicenceTesting;
use PHPUnit\Framework\TestCase;
use Test\Ecotone\DataProtection\TestQueueChannel;

/**
 * licence Apache-2.0
 * @internal
 */
final class ProtectedChannelRolloutTest extends TestCase
{
    public function test_a_plaintext_message_already_on_a_channel_is_handled_once_the_channel_is_protected(): void
    {
        $shipments = $this->shipments();
        $channel = TestQueueChannel::create('shipments');
        $unprotectedSender = $this->bootstrap($shipments, $channel);
        $protectedReceiver = $this->bootstrap(
            $shipments,
            $channel,
            DataProtectionConfiguration::create('primary', Key::createNewRandomKey()),
            ChannelProtectionConfiguration::create('shipments')->withSensitiveHeader('recipient'),
        );

        $unprotectedSender->sendCommand($sent = new ShipParcel('parcel-1', 'Baker Street 221b'), metadata: ['recipient' => 'Sherlock']);
        $protectedReceiver->run('shipments', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertEquals([[$sent, 'Sherlock']], $shipments->shipped);
    }

    public function test_a_protected_channel_carries_neither_the_payload_nor_the_sensitive_header_in_plaintext(): void
    {
        $shipments = $this->shipments();
        $channel = TestQueueChannel::create('shipments');
        $ecotone = $this->bootstrap(
            $shipments,
            $channel,
            DataProtectionConfiguration::create('primary', Key::createNewRandomKey()),
            ChannelProtectionConfiguration::create('shipments')->withSensitiveHeader('recipient')->withRequiredEncryption(),
        );

        $ecotone->sendCommand($sent = new ShipParcel('parcel-1', 'Baker Street 221b'), metadata: ['recipient' => 'Sherlock']);
        $ecotone->run('shipments', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertStringNotContainsString('Baker Street', $channel->getLastSentMessage()->getPayload());
        self::assertStringNotContainsString('Sherlock', $channel->getLastSentMessage()->getHeaders()->get('recipient'));
        self::assertEquals([[$sent, 'Sherlock']], $shipments->shipped);
    }

    public function test_a_channel_requiring_encryption_refuses_a_plaintext_payload(): void
    {
        $shipments = $this->shipments();
        $channel = TestQueueChannel::create('shipments');
        $unprotectedSender = $this->bootstrap($shipments, $channel);
        $protectedReceiver = $this->bootstrap(
            $shipments,
            $channel,
            DataProtectionConfiguration::create('primary', Key::createNewRandomKey()),
            ChannelProtectionConfiguration::create('shipments')->withRequiredEncryption(),
        );

        $unprotectedSender->sendCommand(new ShipParcel('parcel-1', 'Baker Street 221b'));

        $this->expectExceptionMessage("Channel `shipments` requires encryption, and received a message whose payload is not encrypted. An application that sends to this channel without ChannelProtectionConfiguration::create('shipments') is still deployed, or the message was sent before the channel was protected. Protect the channel in every sender, or remove withRequiredEncryption() until the plaintext messages are consumed.");

        $protectedReceiver->run('shipments', ExecutionPollingMetadata::createWithTestingSetup());
    }

    public function test_a_channel_requiring_encryption_refuses_a_plaintext_sensitive_header(): void
    {
        $shipments = $this->shipments();
        $channel = TestQueueChannel::create('shipments');
        $key = Key::createNewRandomKey();
        $senderProtectingThePayloadOnly = $this->bootstrap(
            $shipments,
            $channel,
            DataProtectionConfiguration::create('primary', $key),
            ChannelProtectionConfiguration::create('shipments'),
        );
        $protectedReceiver = $this->bootstrap(
            $shipments,
            $channel,
            DataProtectionConfiguration::create('primary', $key),
            ChannelProtectionConfiguration::create('shipments')->withSensitiveHeader('recipient')->withRequiredEncryption(),
        );

        $senderProtectingThePayloadOnly->sendCommand(new ShipParcel('parcel-1', 'Baker Street 221b'), metadata: ['recipient' => 'Sherlock']);

        $this->expectExceptionMessage("Channel `shipments` requires encryption, and received a message whose header `recipient` is not encrypted. An application that sends to this channel without ChannelProtectionConfiguration::create('shipments')->withSensitiveHeader('recipient') is still deployed, or the message was sent before the header was protected. Protect the header in every sender, or remove withRequiredEncryption() until the plaintext messages are consumed.");

        $protectedReceiver->run('shipments', ExecutionPollingMetadata::createWithTestingSetup());
    }

    private function shipments(): object
    {
        return new class () {
            public array $shipped = [];

            #[Asynchronous('shipments')]
            #[CommandHandler(endpointId: 'shipParcel')]
            public function ship(ShipParcel $command, array $headers): void
            {
                $this->shipped[] = [$command, $headers['recipient'] ?? null];
            }
        };
    }

    private function bootstrap(object $shipments, TestQueueChannel $channel, object ...$dataProtection): FlowTestSupport
    {
        return EcotoneLite::bootstrapFlowTesting(
            [ShipParcel::class],
            [$shipments],
            [
                ...$dataProtection,
                SimpleMessageChannelBuilder::create('shipments', $channel),
                JMSConverterConfiguration::createWithDefaults(),
            ],
            enabledModules: [ModulePackageList::DATA_PROTECTION_PACKAGE, ModulePackageList::JMS_CONVERTER_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }
}

final class ShipParcel
{
    public function __construct(public string $parcelId, public string $address)
    {
    }
}
