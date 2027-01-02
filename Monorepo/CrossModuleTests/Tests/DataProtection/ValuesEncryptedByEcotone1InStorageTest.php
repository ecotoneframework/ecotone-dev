<?php

declare(strict_types=1);

namespace Monorepo\CrossModuleTests\Tests\DataProtection;

use Doctrine\DBAL\Connection;
use Ecotone\Api\Attribute\Apply;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Converter;
use Ecotone\Api\Attribute\EventSourcingAggregate;
use Ecotone\Api\Attribute\Identifier;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\DataProtection\DataProtectionConfiguration;
use Ecotone\Api\DataProtection\Key;
use Ecotone\Api\DataProtection\Sensitive;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\Dbal\ExtensionObject\DbalBackedMessageChannelBuilder;
use Ecotone\Api\Dbal\ExtensionObject\DbalDeadLetterBuilder;
use Ecotone\Api\Dbal\Gateway\DeadLetterGateway;
use Ecotone\Api\EventSourcing\Event;
use Ecotone\Api\EventSourcing\EventStore;
use Ecotone\Api\EventSourcing\Stream;
use Ecotone\Api\EventSourcing\StreamConfiguration;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\InstantRetryConfiguration;
use Ecotone\Api\ExtensionObject\MediaType;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\PollingMetadata;
use Ecotone\Api\Gateway\DocumentStore;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Modelling\WithAggregateVersioning;
use Ecotone\Test\LicenceTesting;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * licence Apache-2.0
 * @internal
 */
final class ValuesEncryptedByEcotone1InStorageTest extends TestCase
{
    private const ECOTONE_1_KEY = 'def0000050557c9085f9e3fadc3a5a88a1ce6d38f32b2ad10d16c449b9337f8664272fcfdf07418b44bcb7fcc149bebdd926f569c52a326dc796e9e671217e799bee8318';
    private const CONVERTED_TIER = 'def5020091ef3d8708e3a704c0345b4ec4ddaf7ba6775c126db7da7f0193b2018c810b7d792fba8a49e7a0beebbcdaf9f6055f62d6fb4fc22db0a27f38d701789f57682e1a39c466a6e1e9a230f7bdf99799e45f94bf13af';
    private const LIST_OF_CONVERTED_TIERS = 'def5020053959b1fd6804bd8432abfba051d6e5d8c114ca2499f361c0a7c6b490d9a8b079fa0099efbaa8941ad017866ed9ede6569b88fbed9faf0e1bd6f93688982dd5a9591951b3d791db9324ad96a116532004a24dc0d56ed607af2bb77';
    private const HOLDER = 'def50200eeb0709bce58e3737b834e8a2136868a5f235fad6c51ad36b63b9e8dad518281dd6309de6e709a9492083e0e686334ca23e6bbb3ca29087ee5870cce1d21a116f8ab9519214454e249ca54826e79cb129ae1ecb03fbf330897af';
    private const ADDRESS = 'def5020078e2094ea6c1cf2fe323263ed17438b8a4f0264c1a4e8504e8bd6c545e86f23ae6571ae76b8e7e38b576b50ec3460a687ede8cba1e1bb202fc046fc6fca0d40029de5a30f22e93672a01857a884bd9099b853d12016e397b179c8b2ada1e99fd324a07375c89c115d27c62d2377da70e4d988e2286fcd1023a';
    private const LABELS = 'def502005dd7c9b60333f707f619270334dc0c99e10217057b4072ec8a71781431eac005fa898b2cbfa9c97f8bdea5967dd85e7218c94a9dd4b4e8875cab5a3ae47047af7bf7b83dc838a248cec053cba569c7429343417c24caaf3707352bdb4db8cfbec9';
    private const WHOLE_PROFILE = '{"customerId":"def5020005a5731db1ba74b55fc7bc6f34ca57dbfe51bfecad371eb8d0e39799a530bae2269087ef1ca85a410f71acbf05eac54c84c7e5e352972e3cfd2864b12841fae1cc2994ae839af9d2635cffbc2a58ebe0cb3e1a0bedd8cf2653a7","email":"def502000e21a647a94cbe487b00d54b69cc2c9b0e6056aaf5b11554f05f83f957d4a5f2b3f12c6a4028dd3659436c4b1882205497f5ce83065fbcb818ba890bce256c02ce5c9433dff87f4ccf4530bb905ccf0030b4379499c863bdcee56c1d048b6ef2","address":"def5020095306157770df524304deeea0f3e0476fcdd865f5d65f109ff32c8eaa0d7dc4c612a499d5e3bb7ed4fa57cc7e87a89eb86379cb2be32abc92d798d7c8728042b22237916e761ab1a951f6576c12cb2b978ba4eb253a9a208451fd071f8d37e553f430c583ad44927c6fd0a817a2728f09a744b05cf7fd9d627"}';
    private const CARD_NUMBER = 'def502002f6a9c28d04b1fd11359abb917a1b0a5223f1488d991182b7127addf9676f3448be3694682f09a6f650b46740ae5941190b6c9557edb623bd1c78a2351ff9611339402061716ae4e813876ef7e895ec79462daef0f26df759d62f4ed8161613b8616c8';

