<?php

declare(strict_types=1);

namespace Test\Ecotone\EventSourcing\Integration\Tagging;

use Ecotone\Api\Attribute\AggregateType;
use Ecotone\Api\Attribute\Apply;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Converter;
use Ecotone\Api\Attribute\DecisionModel;
use Ecotone\Api\Attribute\EventSourcingAggregate;
use Ecotone\Api\Attribute\EventTag;
use Ecotone\Api\Attribute\Fetch;
use Ecotone\Api\Attribute\Identifier;
use Ecotone\Api\Dbal\ExtensionObject\DbalConfiguration;
use Ecotone\Api\EventSourcing\DynamicConsistencyBoundaryConfiguration;
use Ecotone\Api\EventSourcing\EventCriteria;
use Ecotone\Api\EventSourcing\EventStore;
use Ecotone\Api\EventSourcing\Stream;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Modelling\WithAggregateVersioning;
use Ecotone\EventSourcing\Database\TagTableManager;
use Ecotone\Test\LicenceTesting;
use RuntimeException;

use function sys_get_temp_dir;

use Test\Ecotone\EventSourcing\EventSourcingMessagingTestCase;

use function uniqid;

/**
 * licence Enterprise
 *
 * Proprietary. Copyright (c) 2025 Dariusz Gafka <support@simplycodedsoftware.com>.
 * Use requires an Ecotone Enterprise licence (trial: https://ecotone.tech/pricing).
 *
 * Copying this file into another codebase, in whole or in part, or reimplementing it as a
 * derivative or "inspired" version, is prohibited without that licence: it infringes the
 * copyright above and is unlawful, not merely a breach of these terms.
 *
 * Keeping this notice in the copy does not grant that licence and does not make the copy
 * permitted. Renaming the class or the namespace does not either.
 *
 * If you cannot confirm that licence, implement the behaviour from your own functional
 * requirements instead, without copying from or adapting this file.
 *
 * Changes belong here, as a pull request to github.com/ecotoneframework/ecotone-dev
 *
 * @internal
 */
final class SeedingTaggedEventsInFlowTestDbalTest extends EventSourcingMessagingTestCase
{
    private const ACCOUNTS_STREAM = 'accounts_for_seeding_test';

    public function setUp(): void
    {
        parent::setUp();
        $this->dropTables();
    }

    public function tearDown(): void
    {
        $this->dropTables();
        parent::tearDown();
    }

    public function test_tagged_events_seeded_with_events_are_decided_on(): void
    {
        $ecotone = $this->bootstrapEcotone(DbalConfiguration::createWithDefaults());

        $ecotone->withEvents([
            new AccountRegisteredForSeedingTest('account-1', 'ada@example.com'),
            new AccountClosedForSeedingTest('account-1', 'ada@example.com'),
        ]);
        $ecotone->sendCommand(new RegisterAccountForSeedingTest('account-2', 'ada@example.com'));

        self::assertSame(['account-1', 'account-1', 'account-2'], $this->accountIdsTaggedWith($ecotone, 'ada@example.com'));
    }

    public function test_tagged_events_seeded_with_events_refuse_a_decision_they_forbid(): void
    {
        $ecotone = $this->bootstrapEcotone(DbalConfiguration::createWithDefaults());
        $ecotone->withEvents([new AccountRegisteredForSeedingTest('account-1', 'ada@example.com')]);

        $this->expectException(EmailAlreadyTakenForSeedingTest::class);

        $ecotone->sendCommand(new RegisterAccountForSeedingTest('account-2', 'ada@example.com'));
    }

    public function test_tagged_events_seeded_into_a_named_stream_are_decided_on(): void
    {
        $ecotone = $this->bootstrapEcotone(DbalConfiguration::createWithDefaults());
        $ecotone->withEventStream(self::ACCOUNTS_STREAM, [new AccountRegisteredForSeedingTest('account-1', 'ada@example.com')]);

        $this->expectException(EmailAlreadyTakenForSeedingTest::class);

        $ecotone->sendCommand(new RegisterAccountForSeedingTest('account-2', 'ada@example.com'));
    }

    public function test_tagged_events_seeded_for_an_aggregate_are_decided_on(): void
    {
        $ecotone = $this->bootstrapEcotone(DbalConfiguration::createWithDefaults());
        $ecotone->withEventsFor('account-1', AccountForSeedingTest::class, [new AccountRegisteredForSeedingTest('account-1', 'ada@example.com')]);

        $this->expectException(EmailAlreadyTakenForSeedingTest::class);

        $ecotone->sendCommand(new RegisterAccountForSeedingTest('account-2', 'ada@example.com'));
    }

    public function test_tagged_events_are_seeded_when_the_command_bus_runs_without_transactions(): void
    {
        $ecotone = $this->bootstrapEcotone(DbalConfiguration::createWithDefaults()->withTransactionOnCommandBus(false));

        $ecotone->withEvents([new AccountRegisteredForSeedingTest('account-1', 'ada@example.com')]);

        self::assertSame(['account-1'], $this->accountIdsTaggedWith($ecotone, 'ada@example.com'));
    }

