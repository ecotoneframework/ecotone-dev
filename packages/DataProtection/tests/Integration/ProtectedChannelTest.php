<?php

declare(strict_types=1);

namespace Test\Ecotone\DataProtection\Integration;

use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\ChannelInterceptor;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\Headers;
use Ecotone\Api\Attribute\InternalHandler;
use Ecotone\Api\Attribute\Reference;
use Ecotone\Api\DataProtection\ChannelProtectionConfiguration;
use Ecotone\Api\DataProtection\DataProtectionConfiguration;
use Ecotone\Api\DataProtection\Key;
use Ecotone\Api\DataProtection\Sensitive;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\MediaType;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\PollableChannelConfiguration;
use Ecotone\Api\ExtensionObject\RetryTemplateBuilder;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\Gateway\EventBus;
use Ecotone\Api\JMSConverter\JMSConverterConfiguration;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Messaging\Message;
use Ecotone\Test\ChannelRefusingSends;
use Ecotone\Test\LicenceTesting;
use Ecotone\Test\StubLogger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * licence Apache-2.0
 * @internal
 */
final class ProtectedChannelTest extends TestCase
{
    public static function serializations(): iterable
    {
        yield 'serialized as JSON' => [MediaType::APPLICATION_JSON];
        yield 'serialized as XML' => [MediaType::APPLICATION_XML];
    }

