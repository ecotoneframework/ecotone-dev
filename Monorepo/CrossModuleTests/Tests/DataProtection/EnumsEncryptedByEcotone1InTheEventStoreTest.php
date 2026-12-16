<?php

declare(strict_types=1);

namespace Monorepo\CrossModuleTests\Tests\DataProtection;

use Ecotone\Api\Attribute\Apply;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Converter;
use Ecotone\Api\Attribute\EventSourcingAggregate;
use Ecotone\Api\Attribute\Identifier;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\DataProtection\DataProtectionConfiguration;
use Ecotone\Api\DataProtection\Key;
use Ecotone\Api\DataProtection\Sensitive;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\EventSourcing\Event;
use Ecotone\Api\EventSourcing\EventSourcingConfiguration;
use Ecotone\Api\EventSourcing\EventStore;
use Ecotone\Api\EventSourcing\Stream;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Modelling\WithAggregateVersioning;
use Ecotone\Test\LicenceTesting;
use PHPUnit\Framework\TestCase;

/**
 * licence Apache-2.0
 * @internal
 */
final class EnumsEncryptedByEcotone1InTheEventStoreTest extends TestCase
{
    private const ECOTONE_1_KEY = 'def0000050557c9085f9e3fadc3a5a88a1ce6d38f32b2ad10d16c449b9337f8664272fcfdf07418b44bcb7fcc149bebdd926f569c52a326dc796e9e671217e799bee8318';
    private const CONVERTED_TIER = 'def5020091ef3d8708e3a704c0345b4ec4ddaf7ba6775c126db7da7f0193b2018c810b7d792fba8a49e7a0beebbcdaf9f6055f62d6fb4fc22db0a27f38d701789f57682e1a39c466a6e1e9a230f7bdf99799e45f94bf13af';
    private const LIST_OF_CONVERTED_TIERS = 'def5020053959b1fd6804bd8432abfba051d6e5d8c114ca2499f361c0a7c6b490d9a8b079fa0099efbaa8941ad017866ed9ede6569b88fbed9faf0e1bd6f93688982dd5a9591951b3d791db9324ad96a116532004a24dc0d56ed607af2bb77';

    public function test_an_aggregate_continues_from_an_event_whose_enums_ecotone_1_encrypted_as_their_converter_wrote_them(): void
    {
        $ecotone = EcotoneLite::bootstrapFlowTesting(
            [LegacyMembership::class, LegacyMembershipStarted::class, LegacyTierConverter::class],
            [new LegacyTierConverter(), DbalConnectionFactory::class => new DbalConnectionFactory(getenv('DATABASE_DSN') ?: 'pgsql://ecotone:secret@127.0.0.1:5432/ecotone')],
            [DataProtectionConfiguration::create('2026', Key::loadFromAsciiSafeString(self::ECOTONE_1_KEY)), EventSourcingConfiguration::createWithDefaults()],
            enabledModules: [ModulePackageList::DBAL_PACKAGE, ModulePackageList::EVENT_SOURCING_PACKAGE, ModulePackageList::DATA_PROTECTION_PACKAGE, ModulePackageList::JMS_CONVERTER_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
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
#[Stream(legacyStreamName: 'memberships_of_ecotone_1')]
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
