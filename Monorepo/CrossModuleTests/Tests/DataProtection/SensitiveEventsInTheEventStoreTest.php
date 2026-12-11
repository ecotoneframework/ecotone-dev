<?php

declare(strict_types=1);

namespace Monorepo\CrossModuleTests\Tests\DataProtection;

use Ecotone\Api\Attribute\Apply;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\EventSourcingAggregate;
use Ecotone\Api\Attribute\Identifier;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\DataProtection\DataProtectionConfiguration;
use Ecotone\Api\DataProtection\Key;
use Ecotone\Api\DataProtection\Sensitive;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\EventSourcing\EventSourcingConfiguration;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\JMSConverter\JMSConverterConfiguration;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Modelling\WithAggregateVersioning;
use Ecotone\Test\LicenceTesting;
use PHPUnit\Framework\TestCase;

/**
 * licence Apache-2.0
 * @internal
 */
final class SensitiveEventsInTheEventStoreTest extends TestCase
{
    public function test_an_aggregate_is_rebuilt_from_its_stored_events_with_their_sensitive_fields_as_recorded(): void
    {
        $ecotone = $this->bootstrap(DataProtectionConfiguration::create('primary', Key::createNewRandomKey()));
        $walletId = 'wallet-' . bin2hex(random_bytes(8));

        $ecotone->sendCommand(new OpenWallet($walletId, 'PL61109010140000071219812874', Currency::Zloty));
        $ecotone->sendCommand(new ChangeWalletIban($walletId, 'GB33BUKB20201555555555'));

        self::assertSame(
            ['iban' => 'GB33BUKB20201555555555', 'currency' => Currency::Zloty],
            $ecotone->sendQueryWithRouting('wallet.details', metadata: ['aggregate.id' => $walletId]),
        );
    }

    public function test_the_sensitive_fields_of_stored_events_are_unreadable_by_an_application_without_the_key(): void
    {
        $withTheKey = $this->bootstrap(DataProtectionConfiguration::create('primary', Key::createNewRandomKey()));
        $withoutTheKey = $this->bootstrap();
        $walletId = 'wallet-' . bin2hex(random_bytes(8));

        $withTheKey->sendCommand(new OpenWallet($walletId, 'PL61109010140000071219812874', Currency::Zloty));
        $ibanReadWithoutTheKey = $withoutTheKey->sendQueryWithRouting('wallet.iban', metadata: ['aggregate.id' => $walletId]);

        self::assertNotSame('', $ibanReadWithoutTheKey);
        self::assertStringNotContainsString('PL61109010140000071219812874', $ibanReadWithoutTheKey);
    }

    private function bootstrap(DataProtectionConfiguration ...$dataProtection): FlowTestSupport
    {
        return EcotoneLite::bootstrapFlowTesting(
            [Wallet::class, WalletOpened::class, WalletIbanChanged::class],
            [DbalConnectionFactory::class => new DbalConnectionFactory(getenv('DATABASE_DSN') ?: 'pgsql://ecotone:secret@127.0.0.1:5432/ecotone')],
            [...$dataProtection, EventSourcingConfiguration::createWithDefaults(), JMSConverterConfiguration::createWithDefaults()->withDefaultEnumSupport(true)],
            enabledModules: [ModulePackageList::DBAL_PACKAGE, ModulePackageList::EVENT_SOURCING_PACKAGE, ModulePackageList::DATA_PROTECTION_PACKAGE, ModulePackageList::JMS_CONVERTER_PACKAGE],
            addInMemoryEventSourcedRepository: false,
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }
}

enum Currency: string
{
    case Zloty = 'PLN';
}

final class OpenWallet
{
    public function __construct(public string $walletId, public string $iban, public Currency $currency)
    {
    }
}

final class ChangeWalletIban
{
    public function __construct(public string $walletId, public string $iban)
    {
    }
}

final class WalletOpened
{
    public function __construct(public string $walletId, #[Sensitive] public string $iban, public Currency $currency)
    {
    }
}

final class WalletIbanChanged
{
    public function __construct(public string $walletId, #[Sensitive] public string $iban)
    {
    }
}

#[EventSourcingAggregate]
final class Wallet
{
    use WithAggregateVersioning;

    #[Identifier]
    private string $walletId;
    private string $iban;
    private Currency $currency;

    #[CommandHandler]
    public static function open(OpenWallet $command): array
    {
        return [new WalletOpened($command->walletId, $command->iban, $command->currency)];
    }

    #[CommandHandler]
    public function changeIban(ChangeWalletIban $command): array
    {
        return [new WalletIbanChanged($command->walletId, $command->iban)];
    }

    #[QueryHandler('wallet.details')]
    public function details(): array
    {
        return ['iban' => $this->iban, 'currency' => $this->currency];
    }

    #[QueryHandler('wallet.iban')]
    public function iban(): string
    {
        return $this->iban;
    }

    #[Apply]
    public function applyWalletOpened(WalletOpened $event): void
    {
        $this->walletId = $event->walletId;
        $this->iban = $event->iban;
        $this->currency = $event->currency;
    }

    #[Apply]
    public function applyWalletIbanChanged(WalletIbanChanged $event): void
    {
        $this->iban = $event->iban;
    }
}
