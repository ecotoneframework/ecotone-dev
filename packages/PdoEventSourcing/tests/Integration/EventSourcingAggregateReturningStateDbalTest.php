<?php

declare(strict_types=1);

namespace Test\Ecotone\EventSourcing\Integration;

use Doctrine\DBAL\Platforms\SQLitePlatform;
use Ecotone\Api\Attribute\AggregateType;
use Ecotone\Api\Attribute\Apply;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Converter;
use Ecotone\Api\Attribute\EventSourcingAggregate;
use Ecotone\Api\Attribute\Identifier;
use Ecotone\Api\Attribute\InitialState;
use Ecotone\Api\Attribute\MediaTypeConverter;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\Attribute\Reference;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\Dbal\ExtensionObject\DbalConfiguration;
use Ecotone\Api\EventSourcing\DynamicConsistencyBoundaryConfiguration;
use Ecotone\Api\EventSourcing\Event;
use Ecotone\Api\EventSourcing\EventSourcingConfiguration;
use Ecotone\Api\EventSourcing\EventStore;
use Ecotone\Api\ExtensionObject\MediaType;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\TestConfiguration;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Messaging\ConcurrencyException;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Messaging\Conversion\Converter as MediaTypeAwareConverter;
use Ecotone\Messaging\Handler\Type;
use Ecotone\Test\LicenceTesting;
use RuntimeException;
use Test\Ecotone\EventSourcing\EventSourcingMessagingTestCase;

/**
 * licence Apache-2.0
 *
 * @internal
 */
final class EventSourcingAggregateReturningStateDbalTest extends EventSourcingMessagingTestCase
{
    public function test_a_readonly_aggregate_is_folded_again_from_its_stored_events(): void
    {
        $ecotone = $this->bootstrapEcotone(self::getConnectionFactory());
        $ecotone->sendCommand(new OpenAccountForReturningStateDbalTest('a-1'));
        $ecotone->sendCommand(new DepositForReturningStateDbalTest('a-1', 100));
        $ecotone->sendCommand(new WithdrawForReturningStateDbalTest('a-1', 30));

        $this->assertSame(70, $ecotone->sendQuery(new GetBalanceForReturningStateDbalTest('a-1')));
    }

    public function test_a_command_decides_on_the_state_folded_from_stored_events(): void
    {
        $ecotone = $this->bootstrapEcotone(self::getConnectionFactory());
        $ecotone->sendCommand(new OpenAccountForReturningStateDbalTest('a-1'));
        $ecotone->sendCommand(new DepositForReturningStateDbalTest('a-1', 10));

        $this->expectException(InsufficientFundsForReturningStateDbalTest::class);

        $ecotone->sendCommand(new WithdrawForReturningStateDbalTest('a-1', 11));
    }

    public function test_stored_events_of_a_readonly_aggregate_without_a_version_property_carry_consecutive_versions(): void
    {
        $ecotone = $this->bootstrapEcotone(self::getConnectionFactory());
        $ecotone->sendCommand(new OpenAccountForReturningStateDbalTest('a-1'));
        $ecotone->sendCommand(new DepositForReturningStateDbalTest('a-1', 100));
        $ecotone->sendCommand(new WithdrawForReturningStateDbalTest('a-1', 30));
        $ecotone->sendCommand(new DepositForReturningStateDbalTest('a-1', 5));

        $this->assertSame([1, 2, 3, 4], $this->storedVersionsOf($ecotone));
    }

    public function test_a_save_committed_by_another_connection_while_a_command_is_handled_refuses_the_stale_save(): void
    {
        $this->skipOnSqliteWhichLocksTheWholeFileForASecondConnection();

        $anna = $this->bootstrapEcotone(self::getConnectionFactory());
        $ben = $this->bootstrapEcotone(new DbalConnectionFactory($this->dsn()));
        $anna->sendCommand(new OpenAccountForReturningStateDbalTest('a-1'));
        $anna->getServiceFromContainer(CompetingSaveForReturningStateDbalTest::class)
            ->arm(fn () => $ben->sendCommand(new DepositForReturningStateDbalTest('a-1', 50)));

        try {
            $anna->sendCommand(new DepositWhileAnotherSaveCommitsForReturningStateDbalTest('a-1', 7));
            self::fail();
        } catch (ConcurrencyException) {
        }

        $this->assertSame(50, $anna->sendQuery(new GetBalanceForReturningStateDbalTest('a-1')));
        $this->assertSame([1, 2], $this->storedVersionsOf($anna));
    }

