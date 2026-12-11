<?php

declare(strict_types=1);

namespace Test\Ecotone\DataProtection\Integration;

use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\DataProtection\DataProtectionConfiguration;
use Ecotone\Api\DataProtection\Key;
use Ecotone\Api\DataProtection\Sensitive;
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
final class NestedAndCombinedSensitiveMarkersTest extends TestCase
{
    public function test_the_sensitive_fields_of_a_nested_object_are_encrypted_and_its_other_fields_stay_readable(): void
    {
        $orders = $this->orders();
        $channel = $this->channel();
        $ecotone = $this->bootstrap($orders, $channel);

        $ecotone->sendCommand($sent = new PlaceOrder(
            orderId: 'order-1',
            cardNumber: '4111-1111-1111-1111',
            billingAddress: new Address(street: 'Baker Street 221b', country: 'GB'),
            previousAddresses: [new Address(street: 'Montague Street 24', country: 'GB'), new Address(street: 'Rue de Rivoli 8', country: 'FR')],
            deliveryAddress: null,
        ));
        $ecotone->run('orders', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $ecotone->sendCommand($sent);
        $seenWithoutKeys = $this->payloadsSeenWithoutKeysOn($channel);

        self::assertSame([], preg_grep('/4111-1111-1111-1111|Baker Street|Montague Street|Rue de Rivoli/', $seenWithoutKeys));
        self::assertSame('order-1', json_decode($seenWithoutKeys[0], true)['orderId']);
        self::assertSame('GB', json_decode($seenWithoutKeys[0], true)['billingAddress']['country']);
        self::assertSame(['GB', 'FR'], array_column(json_decode($seenWithoutKeys[0], true)['previousAddresses'], 'country'));
        self::assertEquals([$sent], $orders->handled);
    }

    public function test_a_class_marked_sensitive_as_a_whole_may_also_mark_its_properties(): void
    {
        $orders = $this->orders();
        $channel = $this->channel();
        $ecotone = $this->bootstrap($orders, $channel);

        $ecotone->sendCommand($sent = new RegisterCard(holder: 'Sherlock Holmes', cardNumber: '4111-1111-1111-1111'));
        $ecotone->run('orders', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $ecotone->sendCommand($sent);

        self::assertEquals([$sent], $orders->handled);
        self::assertSame([], preg_grep('/Sherlock Holmes|4111-1111-1111-1111/', $this->payloadsSeenWithoutKeysOn($channel)));
    }

    private function channel(): SimpleMessageChannelBuilder
    {
        return SimpleMessageChannelBuilder::createQueueChannel('orders', conversionMediaType: MediaType::APPLICATION_JSON);
    }

    /**
     * @return string[]
     */
    private function payloadsSeenWithoutKeysOn(SimpleMessageChannelBuilder $channel): array
    {
        $applicationWithoutKeys = new class () {
            public array $payloads = [];

            #[Asynchronous('orders')]
            #[CommandHandler('seen.placeOrder', endpointId: 'placeOrder')]
            public function seePlaceOrder(string $payload): void
            {
                $this->payloads[] = $payload;
            }

            #[Asynchronous('orders')]
            #[CommandHandler('seen.registerCard', endpointId: 'registerCard')]
            public function seeRegisterCard(string $payload): void
            {
                $this->payloads[] = $payload;
            }
        };
        EcotoneLite::bootstrapFlowTesting([], [$applicationWithoutKeys], [$channel], enabledModules: [])
            ->run('orders', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        return $applicationWithoutKeys->payloads;
    }

    private function orders(): object
    {
        return new class () {
            public array $handled = [];

            #[Asynchronous('orders')]
            #[CommandHandler(endpointId: 'placeOrder')]
            public function place(PlaceOrder $command): void
            {
                $this->handled[] = $command;
            }

            #[Asynchronous('orders')]
            #[CommandHandler(endpointId: 'registerCard')]
            public function register(RegisterCard $command): void
            {
                $this->handled[] = $command;
            }
        };
    }

    private function bootstrap(object $orders, SimpleMessageChannelBuilder $channel): FlowTestSupport
    {
        return EcotoneLite::bootstrapFlowTesting(
            [PlaceOrder::class, Address::class, RegisterCard::class],
            [$orders],
            [
                DataProtectionConfiguration::create('primary', Key::createNewRandomKey()),
                $channel,
                JMSConverterConfiguration::createWithDefaults(),
            ],
            enabledModules: [ModulePackageList::DATA_PROTECTION_PACKAGE, ModulePackageList::JMS_CONVERTER_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }
}

final class PlaceOrder
{
    /**
     * @param Address[] $previousAddresses
     */
    public function __construct(
        public string $orderId,
        #[Sensitive] public string $cardNumber,
        public Address $billingAddress,
        /** @var Address[] */
        public array $previousAddresses,
        public ?Address $deliveryAddress,
    ) {
    }
}

final class Address
{
    public function __construct(#[Sensitive] public string $street, public string $country)
    {
    }
}

#[Sensitive]
final class RegisterCard
{
    public function __construct(public string $holder, #[Sensitive] public string $cardNumber)
    {
    }
}