    #[DataProvider('serializations')]
    public function test_a_command_sent_through_a_protected_channel_is_handled_with_its_payload_and_headers_as_sent(string $mediaType): void
    {
        $shipments = $this->shipments();
        $ecotone = $this->bootstrap($shipments, $this->channel($mediaType), $this->keys(), ChannelProtectionConfiguration::create('shipments')->withSensitiveHeader('recipient'));

        $ecotone->sendCommand($sent = new ShipParcel('parcel-1', 'Baker Street 221b'), metadata: ['recipient' => 'Sherlock', 'carrier' => 'Royal Mail']);
        $ecotone->run('shipments', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertEquals([[$sent, 'Sherlock', 'Royal Mail']], $shipments->handled);
    }

    #[DataProvider('serializations')]
    public function test_the_payload_and_the_sensitive_headers_of_a_protected_channel_are_unreadable_without_the_key_and_its_other_headers_are_readable(string $mediaType): void
    {
        $channel = $this->channel($mediaType);
        $ecotone = $this->bootstrap($this->shipments(), $channel, $this->keys(), ChannelProtectionConfiguration::create('shipments')->withSensitiveHeader('recipient'));

        $ecotone->sendCommand(new ShipParcel('parcel-1', 'Baker Street 221b'), metadata: ['recipient' => 'Sherlock', 'carrier' => 'Royal Mail']);
        [[$payload, $recipient, $carrier]] = $this->seenWithoutKeysOn($channel);

        self::assertSame([], preg_grep('/parcel-1|Baker Street/', [$payload]));
        self::assertStringNotContainsString('Sherlock', $recipient);
        self::assertSame('Royal Mail', $carrier);
    }

    #[DataProvider('serializations')]
    public function test_a_channel_protecting_only_headers_leaves_the_payload_readable(string $mediaType): void
    {
        $shipments = $this->shipments();
        $channel = $this->channel($mediaType);
        $ecotone = $this->bootstrap($shipments, $channel, $this->keys(), ChannelProtectionConfiguration::create('shipments')->withSensitivePayload(false)->withSensitiveHeader('recipient'));

        $ecotone->sendCommand($sent = new ShipParcel('parcel-1', 'Baker Street 221b'), metadata: ['recipient' => 'Sherlock']);
        $ecotone->run('shipments', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $ecotone->sendCommand($sent, metadata: ['recipient' => 'Sherlock']);
        [[$payload, $recipient]] = $this->seenWithoutKeysOn($channel);

        self::assertEquals([[$sent, 'Sherlock', null]], $shipments->handled);
        self::assertStringContainsString('Baker Street 221b', $payload);
        self::assertStringNotContainsString('Sherlock', $recipient);
    }

    #[DataProvider('serializations')]
    public function test_a_channel_naming_its_key_is_read_by_an_application_holding_only_that_key(string $mediaType): void
    {
        $shipments = $this->shipments();
        $channel = $this->channel($mediaType);
        $keyOfShipments = Key::createNewRandomKey();
        $protection = ChannelProtectionConfiguration::create('shipments')->withEncryptionKey('shipments')->withSensitiveHeader('recipient');
        $sender = $this->bootstrap($shipments, $channel, DataProtectionConfiguration::create('primary', Key::createNewRandomKey())->withKey('shipments', $keyOfShipments), $protection);
        $receiverHoldingOnlyTheShipmentsKey = $this->bootstrap($shipments, $channel, DataProtectionConfiguration::create('shipments', $keyOfShipments), $protection);

        $sender->sendCommand($sent = new ShipParcel('parcel-1', 'Baker Street 221b'), metadata: ['recipient' => 'Sherlock']);
        $receiverHoldingOnlyTheShipmentsKey->run('shipments', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertEquals([[$sent, 'Sherlock', null]], $shipments->handled);
    }

    #[DataProvider('serializations')]
    public function test_a_command_sent_by_routing_key_without_a_payload_keeps_its_sensitive_header_protected(string $mediaType): void
    {
        $shipments = $this->shipments();
        $channel = $this->channel($mediaType);
        $ecotone = $this->bootstrap($shipments, $channel, $this->keys(), ChannelProtectionConfiguration::create('shipments')->withSensitiveHeader('recipient'));

        $ecotone->sendCommandWithRouting('shipment.remind', metadata: ['recipient' => 'Sherlock']);
        $ecotone->run('shipments', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $ecotone->sendCommandWithRouting('shipment.remind', metadata: ['recipient' => 'Sherlock']);
        [[, $recipient]] = $this->seenWithoutKeysOn($channel);

        self::assertSame([['reminded', 'Sherlock', null]], $shipments->handled);
        self::assertStringNotContainsString('Sherlock', $recipient);
    }

    #[DataProvider('serializations')]
    public function test_an_event_published_through_a_protected_channel_is_handled_as_published_and_unreadable_without_the_key(string $mediaType): void
    {
        $shipments = $this->shipments();
        $channel = $this->channel($mediaType);
        $ecotone = $this->bootstrap($shipments, $channel, $this->keys(), ChannelProtectionConfiguration::create('shipments')->withSensitiveHeader('recipient'));

        $ecotone->publishEvent($published = new ParcelShipped('parcel-1', 'Baker Street 221b'), metadata: ['recipient' => 'Sherlock']);
        $ecotone->run('shipments', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $ecotone->publishEvent($published, metadata: ['recipient' => 'Sherlock']);
        [[$payload, $recipient]] = $this->seenWithoutKeysOn($channel);

        self::assertEquals([[$published, 'Sherlock', null]], $shipments->handled);
        self::assertStringNotContainsString('Baker Street', $payload);
        self::assertStringNotContainsString('Sherlock', $recipient);
    }

    #[DataProvider('serializations')]
    public function test_a_message_with_sensitive_fields_sent_through_a_protected_channel_is_handled_as_sent(string $mediaType): void
    {
        $shipments = $this->shipments();
        $ecotone = $this->bootstrap($shipments, $this->channel($mediaType), $this->keys(), ChannelProtectionConfiguration::create('shipments')->withSensitiveHeader('recipient'));

        $ecotone->sendCommand($sent = new InsureParcel('parcel-1', 'a violin'), metadata: ['recipient' => 'Sherlock']);
        $ecotone->run('shipments', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertEquals([[$sent, 'Sherlock', null]], $shipments->handled);
    }

    public function test_a_plaintext_message_already_on_a_channel_is_handled_once_the_channel_is_protected(): void
    {
        $shipments = $this->shipments();
        $channel = $this->channel(MediaType::APPLICATION_JSON);
        $unprotectedSender = $this->bootstrap($shipments, $channel);
        $protectedReceiver = $this->bootstrap($shipments, $channel, $this->keys(), ChannelProtectionConfiguration::create('shipments')->withSensitiveHeader('recipient'));

        $unprotectedSender->sendCommand($sent = new ShipParcel('parcel-1', 'Baker Street 221b'), metadata: ['recipient' => 'Sherlock']);
        $protectedReceiver->run('shipments', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertEquals([[$sent, 'Sherlock', null]], $shipments->handled);
    }

    public function test_a_channel_requiring_encryption_handles_what_a_protected_sender_sent(): void
    {
        $shipments = $this->shipments();
        $ecotone = $this->bootstrap($shipments, $this->channel(MediaType::APPLICATION_JSON), $this->keys(), ChannelProtectionConfiguration::create('shipments')->withSensitiveHeader('recipient')->withRequiredEncryption());

        $ecotone->sendCommand($sent = new ShipParcel('parcel-1', 'Baker Street 221b'), metadata: ['recipient' => 'Sherlock']);
        $ecotone->run('shipments', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertEquals([[$sent, 'Sherlock', null]], $shipments->handled);
    }

    public function test_a_channel_requiring_encryption_refuses_a_plaintext_payload(): void
    {
        $shipments = $this->shipments();
        $channel = $this->channel(MediaType::APPLICATION_JSON);
        $unprotectedSender = $this->bootstrap($shipments, $channel);
        $protectedReceiver = $this->bootstrap($shipments, $channel, $this->keys(), ChannelProtectionConfiguration::create('shipments')->withRequiredEncryption());

        $unprotectedSender->sendCommand(new ShipParcel('parcel-1', 'Baker Street 221b'));

        $this->expectExceptionMessage("Channel `shipments` requires encryption, and received a message whose payload is not encrypted. An application that sends to this channel without ChannelProtectionConfiguration::create('shipments') is still deployed, or the message was sent before the channel was protected. Protect the channel in every sender, or remove withRequiredEncryption() until the plaintext messages are consumed.");

        $protectedReceiver->run('shipments', ExecutionPollingMetadata::createWithTestingSetup());
    }

    public function test_a_channel_requiring_encryption_refuses_a_plaintext_sensitive_header(): void
    {
        $shipments = $this->shipments();
        $channel = $this->channel(MediaType::APPLICATION_JSON);
        $keys = $this->keys();
        $senderProtectingThePayloadOnly = $this->bootstrap($shipments, $channel, $keys, ChannelProtectionConfiguration::create('shipments'));
        $protectedReceiver = $this->bootstrap($shipments, $channel, $keys, ChannelProtectionConfiguration::create('shipments')->withSensitiveHeader('recipient')->withRequiredEncryption());

        $senderProtectingThePayloadOnly->sendCommand(new ShipParcel('parcel-1', 'Baker Street 221b'), metadata: ['recipient' => 'Sherlock']);

        $this->expectExceptionMessage("Channel `shipments` requires encryption, and received a message whose header `recipient` is not encrypted. An application that sends to this channel without ChannelProtectionConfiguration::create('shipments')->withSensitiveHeader('recipient') is still deployed, or the message was sent before the header was protected. Protect the header in every sender, or remove withRequiredEncryption() until the plaintext messages are consumed.");

        $protectedReceiver->run('shipments', ExecutionPollingMetadata::createWithTestingSetup());
    }

    public function test_protecting_a_channel_that_is_not_pollable_is_refused_at_bootstrap(): void
    {
        $this->expectExceptionMessage('`shipments` channel must be pollable channel to use Data Protection.');

        EcotoneLite::bootstrapFlowTesting(
            [],
            [],
            [$this->keys(), ChannelProtectionConfiguration::create('shipments'), SimpleMessageChannelBuilder::createDirectMessageChannel('shipments')],
            enabledModules: [ModulePackageList::DATA_PROTECTION_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }

    public function test_an_interceptor_of_the_application_right_after_the_protection_sees_a_collected_message_once_and_unreadable(): void
    {
        $application = new class () {
            public array $seen = [];

            #[CommandHandler('parcel.hand_over')]
            public function handOver(#[Reference] EventBus $eventBus): void
            {
                $eventBus->publish(new ParcelShipped('parcel-1', 'Baker Street 221b'), metadata: ['recipient' => 'Sherlock']);
            }

            #[ChannelInterceptor('shipments', precedence: 1998)]
            public function see(Message $message): void
            {
                $this->seen[] = [$message->getPayload(), $message->getHeaders()->get('recipient')];
            }
        };
        $shipments = $this->shipments();
        $ecotone = EcotoneLite::bootstrapFlowTesting(
            [ParcelShipped::class, $shipments::class, $application::class],
            [$shipments, $application],
            [$this->keys(), ChannelProtectionConfiguration::create('shipments')->withSensitiveHeader('recipient'), $this->channel(MediaType::APPLICATION_JSON), JMSConverterConfiguration::createWithDefaults()],
            enabledModules: [ModulePackageList::DATA_PROTECTION_PACKAGE, ModulePackageList::JMS_CONVERTER_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );

        $ecotone->sendCommandWithRouting('parcel.hand_over');

        self::assertCount(1, $application->seen);
        self::assertSame([], preg_grep('/Baker Street|Sherlock/', $application->seen[0]));
    }

    private function keys(): DataProtectionConfiguration
    {
        return DataProtectionConfiguration::create('primary', Key::createNewRandomKey());
    }

    private function channel(string $mediaType): SimpleMessageChannelBuilder
    {
        return SimpleMessageChannelBuilder::createQueueChannel('shipments', conversionMediaType: $mediaType);
    }

    public function test_sensitive_header_the_mapping_left_out_reaches_the_error_channel_unreadable(): void
    {
        $failed = $this->headersOfFailedShipment(['recipient' => 'Sherlock', 'carrier' => 'Royal Mail'], StubLogger::create());

        self::assertSame('Royal Mail', $failed['carrier']);
        self::assertNotSame('', $failed['recipient']);
        self::assertStringNotContainsString('Sherlock', $failed['recipient']);
    }

    public function test_sensitive_header_the_mapping_left_out_that_can_not_be_encrypted_is_dropped_and_logged_once_by_name(): void
    {
        $logger = StubLogger::create();

        $failed = $this->headersOfFailedShipment(['recipient' => ['name' => 'Sherlock'], 'carrier' => 'Royal Mail'], $logger);

        self::assertSame('Royal Mail', $failed['carrier']);
        self::assertArrayNotHasKey('recipient', $failed);
        $lines = [...$logger->getError(), ...$logger->getInfo()];
        self::assertCount(1, array_filter($lines, fn (string $line): bool => str_contains($line, '`recipient`') && str_contains($line, '`shipments`')));
        self::assertStringNotContainsString('Sherlock', implode("\n", $lines));
    }

    private function headersOfFailedShipment(array $metadata, StubLogger $logger): array
    {
        $failedShipments = new class () {
            public array $failed = [];

            #[InternalHandler('failed_shipments')]
            public function failed(#[Headers] array $headers): void
            {
                $this->failed[] = $headers;
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [ShipParcel::class, $failedShipments::class],
            containerOrAvailableServices: [$this->shipments(), $failedShipments, 'logger' => $logger],
            extensionObjects: [
                $this->keys(),
                ChannelProtectionConfiguration::create('shipments')->withSensitiveHeader('recipient'),
                SimpleMessageChannelBuilder::create(messageChannelName: 'shipments', messageChannel: ChannelRefusingSends::always('shipments'), conversionMediaType: MediaType::APPLICATION_JSON)->withHeaderMapping('nothing'),
                PollableChannelConfiguration::create('shipments', RetryTemplateBuilder::fixedBackOff(1)->maxRetries(1))->withErrorChannel('failed_shipments'),
                JMSConverterConfiguration::createWithDefaults(),
            ],
            enabledModules: [ModulePackageList::DATA_PROTECTION_PACKAGE, ModulePackageList::JMS_CONVERTER_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );

        $ecotone->sendCommand(new ShipParcel('parcel-1', 'Baker Street 221b'), metadata: $metadata);

        self::assertCount(1, $failedShipments->failed);

        return $failedShipments->failed[0];
    }

    private function shipments(): object
    {
        return new class () {
            public array $handled = [];

            #[Asynchronous('shipments')]
            #[CommandHandler(endpointId: 'shipParcel')]
            public function ship(ShipParcel $command, array $headers): void
            {
                $this->handled[] = [$command, $headers['recipient'] ?? null, $headers['carrier'] ?? null];
            }

            #[Asynchronous('shipments')]
            #[CommandHandler('shipment.remind', endpointId: 'remindOfShipment')]
            public function remind(#[Headers] array $headers): void
            {
                $this->handled[] = ['reminded', $headers['recipient'] ?? null, $headers['carrier'] ?? null];
            }

            #[Asynchronous('shipments')]
            #[EventHandler(endpointId: 'whenParcelShipped')]
            public function whenShipped(ParcelShipped $event, array $headers): void
            {
                $this->handled[] = [$event, $headers['recipient'] ?? null, $headers['carrier'] ?? null];
            }

            #[Asynchronous('shipments')]
            #[CommandHandler(endpointId: 'insureParcel')]
            public function insure(InsureParcel $command, array $headers): void
            {
                $this->handled[] = [$command, $headers['recipient'] ?? null, $headers['carrier'] ?? null];
            }
        };
    }

    private function seenWithoutKeysOn(SimpleMessageChannelBuilder $channel): array
    {
        $applicationWithoutKeys = new class () {
            public array $seen = [];

            #[Asynchronous('shipments')]
            #[CommandHandler('seen.shipParcel', endpointId: 'shipParcel')]
            public function seeShipParcel(string $payload, array $headers): void
            {
                $this->seen[] = [$payload, $headers['recipient'] ?? null, $headers['carrier'] ?? null];
            }

            #[Asynchronous('shipments')]
            #[CommandHandler('seen.remindOfShipment', endpointId: 'remindOfShipment')]
            public function seeReminder(string $payload, array $headers): void
            {
                $this->seen[] = [$payload, $headers['recipient'] ?? null, $headers['carrier'] ?? null];
            }

            #[Asynchronous('shipments')]
            #[CommandHandler('seen.whenParcelShipped', endpointId: 'whenParcelShipped')]
            public function seeParcelShipped(string $payload, array $headers): void
            {
                $this->seen[] = [$payload, $headers['recipient'] ?? null, $headers['carrier'] ?? null];
            }
        };
        EcotoneLite::bootstrapFlowTesting([], [$applicationWithoutKeys], [$channel], enabledModules: [])
            ->run('shipments', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        return $applicationWithoutKeys->seen;
    }

    private function bootstrap(object $shipments, SimpleMessageChannelBuilder $channel, object ...$dataProtection): FlowTestSupport
    {
        return EcotoneLite::bootstrapFlowTesting(
            [ShipParcel::class, ParcelShipped::class, InsureParcel::class],
            [$shipments],
            [...$dataProtection, $channel, JMSConverterConfiguration::createWithDefaults()],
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

final class ParcelShipped
{
    public function __construct(public string $parcelId, public string $address)
    {
    }
}

final class InsureParcel
{
    public function __construct(public string $parcelId, #[Sensitive] public string $contents)
    {
    }
}