    public function test_an_aggregate_continues_from_an_event_whose_sensitive_fields_ecotone_1_encrypted(): void
    {
        $ecotone = $this->bootstrap();
        $cardId = 'card-' . bin2hex(random_bytes(8));
        $ecotone->getGateway(EventStore::class)->appendTo('cards_of_ecotone_1', [
            Event::createWithType(
                Ecotone1CardRegistered::class,
                ['cardId' => $cardId, 'holder' => self::HOLDER, 'address' => self::ADDRESS, 'labels' => self::LABELS],
                ['_aggregate_type' => Ecotone1Card::class, '_aggregate_id' => $cardId, '_aggregate_version' => 1],
            ),
        ]);

        $recordedByEcotone1 = $ecotone->sendQueryWithRouting('ecotone1Card.details', metadata: ['aggregate.id' => $cardId]);
        $ecotone->sendCommandWithRouting('ecotone1Card.relabel', ['platinum'], metadata: ['aggregate.id' => $cardId]);

        self::assertEquals(['Anna Nowak', new Ecotone1Address('Baker Street', 'London'), ['gold', 'travel']], $recordedByEcotone1);
        self::assertEquals(['Anna Nowak', new Ecotone1Address('Baker Street', 'London'), ['platinum']], $ecotone->sendQueryWithRouting('ecotone1Card.details', metadata: ['aggregate.id' => $cardId]));
    }

    public function test_an_aggregate_continues_from_an_event_whose_enums_ecotone_1_encrypted_as_their_converter_wrote_them(): void
    {
        $ecotone = $this->bootstrap();
        $membershipId = 'membership-' . bin2hex(random_bytes(8));
        $ecotone->getGateway(EventStore::class)->appendTo('memberships_of_ecotone_1', [
            Event::createWithType(
                LegacyMembershipStarted::class,
                ['membershipId' => $membershipId, 'tier' => self::CONVERTED_TIER, 'previousTiers' => self::LIST_OF_CONVERTED_TIERS],
                ['_aggregate_type' => LegacyMembership::class, '_aggregate_id' => $membershipId, '_aggregate_version' => 1],
            ),
        ]);

        $recordedByEcotone1 = $ecotone->sendQueryWithRouting('membership.tiers', metadata: ['aggregate.id' => $membershipId]);
        $ecotone->sendCommandWithRouting('membership.downgrade', metadata: ['aggregate.id' => $membershipId]);

        self::assertSame([LegacyTier::Gold, LegacyTier::Basic, LegacyTier::Gold], $recordedByEcotone1);
        self::assertSame([LegacyTier::Gold, LegacyTier::Basic], $ecotone->sendQueryWithRouting('membership.tiers', metadata: ['aggregate.id' => $membershipId]));
    }