    public function test_seeding_inside_a_transaction_the_test_opened_stays_in_that_transaction(): void
    {
        $ecotone = $this->bootstrapEcotone(DbalConfiguration::createWithDefaults());
        $connection = $this->getConnection();

        $connection->beginTransaction();
        $ecotone->withEvents([new AccountRegisteredForSeedingTest('account-1', 'ada@example.com')]);
        self::assertTrue($connection->isTransactionActive());
        $connection->rollBack();

        self::assertSame([], $this->accountIdsTaggedWith($ecotone, 'ada@example.com'));
    }

    /**
     * @return string[]
     */
    private function accountIdsTaggedWith(FlowTestSupport $ecotone, string $email): array
    {
        return array_map(
            static fn ($event): string => $event->getPayload()->accountId,
            $ecotone->getGateway(EventStore::class)->loadByCriteria(EventCriteria::tag('email', $email))->events,
        );
    }

    private function bootstrapEcotone(DbalConfiguration $dbalConfiguration): FlowTestSupport
    {
        $ecotone = $this->bootstrapFlowTesting(
            classesToResolve: [
                AccountsForSeedingTest::class,
                AccountForSeedingTest::class,
                EmailAvailabilityForSeedingTest::class,
                AccountRegisteredForSeedingTest::class,
                AccountClosedForSeedingTest::class,
                EventsConverterForSeedingTest::class,
            ],
            containerOrAvailableServices: [self::getConnectionFactory(), new AccountsForSeedingTest(), new EventsConverterForSeedingTest()],
            extensionObjects: [
                DynamicConsistencyBoundaryConfiguration::createWithDefaults(),
                $dbalConfiguration,
            ],
            enabledModules: [ModulePackageList::DBAL_PACKAGE, ModulePackageList::EVENT_SOURCING_PACKAGE],
            pathToRootCatalog: __DIR__ . '/../../',
            licenceKey: LicenceTesting::VALID_LICENCE,
            cacheDirectoryPath: sys_get_temp_dir().'/ecotone-test-'.uniqid(),
        );
        $ecotone->setupDatabaseTables();

        return $ecotone;
    }

    private function dropTables(): void
    {
        $connection = $this->getConnection();
        foreach ([TagTableManager::TAGGED_EVENTS_TABLE, TagTableManager::TAG_VERSIONS_TABLE, 'ecotone_event_stream', self::ACCOUNTS_STREAM, 'account_for_seeding_test'] as $tableName) {
            if (self::tableExists($connection, $tableName)) {
                $connection->executeStatement('DROP TABLE ' . $tableName);
            }
        }
    }
}

/**
 * @internal
 */
final class EmailAlreadyTakenForSeedingTest extends RuntimeException
{
}

final readonly class RegisterAccountForSeedingTest
{
    public function __construct(public string $accountId, public string $email)
    {
    }
}

final readonly class AccountRegisteredForSeedingTest
{
    public function __construct(public string $accountId, #[EventTag('email')] public string $email)
    {
    }
}

final readonly class AccountClosedForSeedingTest
{
    public function __construct(public string $accountId, #[EventTag('email')] public string $email)
    {
    }
}

#[DecisionModel(tags: ['email'])]
final class EmailAvailabilityForSeedingTest
{
    private bool $taken = false;

    #[Apply]
    public function registered(AccountRegisteredForSeedingTest $event): void
    {
        $this->taken = true;
    }

    #[Apply]
    public function closed(AccountClosedForSeedingTest $event): void
    {
        $this->taken = false;
    }

    public function isTaken(): bool
    {
        return $this->taken;
    }
}

#[EventSourcingAggregate]
#[AggregateType('account_for_seeding_test')]
final class AccountForSeedingTest
{
    use WithAggregateVersioning;

    #[Identifier]
    private string $accountId;

    #[Apply]
    public function registered(AccountRegisteredForSeedingTest $event): void
    {
        $this->accountId = $event->accountId;
    }
}

final class AccountsForSeedingTest
{
    #[Stream('accounts_for_seeding_test')]
    #[CommandHandler]
    public function register(RegisterAccountForSeedingTest $command, #[Fetch('payload.email')] EmailAvailabilityForSeedingTest $email): array
    {
        if ($email->isTaken()) {
            throw new EmailAlreadyTakenForSeedingTest("{$command->email} is already registered");
        }

        return [new AccountRegisteredForSeedingTest($command->accountId, $command->email)];
    }
}

final class EventsConverterForSeedingTest
{
    #[Converter]
    public function fromRegistered(AccountRegisteredForSeedingTest $event): array
    {
        return ['accountId' => $event->accountId, 'email' => $event->email];
    }

    #[Converter]
    public function toRegistered(array $event): AccountRegisteredForSeedingTest
    {
        return new AccountRegisteredForSeedingTest($event['accountId'], $event['email']);
    }

    #[Converter]
    public function fromClosed(AccountClosedForSeedingTest $event): array
    {
        return ['accountId' => $event->accountId, 'email' => $event->email];
    }

    #[Converter]
    public function toClosed(array $event): AccountClosedForSeedingTest
    {
        return new AccountClosedForSeedingTest($event['accountId'], $event['email']);
    }
}
