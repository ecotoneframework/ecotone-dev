<?php

declare(strict_types=1);

namespace Test\Ecotone\DataProtection\Integration;

use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\DataProtection\ChannelProtectionConfiguration;
use Ecotone\Api\DataProtection\DataProtectionConfiguration;
use Ecotone\Api\DataProtection\DataSubjectId;
use Ecotone\Api\DataProtection\DataSubjects;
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
final class SensitiveFieldsOfHeldObjectsTest extends TestCase
{
    public function test_the_sensitive_fields_of_an_object_held_by_a_message_without_any_marker_are_encrypted(): void
    {
        $travel = $this->travel();
        $ecotone = $this->bootstrap($travel, $channel = $this->channel(MediaType::APPLICATION_JSON));

        $ecotone->sendCommand($sent = new BookTrip(tripId: 'trip-1', traveller: new Traveller(passport: 'AB1234567', country: 'PL')));
        $ecotone->run('travel', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $ecotone->sendCommand($sent);
        $seenWithoutKeys = $this->payloadsSeenWithoutKeysOn($channel);

        self::assertEquals([$sent], $travel->handled);
        self::assertSame('PL', json_decode($seenWithoutKeys[0], true)['traveller']['country']);
        self::assertSame([], preg_grep('/AB1234567/', $seenWithoutKeys));
    }

    public function test_an_object_with_its_own_data_subject_held_by_another_message_is_forgotten_with_that_subject(): void
    {
        $travel = $this->travel();
        $ecotone = $this->bootstrap($travel, $this->channel(MediaType::APPLICATION_JSON));

        $ecotone->sendCommand(new OpenAccount(accountId: 'account-1', owner: new Owner(ownerId: 'owner-7', name: 'Anna')));
        $ecotone->sendCommand($other = new OpenAccount(accountId: 'account-2', owner: new Owner(ownerId: 'owner-8', name: 'Ben')));
        $ecotone->getGateway(DataSubjects::class)->forget('owner-7');
        $ecotone->run('travel', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertEquals([new OpenAccount(accountId: 'account-1', owner: new Owner(ownerId: 'owner-7', name: 'forgotten')), $other], $travel->handled);
    }

    public function test_a_message_holding_an_object_with_a_data_subject_is_refused_when_serialized_by_php_as_the_subject_could_not_be_forgotten(): void
    {
        $ecotone = $this->bootstrap($this->travel(), $this->channel(MediaType::APPLICATION_X_PHP_SERIALIZED));

        $this->expectExceptionMessage(OpenAccount::class . ' holds a #[DataSubjectId], its own or of a nested object, and was serialized as application/x-php-serialized, a format without fields, so its sensitive fields cannot be encrypted with the key of their data subject. Serialize it as JSON or XML: install ecotone/jms-converter, or register a #[Converter] for it, and send it through a channel whose media type is application/json.');

        $ecotone->sendCommand(new OpenAccount(accountId: 'account-1', owner: new Owner(ownerId: 'owner-7', name: 'Anna')));
    }

    public function test_a_data_subject_without_an_id_is_refused_when_its_message_is_sent(): void
    {
        $ecotone = $this->bootstrap($this->travel(), $this->channel(MediaType::APPLICATION_JSON));

        $this->expectExceptionMessage(Owner::class . ' was serialized without a value in `ownerId`, the field of its #[DataSubjectId], so there is no data subject whose key could encrypt its sensitive fields. Give every ' . Owner::class . ' a data subject id that serializes to a string or a number.');

        $ecotone->sendCommand(new OpenAccount(accountId: 'account-1', owner: new Owner(ownerId: '', name: 'Anna')));
    }

    public function test_a_collection_of_objects_with_sensitive_fields_is_refused_in_xml_naming_json_and_the_marker_as_the_ways_out(): void
    {
        $ecotone = $this->bootstrap($this->travel(), $this->channel(MediaType::APPLICATION_XML));

        $this->expectExceptionMessage(ShipBasket::class . ' was serialized as XML, and ' . ShipBasket::class . '::$parcels holds a collection of objects with sensitive fields, which cannot be found in XML to be encrypted. Serialize ' . ShipBasket::class . ' as JSON, through a channel whose media type is application/json, or mark ' . ShipBasket::class . '::$parcels with #[Sensitive] to encrypt the collection as a whole.');

        $ecotone->sendCommand(new ShipBasket(basketId: 'basket-1', parcels: [new Parcel(recipient: 'Anna')]));
    }

    public function test_an_empty_collection_of_objects_with_sensitive_fields_is_handled_as_sent(): void
    {
        $travel = $this->travel();
        $ecotone = $this->bootstrap($travel, $this->channel(MediaType::APPLICATION_JSON));

        $ecotone->sendCommand($sent = new ShipBasket(basketId: 'basket-1', parcels: []));
        $ecotone->run('travel', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertEquals([$sent], $travel->handled);
    }

    public function test_a_sensitive_xml_field_holding_markup_characters_is_handled_as_sent(): void
    {
        $travel = $this->travel();
        $ecotone = $this->bootstrap($travel, $this->channel(MediaType::APPLICATION_XML));

        $ecotone->sendCommand($sent = new BookTrip(tripId: 'trip-1', traveller: new Traveller(passport: 'Tom & <Jerry>', country: 'PL')));
        $ecotone->run('travel', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertEquals([$sent], $travel->handled);
    }

    public function test_a_sensitive_value_that_looks_like_an_encrypted_one_is_encrypted_and_handled_as_sent(): void
    {
        $travel = $this->travel();
        $ecotone = $this->bootstrap($travel, $channel = $this->channel(MediaType::APPLICATION_JSON));

        $ecotone->sendCommand($sent = new BookTrip(tripId: 'trip-1', traveller: new Traveller(passport: 'ecotone:enc:v1:typed-by-a-user', country: 'PL')));
        $ecotone->run('travel', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $ecotone->sendCommand($sent);

        self::assertEquals([$sent], $travel->handled);
        self::assertSame([], preg_grep('/typed-by-a-user/', $this->payloadsSeenWithoutKeysOn($channel)));
    }

    public function test_a_command_sent_as_an_array_by_routing_key_is_unreadable_without_the_key_once_its_channel_is_protected(): void
    {
        $travel = $this->travel();
        $ecotone = $this->bootstrap($travel, $channel = $this->channel(MediaType::APPLICATION_JSON), ChannelProtectionConfiguration::create('travel'));

        $ecotone->sendCommandWithRouting('trip.book', $sent = ['tripId' => 'trip-1', 'traveller' => ['passport' => 'AB1234567', 'country' => 'PL']]);
        $ecotone->run('travel', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $ecotone->sendCommandWithRouting('trip.book', $sent);

        self::assertEquals([new BookTrip(tripId: 'trip-1', traveller: new Traveller(passport: 'AB1234567', country: 'PL'))], $travel->handled);
        self::assertSame([], preg_grep('/AB1234567|trip-1/', $this->payloadsSeenWithoutKeysOn($channel)));
    }

    private function channel(string $mediaType): SimpleMessageChannelBuilder
    {
        return SimpleMessageChannelBuilder::createQueueChannel('travel', conversionMediaType: $mediaType);
    }

    private function payloadsSeenWithoutKeysOn(SimpleMessageChannelBuilder $channel): array
    {
        $applicationWithoutKeys = new class () {
            public array $payloads = [];

            #[Asynchronous('travel')]
            #[CommandHandler('seen.bookTrip', endpointId: 'bookTrip')]
            public function seeBookTrip(string $payload): void
            {
                $this->payloads[] = $payload;
            }

            #[Asynchronous('travel')]
            #[CommandHandler('seen.bookTripByRoutingKey', endpointId: 'bookTripByRoutingKey')]
            public function seeBookTripByRoutingKey(string $payload): void
            {
                $this->payloads[] = $payload;
            }
        };
        EcotoneLite::bootstrapFlowTesting([], [$applicationWithoutKeys], [$channel], enabledModules: [])
            ->run('travel', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        return $applicationWithoutKeys->payloads;
    }

    private function travel(): object
    {
        return new class () {
            public array $handled = [];

            #[Asynchronous('travel')]
            #[CommandHandler(endpointId: 'bookTrip')]
            public function book(BookTrip $command): void
            {
                $this->handled[] = $command;
            }

            #[Asynchronous('travel')]
            #[CommandHandler('trip.book', endpointId: 'bookTripByRoutingKey')]
            public function bookByRoutingKey(BookTrip $command): void
            {
                $this->handled[] = $command;
            }

            #[Asynchronous('travel')]
            #[CommandHandler(endpointId: 'openAccount')]
            public function open(OpenAccount $command): void
            {
                $this->handled[] = $command;
            }

            #[Asynchronous('travel')]
            #[CommandHandler(endpointId: 'shipBasket')]
            public function ship(ShipBasket $command): void
            {
                $this->handled[] = $command;
            }
        };
    }

    private function bootstrap(object $travel, SimpleMessageChannelBuilder $channel, object ...$dataProtection): FlowTestSupport
    {
        return EcotoneLite::bootstrapFlowTesting(
            [],
            [$travel],
            [DataProtectionConfiguration::create('primary', Key::createNewRandomKey()), $channel, JMSConverterConfiguration::createWithDefaults(), ...$dataProtection],
            enabledModules: [ModulePackageList::DATA_PROTECTION_PACKAGE, ModulePackageList::JMS_CONVERTER_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }
}

final class BookTrip
{
    public function __construct(public string $tripId, public Traveller $traveller)
    {
    }
}

final class Traveller
{
    public function __construct(#[Sensitive] public string $passport, public string $country)
    {
    }
}

final class OpenAccount
{
    public function __construct(public string $accountId, public Owner $owner)
    {
    }
}

final class Owner
{
    public function __construct(#[DataSubjectId] public string $ownerId, #[Sensitive(replacement: 'forgotten')] public string $name)
    {
    }
}

final class ShipBasket
{
    /**
     * @param Parcel[] $parcels
     */
    public function __construct(
        public string $basketId,
        /** @var Parcel[] */
        public array $parcels,
    ) {
    }
}

final class Parcel
{
    public function __construct(#[Sensitive] public string $recipient)
    {
    }
}