    public function test_with_dynamic_consistency_boundary_a_readonly_aggregate_is_folded_and_versioned_the_same(): void
    {
        $ecotone = $this->bootstrapEcotone(self::getConnectionFactory(), withDynamicConsistencyBoundary: true);
        $ecotone->sendCommand(new OpenAccountForReturningStateDbalTest('a-1'));
        $ecotone->sendCommand(new DepositForReturningStateDbalTest('a-1', 100));
        $ecotone->sendCommand(new WithdrawForReturningStateDbalTest('a-1', 30));

        $this->assertSame(70, $ecotone->sendQuery(new GetBalanceForReturningStateDbalTest('a-1')));
        $this->assertSame([1, 2, 3], $this->storedVersionsOf($ecotone));
    }

    public function test_with_dynamic_consistency_boundary_a_save_committed_by_another_connection_refuses_the_stale_save(): void
    {
        $this->skipOnSqliteWhichLocksTheWholeFileForASecondConnection();

        $anna = $this->bootstrapEcotone(self::getConnectionFactory(), withDynamicConsistencyBoundary: true);
        $ben = $this->bootstrapEcotone(new DbalConnectionFactory($this->dsn()), withDynamicConsistencyBoundary: true);
        $anna->sendCommand(new OpenAccountForReturningStateDbalTest('a-1'));
        $anna->getServiceFromContainer(CompetingSaveForReturningStateDbalTest::class)
            ->arm(fn () => $ben->sendCommand(new DepositForReturningStateDbalTest('a-1', 50)));

        try {
            $anna->sendCommand(new DepositWhileAnotherSaveCommitsForReturningStateDbalTest('a-1', 7));
            self::fail();
        } catch (ConcurrencyException) {
        }

        $this->assertSame(50, $anna->sendQuery(new GetBalanceForReturningStateDbalTest('a-1')));
        $this->assertSame([1, 2], $this->storedVersionsOf($anna));
    }

    public function test_a_snapshotted_readonly_aggregate_decides_and_is_versioned_the_same_as_an_unsnapshotted_one(): void
    {
        $ecotone = $this->bootstrapEcotone(self::getConnectionFactory(), snapshotEvery: 2);
        $ecotone->sendCommand(new OpenAccountForReturningStateDbalTest('a-1'));
        foreach (range(1, 5) as $ignored) {
            $ecotone->sendCommand(new DepositForReturningStateDbalTest('a-1', 10));
        }

        $this->assertSame(50, $ecotone->sendQuery(new GetBalanceForReturningStateDbalTest('a-1')));
        $this->assertSame([1, 2, 3, 4, 5, 6], $this->storedVersionsOf($ecotone));
    }

    public function test_only_the_events_after_the_snapshot_are_applied_on_the_restored_readonly_aggregate(): void
    {
        $ecotone = $this->bootstrapEcotone(self::getConnectionFactory(), snapshotEvery: 2);
        $ecotone->sendCommand(new OpenAccountForReturningStateDbalTest('a-1'));
        $appliedEvents = [];
        foreach (range(1, 5) as $ignored) {
            $ecotone->sendCommand(new DepositForReturningStateDbalTest('a-1', 10));
            $appliedEvents[] = $ecotone->sendQuery(new GetAppliedEventsForReturningStateDbalTest('a-1'));
        }

        $this->assertSame([0, 1, 0, 1, 0], $appliedEvents);
    }

    public function test_without_snapshots_every_load_applies_the_whole_history_of_a_readonly_aggregate(): void
    {
        $ecotone = $this->bootstrapEcotone(self::getConnectionFactory());
        $ecotone->sendCommand(new OpenAccountForReturningStateDbalTest('a-1'));
        $appliedEvents = [];
        foreach (range(1, 5) as $ignored) {
            $ecotone->sendCommand(new DepositForReturningStateDbalTest('a-1', 10));
            $appliedEvents[] = $ecotone->sendQuery(new GetAppliedEventsForReturningStateDbalTest('a-1'));
        }

        $this->assertSame([2, 3, 4, 5, 6], $appliedEvents);
    }

    public function test_a_readonly_aggregate_seeded_with_events_decides_the_same_with_snapshots(): void
    {
        $ecotone = $this->bootstrapEcotone(self::getConnectionFactory(), snapshotEvery: 2);
        $ecotone->withEventsFor('a-1', AccountForReturningStateDbalTest::class, [
            new AccountOpenedForReturningStateDbalTest('a-1'),
            new MoneyDepositedForReturningStateDbalTest('a-1', 10),
        ]);

        $ecotone->sendCommand(new DepositForReturningStateDbalTest('a-1', 5));

        $this->assertSame(15, $ecotone->sendQuery(new GetBalanceForReturningStateDbalTest('a-1')));
        $this->assertSame([1, 2, 3], $this->storedVersionsOf($ecotone));
    }

