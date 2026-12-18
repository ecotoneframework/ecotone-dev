<?php

declare(strict_types=1);

namespace Test\Ecotone\DataProtection\Integration;

use ArrayIterator;
use ArrayObject;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Converter;
use Ecotone\Api\Attribute\EventHandler;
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
use IteratorAggregate;
use PHPUnit\Framework\Attributes\DataProvider;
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

    public function test_the_sensitive_fields_held_by_a_class_that_holds_itself_are_encrypted_at_every_depth(): void
    {
        $travel = $this->travel();
        $ecotone = $this->bootstrap($travel, $channel = $this->channel(MediaType::APPLICATION_JSON));
        $sent = new Stopover(city: 'Berlin', next: new Stopover(city: 'Paris', next: null, guide: new Traveller(passport: 'CD7654321', country: 'FR')), guide: new Traveller(passport: 'AB1234567', country: 'DE'));

        $ecotone->sendCommand($sent);
        $ecotone->run('travel', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $ecotone->sendCommand($sent);

        self::assertEquals([$sent], $travel->handled);
        self::assertSame([], preg_grep('/AB1234567|CD7654321/', $this->payloadsSeenWithoutKeysOn($channel)));
    }

    public function test_the_sensitive_fields_held_by_two_classes_that_hold_each_other_are_encrypted_and_forgotten_with_their_subject(): void
    {
        $travel = $this->travel();
        $ecotone = $this->bootstrap($travel, $channel = $this->channel(MediaType::APPLICATION_JSON));
        $sent = new Itinerary(leg: new Leg(itinerary: new Itinerary(leg: null, owner: new Owner(ownerId: 'owner-7', name: 'Anna Nowak'))), owner: new Owner(ownerId: 'owner-8', name: 'Ben Kowalski'));

        $ecotone->sendCommand($sent);
        $ecotone->sendCommand($sent);
        $seenWithoutKeys = $this->payloadsSeenWithoutKeysOn($channel, limit: 1);
        $ecotone->getGateway(DataSubjects::class)->forget('owner-7');
        $ecotone->run('travel', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertSame([], preg_grep('/Anna Nowak|Ben Kowalski/', $seenWithoutKeys));
        self::assertEquals(
            [new Itinerary(leg: new Leg(itinerary: new Itinerary(leg: null, owner: new Owner(ownerId: 'owner-7', name: 'forgotten'))), owner: new Owner(ownerId: 'owner-8', name: 'Ben Kowalski'))],
            $travel->handled,
        );
    }

    public function test_a_property_typed_as_a_union_holding_a_class_with_sensitive_fields_is_refused_at_bootstrap(): void
    {
        $this->expectExceptionMessage(HireGuide::class . '::$guide is typed ' . LocalGuide::class . '|' . Traveller::class . ', and ' . Traveller::class . ' has sensitive fields, which cannot be found in the serialized message, as it does not say which class of the union it holds. Mark ' . HireGuide::class . '::$guide with #[Sensitive] to encrypt it as a whole, or type the property with a single class.');

        $this->bootstrapHandling(new class () {
            #[CommandHandler]
            public function hire(HireGuide $command): void
            {
            }
        });
    }

    public function test_the_sensitive_fields_of_objects_in_a_collection_with_keys_are_encrypted(): void
    {
        $travel = $this->travel();
        $ecotone = $this->bootstrap($travel, $channel = $this->channel(MediaType::APPLICATION_JSON));
        $sent = new SeatPlan(
            planId: 'plan-1',
            bySeat: ['12A' => new Traveller(passport: 'AB1234567', country: 'PL'), '12B' => new Traveller(passport: 'CD7654321', country: 'FR')],
            byRow: [12 => new Traveller(passport: 'EF1122334', country: 'DE')],
        );

        $ecotone->sendCommand($sent);
        $ecotone->run('travel', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $ecotone->sendCommand($sent);

        self::assertEquals([$sent], $travel->handled);
        self::assertSame([], preg_grep('/AB1234567|CD7654321|EF1122334/', $this->payloadsSeenWithoutKeysOn($channel)));
    }

    public function test_the_sensitive_fields_of_objects_in_a_list_typed_on_the_property_or_on_the_constructor_are_encrypted(): void
    {
        $travel = $this->travel();
        $ecotone = $this->bootstrap($travel, $channel = $this->channel(MediaType::APPLICATION_JSON));
        $sent = new Roster(
            rosterId: 'roster-1',
            crew: [new Traveller(passport: 'AB1234567', country: 'PL')],
            guests: [new Traveller(passport: 'CD7654321', country: 'FR')],
            staff: [new Traveller(passport: 'EF1122334', country: 'DE')],
        );

        $ecotone->sendCommand($sent);
        $ecotone->run('travel', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $ecotone->sendCommand($sent);

        self::assertEquals([$sent], $travel->handled);
        self::assertSame([], preg_grep('/AB1234567|CD7654321|EF1122334/', $this->payloadsSeenWithoutKeysOn($channel)));
    }

    public function test_the_sensitive_fields_of_objects_in_a_collection_class_are_encrypted_however_its_elements_are_documented(): void
    {
        $travel = $this->travel();
        $ecotone = $this->bootstrap($travel, $channel = $this->channel(MediaType::APPLICATION_JSON));
        $sent = new Convoy(
            convoyId: 'convoy-1',
            drivers: new ArrayObject([new Traveller(passport: 'AB1234567', country: 'PL')]),
            guards: [new Traveller(passport: 'CD7654321', country: 'FR')],
            scouts: new ArrayObject([new Traveller(passport: 'EF1122334', country: 'DE')]),
            medics: new ArrayObject([new Traveller(passport: 'GH5566778', country: 'IT')]),
            cooks: new ArrayObject([new Traveller(passport: 'IJ9900112', country: 'ES')]),
            pilots: new ArrayObject([new Traveller(passport: 'KL3344556', country: 'NL')]),
        );

        $ecotone->sendCommand($sent);
        $ecotone->run('travel', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $ecotone->sendCommand($sent);
        $seenWithoutKeys = $this->payloadsSeenWithoutKeysOn($channel);

        self::assertEquals([$sent], $travel->handled);
        self::assertSame('PL', json_decode($seenWithoutKeys[0], true)['drivers'][0]['country']);
        self::assertSame([], preg_grep('/AB1234567|CD7654321|EF1122334|GH5566778|IJ9900112|KL3344556/', $seenWithoutKeys));
    }

    public function test_the_sensitive_fields_of_an_object_documented_with_type_arguments_on_the_constructor_are_encrypted(): void
    {
        $travel = $this->travel();
        $ecotone = $this->bootstrap($travel, $channel = $this->channel(MediaType::APPLICATION_JSON));

        $ecotone->sendCommand($sent = new CheckBaggage(tripId: 'trip-1', owner: new Traveller(passport: 'AB1234567', country: 'PL')));
        $ecotone->run('travel', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $ecotone->sendCommand($sent);

        self::assertEquals([$sent], $travel->handled);
        self::assertSame([], preg_grep('/AB1234567/', $this->payloadsSeenWithoutKeysOn($channel)));
    }

    public function test_the_sensitive_fields_of_an_object_in_a_property_that_may_also_hold_a_scalar_are_encrypted(): void
    {
        $travel = $this->travel();
        $ecotone = $this->bootstrap($travel, $channel = $this->channel(MediaType::APPLICATION_JSON));

        $ecotone->sendCommand(new AssignEscort(tripId: 'trip-1', escort: new Traveller(passport: 'AB1234567', country: 'PL')));
        $seenWithoutKeys = $this->payloadsSeenWithoutKeysOn($channel);
        $ecotone->sendCommand($withAScalar = new AssignEscort(tripId: 'trip-2', escort: 'none'));
        $ecotone->run('travel', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertSame('PL', json_decode($seenWithoutKeys[0], true)['escort']['country']);
        self::assertSame([], preg_grep('/AB1234567/', $seenWithoutKeys));
        self::assertEquals([$withAScalar], $travel->handled);
    }

    public function test_a_collection_of_collections_of_a_class_with_sensitive_fields_is_refused_at_bootstrap(): void
    {
        $this->expectExceptionMessage(' a collection of collections of ' . Traveller::class . ', whose sensitive fields are encrypted one collection deep only. Mark ' . GroupTravellers::class . '::$byCountry with #[Sensitive] to encrypt it as a whole, or type the property as one collection of ' . Traveller::class . '.');

        $this->bootstrapHandling(new class () {
            #[CommandHandler]
            public function group(GroupTravellers $command): void
            {
            }
        });
    }

    public function test_a_sensitive_property_holding_an_object_with_a_data_subject_of_its_own_is_refused_as_the_subject_could_not_be_forgotten(): void
    {
        $this->expectExceptionMessage(ShareAccount::class . '::$owner is encrypted as a whole with the key of ' . ShareAccount::class . ', by #[Sensitive] on the property or on its class, and it can hold ' . Owner::class . ', which has a data subject of its own: forgetting that data subject would leave it readable. Leave ' . ShareAccount::class . '::$owner without #[Sensitive] and type it with ' . Owner::class . ', so its sensitive fields are encrypted with the key of its data subject, or move #[DataSubjectId] to ' . ShareAccount::class . '.');

        $this->bootstrapHandling(new class () {
            #[CommandHandler]
            public function share(ShareAccount $command): void
            {
            }
        });
    }

    public function test_a_union_holding_a_class_with_a_data_subject_is_refused_without_offering_to_encrypt_it_as_a_whole(): void
    {
        $this->expectExceptionMessage(' has sensitive fields, which cannot be found in the serialized message, as it does not say which class of the union it holds. Type the property with a single class.');

        $this->bootstrapHandling(new class () {
            #[CommandHandler]
            public function transfer(TransferAccount $command): void
            {
            }
        });
    }

    public function test_a_union_of_two_classes_with_sensitive_fields_one_of_them_a_data_subject_is_refused_without_offering_to_encrypt_it_as_a_whole(): void
    {
        $this->expectExceptionMessage(' has sensitive fields, which cannot be found in the serialized message, as it does not say which class of the union it holds. Type the property with a single class.');

        $this->bootstrapHandling(new class () {
            #[CommandHandler]
            public function entrust(EntrustAccount $command): void
            {
            }
        });
    }

    public function test_a_property_typed_by_an_interface_of_a_class_with_a_data_subject_is_refused_without_offering_to_encrypt_it_as_a_whole(): void
    {
        $this->expectExceptionMessage(InsureAccount::class . '::$holder is typed ' . AccountHolder::class . ', and ' . InsuredPerson::class . ', which has sensitive fields, is one of the classes it can hold. Those fields cannot be found in the serialized message, as it does not say which class the property holds. Type the property with ' . InsuredPerson::class . '.');

        $this->bootstrapHandling(new class () {
            #[CommandHandler]
            public function insure(InsureAccount $command): void
            {
            }
        }, [InsuredPerson::class]);
    }

    public function test_a_collection_of_collections_of_a_class_with_a_data_subject_is_refused_without_offering_to_encrypt_it_as_a_whole(): void
    {
        $this->expectExceptionMessage(' a collection of collections of ' . Owner::class . ', whose sensitive fields are encrypted one collection deep only. Type the property as one collection of ' . Owner::class . '.');

        $this->bootstrapHandling(new class () {
            #[CommandHandler]
            public function group(GroupOwners $command): void
            {
            }
        });
    }

    public function test_a_collection_holding_collections_or_nothing_of_a_class_with_sensitive_fields_is_refused_at_bootstrap(): void
    {
        $this->expectExceptionMessage(' a collection of collections of ' . Traveller::class . ', whose sensitive fields are encrypted one collection deep only. Mark ' . ShiftTravellers::class . '::$byShift with #[Sensitive] to encrypt it as a whole, or type the property as one collection of ' . Traveller::class . '.');

        $this->bootstrapHandling(new class () {
            #[CommandHandler]
            public function shift(ShiftTravellers $command): void
            {
            }
        });
    }

    public function test_the_sensitive_fields_of_a_collection_class_documented_with_type_arguments_are_encrypted(): void
    {
        $travel = $this->travel();
        $ecotone = $this->bootstrap($travel, $channel = $this->channel(MediaType::APPLICATION_JSON));

        $ecotone->sendCommand($sent = new InviteGuests(partyId: 'party-1', guests: new Guests(host: 'Anna Nowak', names: ['Ben'])));
        $ecotone->run('travel', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $ecotone->sendCommand($sent);
        $seenWithoutKeys = $this->payloadsSeenWithoutKeysOn($channel);

        self::assertEquals([$sent], $travel->handled);
        self::assertSame(['Ben'], json_decode($seenWithoutKeys[0], true)['guests']['names']);
        self::assertSame([], preg_grep('/Anna Nowak/', $seenWithoutKeys));
    }

    public static function collectionsOfACollectionClass(): iterable
    {
        yield 'a list of them' => [new SeatGuestsByTable(partyId: 'party-1', tables: [new Guests(host: 'Anna Nowak', names: ['Ben'])])];
        yield 'a map of them or nothing' => [new SeatGuestsByRoom(partyId: 'party-1', rooms: ['blue' => new Guests(host: 'Anna Nowak', names: ['Ben']), 'red' => null])];
    }

    #[DataProvider('collectionsOfACollectionClass')]
    public function test_the_sensitive_fields_of_a_collection_class_held_in_a_collection_are_encrypted(SeatGuestsByTable|SeatGuestsByRoom $sent): void
    {
        $travel = $this->travel();
        $ecotone = $this->bootstrap($travel, $channel = $this->channel(MediaType::APPLICATION_JSON));

        $ecotone->sendCommand($sent);
        $ecotone->run('travel', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $ecotone->sendCommand($sent);

        self::assertEquals([$sent], $travel->handled);
        self::assertSame([], preg_grep('/Anna Nowak/', $this->payloadsSeenWithoutKeysOn($channel)));
    }

    public static function handlersOfMessagesHoldingADataSubjectOrAnArray(): iterable
    {
        yield 'the object or an array' => [NameOwner::class, new class () {
            #[CommandHandler]
            public function name(NameOwner $command): void
            {
            }
        }];
        yield 'the object or an iterable' => [NameOwnerOrMany::class, new class () {
            #[CommandHandler]
            public function name(NameOwnerOrMany $command): void
            {
            }
        }];
        yield 'a collection of the object or an array' => [NameOwners::class, new class () {
            #[CommandHandler]
            public function name(NameOwners $command): void
            {
            }
        }];
    }

    #[DataProvider('handlersOfMessagesHoldingADataSubjectOrAnArray')]
    public function test_a_property_holding_a_data_subject_or_an_array_is_refused_at_bootstrap(string $messageClass, object $handler): void
    {
        $this->expectExceptionMessage($messageClass . '::$owner is typed ');
        $this->expectExceptionMessage(', and ' . Owner::class . ' has a data subject. A message holding an array there cannot be told from that object once serialized, and would be refused for having no data subject id. Type the property with ' . Owner::class . ' alone.');

        $this->bootstrapHandling($handler);
    }

    public function test_a_union_of_a_collection_class_with_sensitive_fields_and_another_class_is_refused_at_bootstrap(): void
    {
        $this->expectExceptionMessage(' and ' . Guests::class . ' has sensitive fields, which cannot be found in the serialized message, as it does not say which class of the union it holds. Mark ' . InviteGuestsOrAGuide::class . '::$invited with #[Sensitive] to encrypt it as a whole, or type the property with a single class.');

        $this->bootstrapHandling(new class () {
            #[CommandHandler]
            public function invite(InviteGuestsOrAGuide $command): void
            {
            }
        });
    }

    public function test_a_union_of_two_collection_classes_with_sensitive_fields_is_refused_at_bootstrap(): void
    {
        $this->expectExceptionMessage(' has sensitive fields, which cannot be found in the serialized message, as it does not say which class of the union it holds. Mark ' . InviteGuestsOrHosts::class . '::$invited with #[Sensitive] to encrypt it as a whole, or type the property with a single class.');

        $this->bootstrapHandling(new class () {
            #[CommandHandler]
            public function invite(InviteGuestsOrHosts $command): void
            {
            }
        });
    }

    public function test_a_collection_class_with_sensitive_fields_whose_elements_have_them_too_is_refused_at_bootstrap(): void
    {
        $this->expectExceptionMessage(InviteTravellers::class . '::$guests is typed ' . Guests::class . '<int,' . Traveller::class . '>, and both the collection ' . Guests::class . ' and its elements ' . Traveller::class . ' have sensitive fields, which cannot be told apart in the serialized message. Mark ' . InviteTravellers::class . '::$guests with #[Sensitive] to encrypt it as a whole, or type the property so that only one of the two has sensitive fields.');

        $this->bootstrapHandling(new class () {
            #[CommandHandler]
            public function invite(InviteTravellers $command): void
            {
            }
        });
    }

    public function test_a_collection_of_collections_written_with_repeated_brackets_is_refused_at_bootstrap(): void
    {
        $this->expectExceptionMessage(' a collection of collections of ' . Traveller::class . ', whose sensitive fields are encrypted one collection deep only. Mark ' . SeatTravellers::class . '::$rows with #[Sensitive] to encrypt it as a whole, or type the property as one collection of ' . Traveller::class . '.');

        $this->bootstrapHandling(new class () {
            #[CommandHandler]
            public function seat(SeatTravellers $command): void
            {
            }
        });
    }

    public function test_a_collection_of_objects_with_a_data_subject_is_refused_in_xml_naming_json_only(): void
    {
        $ecotone = $this->bootstrap($this->travel(), $this->channel(MediaType::APPLICATION_XML));

        $this->expectExceptionMessage(FoundClub::class . ' was serialized as XML, and ' . FoundClub::class . '::$owners holds a collection of objects with sensitive fields, which cannot be found in XML to be encrypted. Serialize ' . FoundClub::class . ' as JSON, through a channel whose media type is application/json.');

        $ecotone->sendCommand(new FoundClub(clubId: 'club-1', owners: [new Owner(ownerId: 'owner-7', name: 'Anna')]));
    }

    public function test_a_property_typed_as_a_union_of_collections_holding_a_class_with_sensitive_fields_is_refused_at_bootstrap(): void
    {
        $this->expectExceptionMessage(' has sensitive fields, which cannot be found in the serialized message, as it does not say which class of the union it holds. Mark ' . HireGuides::class . '::$guides with #[Sensitive] to encrypt it as a whole, or type the property with a single class.');

        $this->bootstrapHandling(new class () {
            #[CommandHandler]
            public function hire(HireGuides $command): void
            {
            }
        });
    }

    public function test_a_property_typed_by_an_interface_of_a_class_with_sensitive_fields_is_refused_at_bootstrap(): void
    {
        $this->expectExceptionMessage(PayForTrip::class . '::$payment is typed ' . PaymentMethod::class . ', and ' . CardPayment::class . ', which has sensitive fields, is one of the classes it can hold. Those fields cannot be found in the serialized message, as it does not say which class the property holds. Mark ' . PayForTrip::class . '::$payment with #[Sensitive] to encrypt it as a whole, or type the property with ' . CardPayment::class . '.');

        $this->bootstrapHandling(new class () {
            #[CommandHandler]
            public function pay(PayForTrip $command): void
            {
            }
        }, [CardPayment::class]);
    }

    public function test_a_property_typed_by_a_parent_of_a_class_with_sensitive_fields_is_refused_at_bootstrap(): void
    {
        $this->expectExceptionMessage(RefundTrip::class . '::$payment is typed ' . Payment::class . ', and ' . WirePayment::class . ', which has sensitive fields, is one of the classes it can hold. Those fields cannot be found in the serialized message, as it does not say which class the property holds. Mark ' . RefundTrip::class . '::$payment with #[Sensitive] to encrypt it as a whole, or type the property with ' . WirePayment::class . '.');

        $this->bootstrapHandling(new class () {
            #[CommandHandler]
            public function refund(RefundTrip $command): void
            {
            }
        }, [WirePayment::class]);
    }

    public function test_an_event_without_any_marker_holding_sensitive_fields_is_encrypted_for_its_event_handler(): void
    {
        $travel = $this->travel();
        $ecotone = $this->bootstrap($travel, $channel = $this->channel(MediaType::APPLICATION_JSON));

        $ecotone->publishEvent($published = new TripBooked(tripId: 'trip-1', traveller: new Traveller(passport: 'AB1234567', country: 'PL')));
        $ecotone->run('travel', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $ecotone->publishEvent($published);

        self::assertEquals([$published], $travel->handled);
        self::assertSame([], preg_grep('/AB1234567/', $this->payloadsSeenWithoutKeysOn($channel)));
    }

    public function test_a_message_whose_handler_names_only_its_interface_is_protected_by_marking_the_property_holding_the_object(): void
    {
        $travel = $this->travel();
        $ecotone = $this->bootstrap($travel, $channel = $this->channel(MediaType::APPLICATION_JSON), classes: [TripCancelled::class]);

        $ecotone->publishEvent($published = new TripCancelled(tripId: 'trip-1', traveller: new Traveller(passport: 'AB1234567', country: 'Republic of Poland')));
        $ecotone->run('travel', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $ecotone->publishEvent($published);

        self::assertEquals([$published], $travel->handled);
        self::assertSame([], preg_grep('/AB1234567|Republic of Poland/', $this->payloadsSeenWithoutKeysOn($channel)));
    }

    public static function xmlShapes(): iterable
    {
        yield 'nulls and an empty list' => [new TripNotes(note: null, tags: [], traveller: null, title: 'Alps')];
        yield 'a list of two' => [new TripNotes(note: 'bring boots', tags: ['hiking', 'snow'], traveller: new Traveller(passport: 'AB1234567', country: 'PL'), title: 'Alps')];
        yield 'a list of one' => [new TripNotes(note: 'bring boots', tags: ['hiking'], traveller: new Traveller(passport: 'AB1234567', country: 'PL'), title: 'Alps')];
    }

    #[DataProvider('xmlShapes')]
    public function test_a_message_without_any_marker_serialized_as_xml_is_handled_as_sent_with_its_nulls_and_lists(TripNotes $sent): void
    {
        $travel = $this->travel();
        $ecotone = $this->bootstrap($travel, $this->channel(MediaType::APPLICATION_XML));

        $ecotone->sendCommand($sent);
        $ecotone->run('travel', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertEquals([$sent], $travel->handled);
    }

    public function test_a_collection_marked_sensitive_as_a_whole_is_handled_as_sent_in_xml_and_unreadable_without_the_key(): void
    {
        $travel = $this->travel();
        $ecotone = $this->bootstrap($travel, $channel = $this->channel(MediaType::APPLICATION_XML));
        $sent = new GuestList(listId: 'list-1', guests: [new Parcel(recipient: 'Tom & <Jerry Mouse>'), new Parcel(recipient: 'Ben Kowalski')]);

        $ecotone->sendCommand($sent);
        $ecotone->run('travel', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $ecotone->sendCommand($sent);

        self::assertEquals([$sent], $travel->handled);
        self::assertSame([], preg_grep('/Jerry Mouse|Ben Kowalski/', $this->payloadsSeenWithoutKeysOn($channel)));
    }

    private function channel(string $mediaType): SimpleMessageChannelBuilder
    {
        return SimpleMessageChannelBuilder::createQueueChannel('travel', conversionMediaType: $mediaType);
    }

    private function payloadsSeenWithoutKeysOn(SimpleMessageChannelBuilder $channel, ?int $limit = null): array
    {
        $applicationWithoutKeys = new class () {
            public array $payloads = [];

            #[Asynchronous('travel')]
            #[CommandHandler('seen.bookTrip', endpointId: 'bookTrip')]
            #[CommandHandler('seen.bookTripByRoutingKey', endpointId: 'bookTripByRoutingKey')]
            #[CommandHandler('seen.planStopover', endpointId: 'planStopover')]
            #[CommandHandler('seen.planSeats', endpointId: 'planSeats')]
            #[CommandHandler('seen.seatByTable', endpointId: 'seatByTable')]
            #[CommandHandler('seen.seatByRoom', endpointId: 'seatByRoom')]
            #[CommandHandler('seen.inviteToParty', endpointId: 'inviteToParty')]
            #[CommandHandler('seen.checkBaggage', endpointId: 'checkBaggage')]
            #[CommandHandler('seen.planConvoy', endpointId: 'planConvoy')]
            #[CommandHandler('seen.planRoster', endpointId: 'planRoster')]
            #[CommandHandler('seen.assignEscort', endpointId: 'assignEscort')]
            #[CommandHandler('seen.planItinerary', endpointId: 'planItinerary')]
            #[CommandHandler('seen.inviteGuests', endpointId: 'inviteGuests')]
            #[CommandHandler('seen.whenTripBooked', endpointId: 'whenTripBooked')]
            #[CommandHandler('seen.whenTripChanged', endpointId: 'whenTripChanged')]
            public function see(string $payload): void
            {
                $this->payloads[] = $payload;
            }
        };
        EcotoneLite::bootstrapFlowTesting([], [$applicationWithoutKeys], [$channel], enabledModules: [])
            ->run('travel', $limit === null ? ExecutionPollingMetadata::createWithFinishWhenNoMessages() : ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: $limit));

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
            #[CommandHandler(endpointId: 'planSeats')]
            public function planSeats(SeatPlan $command): void
            {
                $this->handled[] = $command;
            }

            #[Asynchronous('travel')]
            #[CommandHandler(endpointId: 'planRoster')]
            public function planRoster(Roster $command): void
            {
                $this->handled[] = $command;
            }

            #[Asynchronous('travel')]
            #[CommandHandler(endpointId: 'assignEscort')]
            public function assignEscort(AssignEscort $command): void
            {
                $this->handled[] = $command;
            }

            #[Asynchronous('travel')]
            #[CommandHandler(endpointId: 'foundClub')]
            public function foundClub(FoundClub $command): void
            {
                $this->handled[] = $command;
            }

            #[Asynchronous('travel')]
            #[CommandHandler(endpointId: 'planConvoy')]
            public function planConvoy(Convoy $command): void
            {
                $this->handled[] = $command;
            }

            #[Converter]
            public function convoyToArray(Convoy $convoy): array
            {
                $travellers = static fn (iterable $travellers): array => array_map(static fn (Traveller $traveller): array => ['passport' => $traveller->passport, 'country' => $traveller->country], [...$travellers]);

                return ['convoyId' => $convoy->convoyId, 'drivers' => $travellers($convoy->drivers), 'guards' => $travellers($convoy->guards), 'scouts' => $travellers($convoy->scouts), 'medics' => $travellers($convoy->medics), 'cooks' => $travellers($convoy->cooks), 'pilots' => $travellers($convoy->pilots)];
            }

            #[Converter]
            public function convoyFromArray(array $convoy): Convoy
            {
                $travellers = static fn (array $travellers): array => array_map(static fn (array $traveller): Traveller => new Traveller(passport: $traveller['passport'], country: $traveller['country']), $travellers);

                return new Convoy(convoyId: $convoy['convoyId'], drivers: new ArrayObject($travellers($convoy['drivers'])), guards: $travellers($convoy['guards']), scouts: new ArrayObject($travellers($convoy['scouts'])), medics: new ArrayObject($travellers($convoy['medics'])), cooks: new ArrayObject($travellers($convoy['cooks'])), pilots: new ArrayObject($travellers($convoy['pilots'])));
            }

            #[Asynchronous('travel')]
            #[CommandHandler(endpointId: 'checkBaggage')]
            public function checkBaggage(CheckBaggage $command): void
            {
                $this->handled[] = $command;
            }

            #[Asynchronous('travel')]
            #[CommandHandler(endpointId: 'inviteToParty')]
            public function inviteToParty(InviteGuests $command): void
            {
                $this->handled[] = $command;
            }

            #[Converter]
            public function inviteGuestsToArray(InviteGuests $command): array
            {
                return ['partyId' => $command->partyId, 'guests' => ['host' => $command->guests->host, 'names' => $command->guests->names]];
            }

            #[Converter]
            public function inviteGuestsFromArray(array $command): InviteGuests
            {
                return new InviteGuests(partyId: $command['partyId'], guests: new Guests(host: $command['guests']['host'], names: $command['guests']['names']));
            }

            #[Asynchronous('travel')]
            #[CommandHandler(endpointId: 'seatByTable')]
            public function seatByTable(SeatGuestsByTable $command): void
            {
                $this->handled[] = $command;
            }

            #[Asynchronous('travel')]
            #[CommandHandler(endpointId: 'seatByRoom')]
            public function seatByRoom(SeatGuestsByRoom $command): void
            {
                $this->handled[] = $command;
            }

            #[Converter]
            public function seatGuestsByTableToArray(SeatGuestsByTable $command): array
            {
                return ['partyId' => $command->partyId, 'tables' => array_map($this->guestsToArray(...), $command->tables)];
            }

            #[Converter]
            public function seatGuestsByTableFromArray(array $command): SeatGuestsByTable
            {
                return new SeatGuestsByTable(partyId: $command['partyId'], tables: array_map($this->guestsFromArray(...), $command['tables']));
            }

            #[Converter]
            public function seatGuestsByRoomToArray(SeatGuestsByRoom $command): array
            {
                return ['partyId' => $command->partyId, 'rooms' => array_map($this->guestsToArray(...), $command->rooms)];
            }

            #[Converter]
            public function seatGuestsByRoomFromArray(array $command): SeatGuestsByRoom
            {
                return new SeatGuestsByRoom(partyId: $command['partyId'], rooms: array_map($this->guestsFromArray(...), $command['rooms']));
            }

            private function guestsToArray(?Guests $guests): ?array
            {
                return $guests === null ? null : ['host' => $guests->host, 'names' => $guests->names];
            }

            private function guestsFromArray(?array $guests): ?Guests
            {
                return $guests === null ? null : new Guests(host: $guests['host'], names: $guests['names']);
            }

            #[Asynchronous('travel')]
            #[CommandHandler(endpointId: 'planStopover')]
            public function planStopover(Stopover $command): void
            {
                $this->handled[] = $command;
            }

            #[Asynchronous('travel')]
            #[CommandHandler(endpointId: 'planItinerary')]
            public function planItinerary(Itinerary $command): void
            {
                $this->handled[] = $command;
            }

            #[Asynchronous('travel')]
            #[CommandHandler(endpointId: 'inviteGuests')]
            public function inviteGuests(GuestList $command): void
            {
                $this->handled[] = $command;
            }

            #[Asynchronous('travel')]
            #[CommandHandler(endpointId: 'noteTrip')]
            public function noteTrip(TripNotes $command): void
            {
                $this->handled[] = $command;
            }

            #[Asynchronous('travel')]
            #[EventHandler(endpointId: 'whenTripBooked')]
            public function whenTripBooked(TripBooked $event): void
            {
                $this->handled[] = $event;
            }

            #[Asynchronous('travel')]
            #[EventHandler(endpointId: 'whenTripChanged')]
            public function whenTripChanged(TripChange $event): void
            {
                $this->handled[] = $event;
            }

            #[Asynchronous('travel')]
            #[CommandHandler(endpointId: 'shipBasket')]
            public function ship(ShipBasket $command): void
            {
                $this->handled[] = $command;
            }
        };
    }

    private function bootstrapHandling(object $handler, array $classes = []): void
    {
        EcotoneLite::bootstrapFlowTesting(
            $classes,
            [$handler],
            [DataProtectionConfiguration::create('primary', Key::createNewRandomKey())],
            enabledModules: [ModulePackageList::DATA_PROTECTION_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }

    private function bootstrap(object $travel, SimpleMessageChannelBuilder $channel, ?ChannelProtectionConfiguration $channelProtection = null, array $classes = []): FlowTestSupport
    {
        return EcotoneLite::bootstrapFlowTesting(
            [$travel::class, ...$classes],
            [$travel],
            [DataProtectionConfiguration::create('primary', Key::createNewRandomKey()), $channel, JMSConverterConfiguration::createWithDefaults(), ...($channelProtection === null ? [] : [$channelProtection])],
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

final class Stopover
{
    public function __construct(public string $city, public ?Stopover $next, public ?Traveller $guide)
    {
    }
}

final class Itinerary
{
    public function __construct(public ?Leg $leg, public ?Owner $owner)
    {
    }
}

final class Leg
{
    public function __construct(public ?Itinerary $itinerary)
    {
    }
}

final class LocalGuide
{
    public function __construct(public string $city)
    {
    }
}

final class HireGuide
{
    public function __construct(public string $tripId, public Traveller|LocalGuide $guide)
    {
    }
}

final class TripBooked
{
    public function __construct(public string $tripId, public Traveller $traveller)
    {
    }
}

interface TripChange
{
}

final class TripCancelled implements TripChange
{
    public function __construct(public string $tripId, #[Sensitive] public Traveller $traveller)
    {
    }
}

final class TripNotes
{
    public function __construct(
        public ?string $note,
        /** @var string[] */
        public array $tags,
        public ?Traveller $traveller,
        public string $title,
    ) {
    }
}

final class GuestList
{
    public function __construct(
        public string $listId,
        /** @var Parcel[] */
        #[Sensitive]
        public array $guests,
    ) {
    }
}

final class SeatPlan
{
    public function __construct(
        public string $planId,
        /** @var array<string, Traveller> */
        public array $bySeat,
        /** @var array<int, Traveller> */
        public array $byRow,
    ) {
    }
}

final class HireGuides
{
    public function __construct(
        public string $tripId,
        /** @var Traveller[]|LocalGuide[] */
        public array $guides,
    ) {
    }
}

interface PaymentMethod
{
}

final class CardPayment implements PaymentMethod
{
    public function __construct(#[Sensitive] public string $cardNumber)
    {
    }
}

final class PayForTrip
{
    public function __construct(public string $tripId, public PaymentMethod $payment)
    {
    }
}

class Payment
{
    public function __construct(public int $amount)
    {
    }
}

final class WirePayment extends Payment
{
    public function __construct(int $amount, #[Sensitive] public string $iban)
    {
        parent::__construct($amount);
    }
}

final class RefundTrip
{
    public function __construct(public string $tripId, public Payment $payment)
    {
    }
}

final class Roster
{
    /**
     * @param Traveller[] $crew
     * @param list<Traveller> $guests the invited ones
     */
    public function __construct(
        public string $rosterId,
        public array $crew,
        public array $guests,
        /** @var list<Traveller> */
        public array $staff,
    ) {
    }
}

final class AssignEscort
{
    public function __construct(public string $tripId, public Traveller|string $escort)
    {
    }
}

final class GroupTravellers
{
    public function __construct(
        public string $tripId,
        /** @var array<string, array<int, Traveller>> */
        public array $byCountry,
    ) {
    }
}

final class ShareAccount
{
    public function __construct(public string $accountId, #[Sensitive] public Owner $owner)
    {
    }
}

final class TransferAccount
{
    public function __construct(public string $accountId, public Owner|LocalGuide $to)
    {
    }
}

final class FoundClub
{
    public function __construct(
        public string $clubId,
        /** @var Owner[] */
        public array $owners,
    ) {
    }
}

final class EntrustAccount
{
    public function __construct(public string $accountId, public Traveller|Owner $to)
    {
    }
}

interface AccountHolder
{
}

final class InsuredPerson implements AccountHolder
{
    public function __construct(#[DataSubjectId] public string $personId, #[Sensitive] public ?string $name)
    {
    }
}

final class InsureAccount
{
    public function __construct(public string $accountId, public AccountHolder $holder)
    {
    }
}

final class GroupOwners
{
    public function __construct(
        public string $accountId,
        /** @var array<string, Owner[]> */
        public array $byBranch,
    ) {
    }
}

final class SeatTravellers
{
    public function __construct(
        public string $tripId,
        /** @var Traveller[][] */
        public array $rows,
    ) {
    }
}

final class Convoy
{
    /**
     * @param ArrayObject<int, Traveller> $drivers
     * @param Traveller[]|string $guards
     * @param ArrayObject|Traveller[] $scouts
     */
    public function __construct(
        public string $convoyId,
        public ArrayObject $drivers,
        public array|string $guards,
        public ArrayObject $scouts,
        /** @var ArrayObject|Traveller[] */
        public ArrayObject $medics,
        /** @var Traveller[] the ones cooking */
        public ArrayObject $cooks,
        /** @var ArrayObject | Traveller[] */
        public ArrayObject $pilots,
    ) {
    }
}

final class CheckBaggage
{
    /**
     * @param Traveller<int> $owner
     */
    public function __construct(public string $tripId, public Traveller $owner)
    {
    }
}

final class ShiftTravellers
{
    public function __construct(
        public string $tripId,
        /** @var array<string, Traveller[]|null> */
        public array $byShift,
    ) {
    }
}

final class Guests implements IteratorAggregate
{
    public function __construct(#[Sensitive] public string $host, public array $names)
    {
    }

    public function getIterator(): ArrayIterator
    {
        return new ArrayIterator($this->names);
    }
}

final class InviteGuests
{
    /**
     * @param Guests<int, string> $guests
     */
    public function __construct(public string $partyId, public Guests $guests)
    {
    }
}

final class InviteTravellers
{
    /**
     * @param Guests<int, Traveller> $guests
     */
    public function __construct(public string $partyId, public Guests $guests)
    {
    }
}

final class SeatGuestsByTable
{
    /**
     * @param array<int, Guests<int, string>> $tables
     */
    public function __construct(public string $partyId, public array $tables)
    {
    }
}

final class SeatGuestsByRoom
{
    /**
     * @param array<string, Guests<int, string>|null> $rooms
     */
    public function __construct(public string $partyId, public array $rooms)
    {
    }
}

final class Hosts implements IteratorAggregate
{
    public function __construct(#[Sensitive] public string $owner, public array $names)
    {
    }

    public function getIterator(): ArrayIterator
    {
        return new ArrayIterator($this->names);
    }
}

final class InviteGuestsOrHosts
{
    /**
     * @param Guests<int, string>|Hosts<int, string> $invited
     */
    public function __construct(public string $partyId, public Guests|Hosts $invited)
    {
    }
}

final class InviteGuestsOrAGuide
{
    /**
     * @param Guests<int, string>|LocalGuide $invited
     */
    public function __construct(public string $partyId, public Guests|LocalGuide $invited)
    {
    }
}

final class NameOwner
{
    public function __construct(public string $accountId, public Owner|array $owner)
    {
    }
}

final class NameOwnerOrMany
{
    public function __construct(
        public string $accountId,
        /** @var Owner|iterable */
        public mixed $owner,
    ) {
    }
}

final class NameOwners
{
    public function __construct(
        public string $accountId,
        /** @var array<int, Owner|array> */
        public array $owner,
    ) {
    }
}