    public function test_a_document_ecotone_1_stored_with_its_class_encrypted_as_a_whole_is_read_as_it_was_stored(): void
    {
        $ecotone = $this->bootstrap()->setupDatabaseTables();
        $customerId = 'customer-' . bin2hex(random_bytes(8));
        $this->connection()->insert('ecotone_document_store', [
            'collection' => 'profiles_of_ecotone_1',
            'document_id' => $customerId,
            'document_type' => Ecotone1CustomerProfile::class,
            'document' => self::WHOLE_PROFILE,
            'updated_at' => 1.0,
            'version' => 1,
        ]);

        self::assertEquals(
            new Ecotone1CustomerProfile('customer-1', 'anna@example.com', new Ecotone1Address('Baker Street', 'London')),
            $ecotone->getGateway(DocumentStore::class)->getDocument('profiles_of_ecotone_1', $customerId),
        );
    }

    public function test_a_message_ecotone_1_queued_in_the_database_is_handled_and_replayed_from_the_dead_letter(): void
    {
        $payments = new class () {
            public array $handled = [];
            public bool $failing = true;

            #[Asynchronous('payments_of_ecotone_1')]
            #[CommandHandler('ecotone1Payment.capture', endpointId: 'captureEcotone1Payment')]
            public function capture(Ecotone1Payment $command): void
            {
                if ($this->failing) {
                    $this->failing = false;

                    throw new RuntimeException('The payment provider is down');
                }
                $this->handled[] = $command;
            }
        };
        $ecotone = $this->bootstrap(
            [$payments],
            DbalBackedMessageChannelBuilder::create('payments_of_ecotone_1'),
            InstantRetryConfiguration::createWithDefaults()->withAsynchronousEndpointsRetry(false)->withCommandBusRetry(false),
            PollingMetadata::create('payments_of_ecotone_1')->withErrorChannelName(DbalDeadLetterBuilder::STORE_CHANNEL),
        );
        $ecotone->getGateway(DeadLetterGateway::class)->deleteAll();
        $ecotone->run('payments_of_ecotone_1', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $sender = new class () {
            #[Asynchronous('payments_of_ecotone_1')]
            #[CommandHandler('ecotone1Payment.capture', endpointId: 'captureEcotone1Payment')]
            public function capture(string $payload): void
            {
            }
        };
        EcotoneLite::bootstrapFlowTesting(
            [$sender::class],
            [$sender, DbalConnectionFactory::class => $this->connectionFactory()],
            [DbalBackedMessageChannelBuilder::create('payments_of_ecotone_1')],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
        )->sendCommandWithRouting('ecotone1Payment.capture', json_encode(['paymentId' => 'payment-1', 'cardNumber' => self::CARD_NUMBER]), MediaType::APPLICATION_JSON);

        $ecotone->run('payments_of_ecotone_1', ExecutionPollingMetadata::createWithTestingSetup(stopOnError: false));
        $inTheDeadLetter = $ecotone->getGateway(DeadLetterGateway::class)->count();
        $ecotone->getGateway(DeadLetterGateway::class)->replayAll();
        $ecotone->run('payments_of_ecotone_1', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertSame(1, $inTheDeadLetter);
        self::assertEquals([new Ecotone1Payment('payment-1', '4111-1111-1111-1111')], $payments->handled);
    }

    private function bootstrap(array $handlers = [], object ...$extensions): FlowTestSupport
    {
        return EcotoneLite::bootstrapFlowTesting(
            [Ecotone1Card::class, Ecotone1CardRegistered::class, Ecotone1CustomerProfile::class, Ecotone1Payment::class, LegacyMembership::class, LegacyMembershipStarted::class, LegacyTierConverter::class, ...array_map(static fn (object $handler): string => $handler::class, $handlers)],
            [new LegacyTierConverter(), DbalConnectionFactory::class => $this->connectionFactory(), ...$handlers],
            [DataProtectionConfiguration::create('2026', Key::loadFromAsciiSafeString(self::ECOTONE_1_KEY)), StreamConfiguration::createdByEcotone1('cards_of_ecotone_1'), StreamConfiguration::createdByEcotone1('memberships_of_ecotone_1'), ...$extensions],
            enabledModules: [ModulePackageList::DBAL_PACKAGE, ModulePackageList::EVENT_SOURCING_PACKAGE, ModulePackageList::DATA_PROTECTION_PACKAGE, ModulePackageList::JMS_CONVERTER_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }

    private function connectionFactory(): DbalConnectionFactory
    {
        return new DbalConnectionFactory(getenv('DATABASE_DSN') ?: 'pgsql://ecotone:secret@127.0.0.1:5432/ecotone');
    }

    private function connection(): Connection
    {
        return $this->connectionFactory()->createContext()->getDbalConnection();
    }
}

final class Ecotone1Address
{
    public function __construct(public string $street, public string $city)
    {
    }
}

final class Ecotone1CardRegistered
{
    /**
     * @param string[] $labels
     */
    public function __construct(public string $cardId, #[Sensitive] public string $holder, #[Sensitive] public Ecotone1Address $address, #[Sensitive] public array $labels)
    {
    }
}

#[EventSourcingAggregate]
#[Stream('cards_of_ecotone_1')]
final class Ecotone1Card
{
    use WithAggregateVersioning;

    #[Identifier]
    private string $cardId;
    private string $holder;
    private Ecotone1Address $address;
    private array $labels;

    #[CommandHandler('ecotone1Card.relabel')]
    public function relabel(array $labels): array
    {
        return [new Ecotone1CardRegistered($this->cardId, $this->holder, $this->address, $labels)];
    }

    #[QueryHandler('ecotone1Card.details')]
    public function details(): array
    {
        return [$this->holder, $this->address, $this->labels];
    }

    #[Apply]
    public function applyCardRegistered(Ecotone1CardRegistered $event): void
    {
        $this->cardId = $event->cardId;
        $this->holder = $event->holder;
        $this->address = $event->address;
        $this->labels = $event->labels;
    }
}

#[Sensitive]
final class Ecotone1CustomerProfile
{
    public function __construct(public string $customerId, public string $email, public Ecotone1Address $address)
    {
    }
}

final class Ecotone1Payment
{
    public function __construct(public string $paymentId, #[Sensitive] public string $cardNumber)
    {
    }
}

enum LegacyTier: string
{
    case Gold = 'gold';
    case Basic = 'basic';
}

final class LegacyTierConverter
{
    #[Converter]
    public function from(LegacyTier $tier): string
    {
        return $tier === LegacyTier::Gold ? 'A1' : 'B1';
    }

    #[Converter]
    public function to(string $code): LegacyTier
    {
        return $code === 'A1' ? LegacyTier::Gold : LegacyTier::Basic;
    }
}

final class LegacyMembershipStarted
{
    /**
     * @param LegacyTier[] $previousTiers
     */
    public function __construct(public string $membershipId, #[Sensitive] public LegacyTier $tier, #[Sensitive] public array $previousTiers)
    {
    }
}

#[EventSourcingAggregate]
#[Stream('memberships_of_ecotone_1')]
final class LegacyMembership
{
    use WithAggregateVersioning;

    #[Identifier]
    private string $membershipId;
    private LegacyTier $tier;
    private array $previousTiers;

    #[CommandHandler('membership.downgrade')]
    public function downgrade(): array
    {
        return [new LegacyMembershipStarted($this->membershipId, LegacyTier::Basic, [$this->tier])];
    }

    #[QueryHandler('membership.tiers')]
    public function tiers(): array
    {
        return [...$this->previousTiers, $this->tier];
    }

    #[Apply]
    public function applyLegacyMembershipStarted(LegacyMembershipStarted $event): void
    {
        $this->membershipId = $event->membershipId;
        $this->tier = $event->tier;
        $this->previousTiers = $event->previousTiers;
    }
}