    public function test_a_command_decides_on_a_readonly_aggregate_restored_from_a_snapshot(): void
    {
        $ecotone = $this->bootstrapEcotone(self::getConnectionFactory(), snapshotEvery: 2);
        $ecotone->sendCommand(new OpenAccountForReturningStateDbalTest('a-1'));
        $ecotone->sendCommand(new DepositForReturningStateDbalTest('a-1', 10));

        $this->expectException(InsufficientFundsForReturningStateDbalTest::class);

        $ecotone->sendCommand(new WithdrawForReturningStateDbalTest('a-1', 11));
    }

    private function storedVersionsOf(FlowTestSupport $ecotone): array
    {
        return array_map(
            static fn (Event $event): int => (int) $event->metadata[MessageHeaders::EVENT_AGGREGATE_VERSION],
            $ecotone->getGateway(EventStore::class)->load('ecotone_event_stream'),
        );
    }

    private function bootstrapEcotone(DbalConnectionFactory $connectionFactory, bool $withDynamicConsistencyBoundary = false, ?int $snapshotEvery = null): FlowTestSupport
    {
        $eventsConverter = new class () {
            #[Converter]
            public function fromOpened(AccountOpenedForReturningStateDbalTest $event): array
            {
                return ['accountId' => $event->accountId];
            }

            #[Converter]
            public function toOpened(array $event): AccountOpenedForReturningStateDbalTest
            {
                return new AccountOpenedForReturningStateDbalTest($event['accountId']);
            }

            #[Converter]
            public function fromDeposited(MoneyDepositedForReturningStateDbalTest $event): array
            {
                return ['accountId' => $event->accountId, 'amount' => $event->amount];
            }

            #[Converter]
            public function toDeposited(array $event): MoneyDepositedForReturningStateDbalTest
            {
                return new MoneyDepositedForReturningStateDbalTest($event['accountId'], $event['amount']);
            }

            #[Converter]
            public function fromWithdrawn(MoneyWithdrawnForReturningStateDbalTest $event): array
            {
                return ['accountId' => $event->accountId, 'amount' => $event->amount];
            }

            #[Converter]
            public function toWithdrawn(array $event): MoneyWithdrawnForReturningStateDbalTest
            {
                return new MoneyWithdrawnForReturningStateDbalTest($event['accountId'], $event['amount']);
            }
        };
        $snapshotConverter = new #[MediaTypeConverter] class () implements MediaTypeAwareConverter {
            public function convert($source, Type $sourceType, MediaType $sourceMediaType, Type $targetType, MediaType $targetMediaType)
            {
                if ($targetMediaType->isCompatibleWith(MediaType::createApplicationJson())) {
                    return json_encode(['accountId' => $source->accountId, 'balance' => $source->balance], JSON_THROW_ON_ERROR);
                }

                $snapshot = json_decode($source, true, flags: JSON_THROW_ON_ERROR);

                return new AccountForReturningStateDbalTest($snapshot['accountId'], $snapshot['balance'], 0);
            }

            public function matches(Type $sourceType, MediaType $sourceMediaType, Type $targetType, MediaType $targetMediaType): bool
            {
                return $sourceType->getTypeHint() === AccountForReturningStateDbalTest::class || $targetType->getTypeHint() === AccountForReturningStateDbalTest::class;
            }
        };

        $ecotone = $this->bootstrapFlowTesting(
            classesToResolve: [
                AccountForReturningStateDbalTest::class,
                $eventsConverter::class,
                $snapshotConverter::class,
            ],
            containerOrAvailableServices: [
                $connectionFactory,
                $eventsConverter,
                $snapshotConverter,
                new CompetingSaveForReturningStateDbalTest(),
            ],
            extensionObjects: [
                $snapshotEvery === null ? DbalConfiguration::createWithDefaults() : DbalConfiguration::createWithDefaults()->withDocumentStore(),
                ...($snapshotEvery === null ? [] : [EventSourcingConfiguration::createWithDefaults()->withSnapshotsFor(AccountForReturningStateDbalTest::class, $snapshotEvery)]),
                ...($withDynamicConsistencyBoundary ? [DynamicConsistencyBoundaryConfiguration::createWithDefaults()] : []),
            ],
            enabledModules: [ModulePackageList::DBAL_PACKAGE, ModulePackageList::EVENT_SOURCING_PACKAGE],
            pathToRootCatalog: __DIR__ . '/../',
            licenceKey: $withDynamicConsistencyBoundary ? LicenceTesting::VALID_LICENCE : null,
            cacheDirectoryPath: sys_get_temp_dir().'/ecotone-test-'.uniqid(),
            testConfiguration: TestConfiguration::createWithDefaults()->withDefaultInstantRetries(false),
        );
        $ecotone->setupDatabaseTables();

