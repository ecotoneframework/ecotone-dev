<?php

declare(strict_types=1);

namespace Test\Ecotone\DataProtection\Integration;

use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\DataProtection\ChannelProtectionConfiguration;
use Ecotone\Api\DataProtection\DataProtectionConfiguration;
use Ecotone\Api\DataProtection\Key;
use Ecotone\Api\DataProtection\Sensitive;
use Ecotone\Api\DataProtection\WithEncryptionKey;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\MediaType;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\JMSConverter\JMSConverterConfiguration;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Test\LicenceTesting;
use PHPUnit\Framework\TestCase;

/**
 * licence Apache-2.0
 * @internal
 */
final class EncryptedValuesNameTheirKeyTest extends TestCase
{
    private const ECOTONE_1_KEY = 'def0000050557c9085f9e3fadc3a5a88a1ce6d38f32b2ad10d16c449b9337f8664272fcfdf07418b44bcb7fcc149bebdd926f569c52a326dc796e9e671217e799bee8318';
    private const CARD_NUMBER_ENCRYPTED_BY_ECOTONE_1 = 'def502002f6a9c28d04b1fd11359abb917a1b0a5223f1488d991182b7127addf9676f3448be3694682f09a6f650b46740ae5941190b6c9557edb623bd1c78a2351ff9611339402061716ae4e813876ef7e895ec79462daef0f26df759d62f4ed8161613b8616c8';

    public function test_a_message_encrypted_before_a_key_rotation_is_handled_after_it(): void
    {
        $payments = $this->payments();
        $channel = $this->channel();
        $keyOf2026 = Key::createNewRandomKey();
        $beforeRotation = $this->bootstrap($payments, $channel, DataProtectionConfiguration::create('2026', $keyOf2026));
        $afterRotation = $this->bootstrap(
            $payments,
            $channel,
            DataProtectionConfiguration::create('2026', $keyOf2026)->withKey('2027', Key::createNewRandomKey(), asDefault: true),
        );

        $beforeRotation->sendCommand($sent = new ChargeCard(paymentId: 'payment-1', cardNumber: '4111-1111-1111-1111'));
        $afterRotation->run('payments', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertEquals([$sent], $payments->charged);
    }

    public function test_after_a_key_rotation_messages_are_encrypted_with_the_new_key(): void
    {
        $payments = $this->payments();
        $channel = $this->channel();
        $keyOf2027 = Key::createNewRandomKey();
        $afterRotation = $this->bootstrap(
            $payments,
            $channel,
            DataProtectionConfiguration::create('2026', Key::createNewRandomKey())->withKey('2027', $keyOf2027, asDefault: true),
        );
        $onceTheOldKeyIsRetired = $this->bootstrap($payments, $channel, DataProtectionConfiguration::create('2027', $keyOf2027));

        $afterRotation->sendCommand($sent = new ChargeCard(paymentId: 'payment-1', cardNumber: '4111-1111-1111-1111'));
        $onceTheOldKeyIsRetired->run('payments', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertEquals([$sent], $payments->charged);
    }

    public function test_a_sensitive_field_is_not_readable_by_an_application_without_the_key_and_the_other_fields_are(): void
    {
        $channel = $this->channel();
        $ecotone = $this->bootstrap($this->payments(), $channel, DataProtectionConfiguration::create('2026', Key::createNewRandomKey()));

        $ecotone->sendCommand(new ChargeCard(paymentId: 'payment-1', cardNumber: '4111-1111-1111-1111'));
        $seenWithoutTheKey = json_decode($this->payloadsSeenWithoutKeysOn($channel)[0], true);

        self::assertSame('payment-1', $seenWithoutTheKey['paymentId']);
        self::assertStringNotContainsString('4111', $seenWithoutTheKey['cardNumber']);
    }

    public function test_a_message_sent_before_data_protection_was_switched_on_is_handled_after_it(): void
    {
        $payments = $this->payments();
        $channel = $this->channel();
        $withoutDataProtection = $this->bootstrap($payments, $channel);
        $withDataProtection = $this->bootstrap($payments, $channel, DataProtectionConfiguration::create('2026', Key::createNewRandomKey()));

        $withoutDataProtection->sendCommand($sent = new ChargeCard(paymentId: 'payment-1', cardNumber: '4111-1111-1111-1111'));
        $withDataProtection->run('payments', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertEquals([$sent], $payments->charged);
    }

    public function test_a_message_encrypted_by_ecotone_1_is_handled(): void
    {
        $payments = $this->payments();
        $channel = $this->channel();
        $sender = $this->bootstrap($payments, $channel);
        $receiver = $this->bootstrap(
            $payments,
            $channel,
            DataProtectionConfiguration::create('2026', Key::loadFromAsciiSafeString(self::ECOTONE_1_KEY))->withKey('2027', Key::createNewRandomKey(), asDefault: true),
        );

        $sender->sendCommandWithRouting(
            'payment.charge',
            json_encode(['paymentId' => 'payment-1', 'cardNumber' => self::CARD_NUMBER_ENCRYPTED_BY_ECOTONE_1]),
            MediaType::APPLICATION_JSON,
        );
        $receiver->run('payments', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertEquals([new ChargeCard(paymentId: 'payment-1', cardNumber: '4111-1111-1111-1111')], $payments->charged);
    }

    public function test_a_message_encrypted_with_a_key_that_is_no_longer_configured_is_refused_naming_the_key(): void
    {
        $payments = $this->payments();
        $channel = $this->channel();
        $sender = $this->bootstrap($payments, $channel, DataProtectionConfiguration::create('2026', Key::createNewRandomKey()));
        $receiver = $this->bootstrap($payments, $channel, DataProtectionConfiguration::create('2027', Key::createNewRandomKey()));

        $sender->sendCommand(new ChargeCard(paymentId: 'payment-1', cardNumber: '4111-1111-1111-1111'));

        $this->expectExceptionMessage("A value was encrypted with key `2026`, which is not configured (configured keys: 2027). Add it back with DataProtectionConfiguration::withKey('2026', ...): a key has to stay configured for as long as values encrypted with it are stored or queued.");

        $receiver->run('payments', ExecutionPollingMetadata::createWithTestingSetup());
    }

    public function test_a_message_class_naming_a_key_that_is_not_configured_is_refused_at_bootstrap(): void
    {
        $this->expectExceptionMessage('#[WithEncryptionKey] on ' . RefundCard::class . " names the encryption key `refunds`, which is not configured (configured keys: 2026). Add it with DataProtectionConfiguration::withKey('refunds', ...), or name one of the configured keys.");

        EcotoneLite::bootstrapFlowTesting(
            [RefundCard::class],
            [],
            [DataProtectionConfiguration::create('2026', Key::createNewRandomKey())],
            enabledModules: [ModulePackageList::DATA_PROTECTION_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }

    public function test_a_channel_naming_a_key_that_is_not_configured_is_refused_at_bootstrap(): void
    {
        $this->expectExceptionMessage("ChannelProtectionConfiguration of channel `payments` names the encryption key `refunds`, which is not configured (configured keys: 2026). Add it with DataProtectionConfiguration::withKey('refunds', ...), or name one of the configured keys.");

        EcotoneLite::bootstrapFlowTesting(
            [],
            [],
            [
                DataProtectionConfiguration::create('2026', Key::createNewRandomKey()),
                ChannelProtectionConfiguration::create('payments', 'refunds'),
                $this->channel(),
            ],
            enabledModules: [ModulePackageList::DATA_PROTECTION_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }

    private function channel(): SimpleMessageChannelBuilder
    {
        return SimpleMessageChannelBuilder::createQueueChannel('payments', conversionMediaType: MediaType::APPLICATION_JSON);
    }

    private function payments(): object
    {
        return new class () {
            public array $charged = [];

            #[Asynchronous('payments')]
            #[CommandHandler(endpointId: 'chargeCard')]
            public function charge(ChargeCard $command): void
            {
                $this->charged[] = $command;
            }

            #[Asynchronous('payments')]
            #[CommandHandler('payment.charge', endpointId: 'chargeCardByRoutingKey')]
            public function chargeByRoutingKey(ChargeCard $command): void
            {
                $this->charged[] = $command;
            }
        };
    }

    /**
     * @return string[]
     */
    private function payloadsSeenWithoutKeysOn(SimpleMessageChannelBuilder $channel): array
    {
        $applicationWithoutKeys = new class () {
            public array $payloads = [];

            #[Asynchronous('payments')]
            #[CommandHandler('seen.chargeCard', endpointId: 'chargeCard')]
            public function see(string $payload): void
            {
                $this->payloads[] = $payload;
            }
        };
        EcotoneLite::bootstrapFlowTesting([], [$applicationWithoutKeys], [$channel], enabledModules: [])
            ->run('payments', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        return $applicationWithoutKeys->payloads;
    }

    private function bootstrap(object $payments, SimpleMessageChannelBuilder $channel, DataProtectionConfiguration ...$dataProtection): FlowTestSupport
    {
        return EcotoneLite::bootstrapFlowTesting(
            [ChargeCard::class],
            [$payments],
            [...$dataProtection, $channel, JMSConverterConfiguration::createWithDefaults()],
            enabledModules: [ModulePackageList::DATA_PROTECTION_PACKAGE, ModulePackageList::JMS_CONVERTER_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }
}

final class ChargeCard
{
    public function __construct(public string $paymentId, #[Sensitive] public string $cardNumber)
    {
    }
}

#[WithEncryptionKey('refunds')]
final class RefundCard
{
    public function __construct(public string $paymentId, #[Sensitive] public string $cardNumber)
    {
    }
}