        return $ecotone;
    }

    private function skipOnSqliteWhichLocksTheWholeFileForASecondConnection(): void
    {
        if (self::getConnection()->getDatabasePlatform() instanceof SQLitePlatform) {
            $this->markTestSkipped('SQLite locks the whole database file, so a second connection cannot write while the first holds a transaction.');
        }
    }

    private function dsn(): string
    {
        return getenv('DATABASE_DSN') ?: 'pgsql://ecotone:secret@localhost:5432/ecotone';
    }
}

final readonly class OpenAccountForReturningStateDbalTest
{
    public function __construct(public string $accountId)
    {
    }
}

final readonly class DepositForReturningStateDbalTest
{
    public function __construct(
        public string $accountId,
        public int $amount,
    ) {
    }
}

final readonly class DepositWhileAnotherSaveCommitsForReturningStateDbalTest
{
    public function __construct(
        public string $accountId,
        public int $amount,
    ) {
    }
}

final readonly class WithdrawForReturningStateDbalTest
{
    public function __construct(
        public string $accountId,
        public int $amount,
    ) {
    }
}

final readonly class GetBalanceForReturningStateDbalTest
{
    public function __construct(public string $accountId)
    {
    }
}

final readonly class GetAppliedEventsForReturningStateDbalTest
{
    public function __construct(public string $accountId)
    {
    }
}

final readonly class AccountOpenedForReturningStateDbalTest
{
    public function __construct(public string $accountId)
    {
    }
}

final readonly class MoneyDepositedForReturningStateDbalTest
{
    public function __construct(
        public string $accountId,
        public int $amount,
    ) {
    }
}

final readonly class MoneyWithdrawnForReturningStateDbalTest
{
    public function __construct(
        public string $accountId,
        public int $amount,
    ) {
    }
}

/**
 * @internal
 */
final class InsufficientFundsForReturningStateDbalTest extends RuntimeException
{
}

final class CompetingSaveForReturningStateDbalTest
{
    private mixed $save = null;

    public function arm(callable $save): void
    {
        $this->save = $save;
    }

    public function commitIfArmed(): void
    {
        $save = $this->save;
        $this->save = null;

        if ($save !== null) {
            $save();
        }
    }
}

#[EventSourcingAggregate]
#[AggregateType('AccountForReturningStateDbalTest')]
final readonly class AccountForReturningStateDbalTest
{
    public function __construct(
        #[Identifier] public string $accountId,
        public int $balance,
        public int $appliedEvents,
    ) {
    }

    #[InitialState]
    public static function initialState(): self
    {
        return new self('', 0, 0);
    }

    #[CommandHandler]
    public static function open(OpenAccountForReturningStateDbalTest $command): array
    {
        return [new AccountOpenedForReturningStateDbalTest($command->accountId)];
    }

    #[CommandHandler]
    public function deposit(DepositForReturningStateDbalTest $command): array
    {
        return [new MoneyDepositedForReturningStateDbalTest($this->accountId, $command->amount)];
    }

    #[CommandHandler]
    public function depositWhileAnotherSaveCommits(
        DepositWhileAnotherSaveCommitsForReturningStateDbalTest $command,
        #[Reference] CompetingSaveForReturningStateDbalTest $competingSave,
    ): array {
        $competingSave->commitIfArmed();

        return [new MoneyDepositedForReturningStateDbalTest($this->accountId, $command->amount)];
    }

    #[CommandHandler]
    public function withdraw(WithdrawForReturningStateDbalTest $command): array
    {
        if ($command->amount > $this->balance) {
            throw new InsufficientFundsForReturningStateDbalTest();
        }

        return [new MoneyWithdrawnForReturningStateDbalTest($this->accountId, $command->amount)];
    }

    #[QueryHandler]
    public function balance(GetBalanceForReturningStateDbalTest $query): int
    {
        return $this->balance;
    }

    #[QueryHandler]
    public function appliedEvents(GetAppliedEventsForReturningStateDbalTest $query): int
    {
        return $this->appliedEvents;
    }

    #[Apply]
    public static function opened(AccountOpenedForReturningStateDbalTest $event, self $state): self
    {
        return new self($event->accountId, 0, $state->appliedEvents + 1);
    }

    #[Apply]
    public static function deposited(MoneyDepositedForReturningStateDbalTest $event, self $state): self
    {
        return new self($state->accountId, $state->balance + $event->amount, $state->appliedEvents + 1);
    }

    #[Apply]
    public static function withdrawn(MoneyWithdrawnForReturningStateDbalTest $event, self $state): self
    {
        return new self($state->accountId, $state->balance - $event->amount, $state->appliedEvents + 1);
    }
}
