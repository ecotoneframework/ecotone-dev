<?php

declare(strict_types=1);

namespace Test\Ecotone\EventSourcing\Integration\Tagging;

use Closure;
use Doctrine\DBAL\Connection;
use Ecotone\Api\Attribute\Aggregate;
use Ecotone\Api\Attribute\AggregateType;
use Ecotone\Api\Attribute\Apply;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Converter as ConverterMethod;
use Ecotone\Api\Attribute\DecisionBoundary;
use Ecotone\Api\Attribute\DecisionModel;
use Ecotone\Api\Attribute\EventTag;
use Ecotone\Api\Attribute\Fetch;
use Ecotone\Api\Attribute\Identifier;
use Ecotone\Api\Attribute\MediaTypeConverter;
use Ecotone\Api\Dbal\DbalConnection;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\Dbal\ExtensionObject\DbalConfiguration;
use Ecotone\Api\Dbal\ExtensionObject\MultiTenantConfiguration;
use Ecotone\Api\ErrorCode\EventSourcingErrorCode;
use Ecotone\Api\ErrorCode\ModellingErrorCode;
use Ecotone\Api\EventSourcing\AppendCondition;
use Ecotone\Api\EventSourcing\DecisionModelConcurrencyException;
use Ecotone\Api\EventSourcing\DynamicConsistencyBoundaryConfiguration;
use Ecotone\Api\EventSourcing\ErrorCode\DbalEventSourcingErrorCode;
use Ecotone\Api\EventSourcing\Event;
use Ecotone\Api\EventSourcing\EventCriteria;
use Ecotone\Api\EventSourcing\EventStore;
use Ecotone\Api\ExtensionObject\MediaType;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\TestConfiguration;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Messaging\ConcurrencyException;
use Ecotone\Messaging\Conversion\Converter;
use Ecotone\Messaging\Handler\Type;
use Ecotone\Messaging\MessagingException;
use Ecotone\Test\LicenceTesting;
use Exception;
use PHPUnit\Framework\Attributes\DataProvider;
use Test\Ecotone\EventSourcing\EventSourcingMessagingTestCase;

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
final class CounterOfAggregateWithSeveralIdentifiersDbalTest extends EventSourcingMessagingTestCase
{
    public static function existingCounters(): iterable
    {
        yield 'only the old counter' => [7, null, 7];
        yield 'a placeholder in the new order' => [7, 0, 7];
        yield 'a placeholder in the old order' => [0, 9, 9];
        yield 'already migrated' => [null, 9, 9];
    }

    #[DataProvider('existingCounters')]
    public function test_migrating_counters_keeps_the_version_for_the_next_save(?int $old, ?int $ordered, int $expected): void
    {
        $ecotone = $this->bootstrapWithDcb();
        $this->storeCounters(ecotone: $ecotone, old: $old, ordered: $ordered);

        $ecotone->runConsoleCommand('ecotone:event-store:migrate-aggregate-counters', ['aggregateType' => 'CountedSeat']);
        $repeat = $ecotone->resultOfConsoleCommand('ecotone:event-store:migrate-aggregate-counters', ['aggregateType' => 'CountedSeat']);
        self::assertSame([['CountedSeat', '0']], $repeat->rows);

        $seat = ['venue' => 'hall/Łódź', 'number' => 'b,c'];
        $criteria = EventCriteria::aggregate(CountedSeatForSeveralIdentifiersDbalTest::class, $seat);
        self::assertSame($expected, $this->counterOf($ecotone, $criteria));
        $ecotone->sendCommandWithRouting('countedSeat.add', $seat);
        self::assertSame($expected + 1, $this->counterOf($ecotone, $criteria));
    }

    public function test_migrating_counters_refuses_two_nonzero_versions_without_changing_either(): void
    {
        $ecotone = $this->bootstrapWithDcb();
        $this->storeCounters(ecotone: $ecotone, old: 7, ordered: 9);

        try {
            $ecotone->runConsoleCommand('ecotone:event-store:migrate-aggregate-counters', ['aggregateType' => 'CountedSeat']);
            self::fail();
        } catch (Exception $exception) {
            self::assertSame(DbalEventSourcingErrorCode::ConflictingAggregateCounters->value, $exception->getCode());
            self::assertStringContainsString('Reconcile', $exception->getMessage());
            self::assertStringContainsString('aggregate_CountedSeat', $exception->getMessage());
        }

        $reader = $this->bootstrapWithDcb(registerSeat: false);
        self::assertSame(7, $this->counterOf($reader, EventCriteria::tag('aggregate_CountedSeat', '{"venue":"hall/Łódź","number":"b,c"}')));
        self::assertSame(9, $this->counterOf($reader, EventCriteria::tag('aggregate_CountedSeat', '{"number":"b,c","venue":"hall/Łódź"}')));
    }

    public function test_a_stale_append_to_the_old_counter_is_refused_after_migration(): void
    {
        $ecotone = $this->bootstrapWithDcb();
        $this->storeCounters(ecotone: $ecotone, old: 7, ordered: null);
        $old = '{"venue":"hall/Łódź","number":"b,c"}';
        $condition = AppendCondition::fromCapturedVersions([['name' => 'aggregate_CountedSeat', 'value' => $old, 'expectedVersion' => 7, 'bumpedOnAppend' => true]]);

        $ecotone->runConsoleCommand('ecotone:event-store:migrate-aggregate-counters', ['aggregateType' => 'CountedSeat']);

        $this->expectException(DecisionModelConcurrencyException::class);
        $ecotone->getGateway(EventStore::class)->appendTo(streamName: 'ecotone_event_stream', streamEvents: [Event::createWithType('seat.checked', ['seat' => $old])], appendCondition: $condition);
    }

    public function test_the_migration_requires_a_transaction_on_the_event_store_connection(): void
    {
        $ecotone = $this->bootstrapWithDcb(consoleTransaction: false);
        $this->storeCounters(ecotone: $ecotone, old: 7, ordered: null);

        $this->expectExceptionCode(DbalEventSourcingErrorCode::CounterMigrationWithoutTransaction->value);
        $this->expectExceptionMessage('withTransactionOnConsoleCommands(true)');
        $ecotone->runConsoleCommand('ecotone:event-store:migrate-aggregate-counters', ['aggregateType' => 'CountedSeat']);
    }

    public function test_the_migration_refuses_an_unknown_aggregate_type(): void
    {
        $ecotone = $this->bootstrapWithDcb();

        $this->expectExceptionCode(DbalEventSourcingErrorCode::CounterMigrationWithoutCompositeAggregate->value);
        $this->expectExceptionMessage('#[AggregateType]');
        $ecotone->runConsoleCommand('ecotone:event-store:migrate-aggregate-counters', ['aggregateType' => 'Unknown']);
    }

    public function test_the_migration_changes_only_the_selected_tenant(): void
    {
        $first = $this->bootstrapWithDcb();
        $second = $this->bootstrapWithDcb(connections: [$this->connectionForTenantB()]);
        $this->storeCounters(ecotone: $first, old: 7, ordered: null);
        $this->storeCounters(ecotone: $second, old: 9, ordered: null);
        $ecotone = $this->bootstrapWithDcb(
            connections: ['first' => $this->connectionForTenantA(), 'second' => $this->connectionForTenantB()],
            extensions: [MultiTenantConfiguration::create('tenant', ['a' => 'first', 'b' => 'second'])],
            setup: false,
        );

        $ecotone->runConsoleCommand('ecotone:event-store:migrate-aggregate-counters', ['aggregateType' => 'CountedSeat', 'header' => ['tenant:b']]);

        $criteria = EventCriteria::tag('aggregate_CountedSeat', '{"number":"b,c","venue":"hall/Łódź"}');
        self::assertSame(0, $this->counterOf($first, $criteria));
        self::assertSame(9, $this->counterOf($second, $criteria));
    }

    public function test_migrating_an_empty_tenant_leaves_the_first_save_at_one(): void
    {
        $ecotone = $this->bootstrapWithDcb();
        $result = $ecotone->resultOfConsoleCommand('ecotone:event-store:migrate-aggregate-counters', ['aggregateType' => 'CountedSeat']);
        self::assertSame([['CountedSeat', '0']], $result->rows);

        $seat = ['venue' => 'hall', 'number' => '1'];
        $ecotone->sendCommandWithRouting('countedSeat.add', $seat);
        self::assertSame(1, $this->counterOf($ecotone, EventCriteria::aggregate(CountedSeatForSeveralIdentifiersDbalTest::class, $seat)));
    }

    public function test_migration_explains_how_to_install_missing_counter_storage(): void
    {
        $ecotone = $this->bootstrapWithDcb(setup: false);

        $this->expectExceptionCode(DbalEventSourcingErrorCode::TagTablesMissing->value);
        $this->expectExceptionMessage("initialize('event_tags')");
        $ecotone->runConsoleCommand('ecotone:event-store:migrate-aggregate-counters', ['aggregateType' => 'CountedSeat']);
    }

    public function test_a_malformed_counter_leaves_the_other_counters_unchanged(): void
    {
        $ecotone = $this->bootstrapWithDcb();
        $this->storeCounters(ecotone: $ecotone, old: 7, ordered: null);
        $this->appendSeatCheck(ecotone: $ecotone, value: 'unknown', expected: 0);

        try {
            $ecotone->runConsoleCommand('ecotone:event-store:migrate-aggregate-counters', ['aggregateType' => 'CountedSeat']);
            self::fail();
        } catch (Exception $exception) {
            self::assertSame(DbalEventSourcingErrorCode::InvalidCompositeCounter->value, $exception->getCode());
            self::assertStringContainsString('aggregate_CountedSeat=unknown', $exception->getMessage());
            self::assertStringContainsString('Restore its identifier names', $exception->getMessage());
        }

        $reader = $this->bootstrapWithDcb(registerSeat: false);
        self::assertSame(7, $this->counterOf($reader, EventCriteria::tag('aggregate_CountedSeat', '{"venue":"hall/Łódź","number":"b,c"}')));
        self::assertSame(1, $this->counterOf($reader, EventCriteria::tag('aggregate_CountedSeat', 'unknown')));
    }

    public function test_a_competing_write_rolls_back_earlier_moves_and_a_rerun_migrates_each_counter_once(): void
    {
        $database = self::getConnection();
        $connection = new class ($database->getParams(), $database->getDriver()) extends Connection {
            public ?Closure $beforeMovingLastSeat = null;

            public function executeStatement(string $sql, array $params = [], array $types = []): int|string
            {
                if ($this->beforeMovingLastSeat && in_array(needle: '{"venue":"z","number":"2"}', haystack: $params, strict: true)) {
                    $write = $this->beforeMovingLastSeat;
                    $this->beforeMovingLastSeat = null;
                    $write();
                }

                return parent::executeStatement(sql: $sql, params: $params, types: $types);
            }
        };
        $factory = DbalConnection::create($connection);
        $ecotone = $this->bootstrapWithDcb(connections: [DbalConnectionFactory::class => $factory]);
        $reader = $this->bootstrapWithDcb(registerSeat: false, connections: [DbalConnectionFactory::class => $factory]);
        $this->storeCounters(ecotone: $ecotone, old: 7, ordered: 0);
        $this->appendSeatCheck(ecotone: $ecotone, value: '{"venue":"z","number":"2"}', expected: 0);
        $first = EventCriteria::tag('aggregate_CountedSeat', '{"number":"b,c","venue":"hall/Łódź"}');
        $connection->beforeMovingLastSeat = function () use ($reader, $first): void {
            self::assertSame(7, $this->counterOf($reader, $first));
            $this->appendSeatCheck(ecotone: $reader, value: '{"venue":"z","number":"2"}', expected: 1);
        };

        try {
            $ecotone->runConsoleCommand('ecotone:event-store:migrate-aggregate-counters', ['aggregateType' => 'CountedSeat']);
            self::fail();
        } catch (ConcurrencyException $exception) {
            self::assertSame(DbalEventSourcingErrorCode::AggregateCounterChangedDuringMigration->value, $exception->getCode());
            self::assertStringContainsString('Stop all writers and rerun ecotone:event-store:migrate-aggregate-counters CountedSeat', $exception->getMessage());
        }

        self::assertSame(0, $this->counterOf($reader, $first));
        self::assertSame(7, $this->counterOf($reader, EventCriteria::tag('aggregate_CountedSeat', '{"venue":"hall/Łódź","number":"b,c"}')));
        self::assertSame(1, $this->counterOf($reader, EventCriteria::tag('aggregate_CountedSeat', '{"venue":"z","number":"2"}')));
        foreach (['2', '0'] as $expected) {
            $result = $ecotone->resultOfConsoleCommand('ecotone:event-store:migrate-aggregate-counters', ['aggregateType' => 'CountedSeat']);
            self::assertSame([['CountedSeat', $expected]], $result->rows);
        }
        $ecotone->sendCommandWithRouting('countedSeat.add', ['venue' => 'hall/Łódź', 'number' => 'b,c']);
        self::assertSame(8, $this->counterOf($reader, $first));
    }

    private function appendSeatCheck(FlowTestSupport $ecotone, string $value, int $expected, bool $bump = true): void
    {
        $ecotone->getGateway(EventStore::class)->appendTo(
            streamName: 'ecotone_event_stream',
            streamEvents: [Event::createWithType('seat.checked', ['seat' => $value])],
            appendCondition: AppendCondition::fromCapturedVersions([[
                'name' => 'aggregate_CountedSeat',
                'value' => $value,
                'expectedVersion' => $expected,
                'bumpedOnAppend' => $bump,
            ]]),
        );
    }

    private function storeCounters(FlowTestSupport $ecotone, ?int $old, ?int $ordered): void
    {
        foreach (['{"venue":"hall/Łódź","number":"b,c"}' => $old, '{"number":"b,c","venue":"hall/Łódź"}' => $ordered] as $value => $version) {
            if ($version === null) {
                continue;
            }

            for ($expected = 0; $expected < max(1, $version); ++$expected) {
                $this->appendSeatCheck(ecotone: $ecotone, value: $value, expected: $expected, bump: $version > 0);
            }
        }
    }

    public static function ordersOfTheIdentifiers(): iterable
    {
        yield 'declared order' => [['venue' => 'hall/Łódź', 'number' => 'b,c']];
        yield 'another order' => [['number' => 'b,c', 'venue' => 'hall/Łódź']];
    }

    #[DataProvider('ordersOfTheIdentifiers')]
    public function test_the_counter_stored_for_the_aggregate_is_the_same_whatever_order_the_identifiers_are_given_in(array $identifiers): void
    {
        $ecotone = $this->bootstrapWithDcb();
        $ecotone->sendCommandWithRouting('countedSeat.add', ['venue' => 'hall/Łódź', 'number' => 'b,c']);

        $ecotone->sendCommandWithRouting('countedSeat.reserve', metadata: ['aggregate.id' => $identifiers]);

        self::assertSame(2, $this->counterOf($ecotone, EventCriteria::tag('aggregate_CountedSeat', '{"number":"b,c","venue":"hall/Łódź"}')));
        self::assertSame(2, $this->counterOf($ecotone, EventCriteria::aggregate(CountedSeatForSeveralIdentifiersDbalTest::class, $identifiers)));
    }

    public function test_a_save_is_refused_when_the_aggregate_is_saved_by_another_application_after_it_was_loaded(): void
    {
        $ecotone = $this->bootstrapWithDcb();
        $otherApplication = $this->bootstrapWithDcb();
        $this->storeCounters(ecotone: $ecotone, old: 7, ordered: null);
        $ecotone->runConsoleCommand('ecotone:event-store:migrate-aggregate-counters', ['aggregateType' => 'CountedSeat']);
        $ecotone->sendCommandWithRouting('countedSeat.add', ['venue' => 'hall/Łódź', 'number' => 'b,c']);

        $this->expectException(ConcurrencyException::class);
        $this->expectExceptionMessage('{"number":"b,c","venue":"hall/Łódź"}');

        $ecotone->sendCommandWithRouting(
            'countedSeat.reserveAfter',
            fn () => $otherApplication->sendCommandWithRouting('countedSeat.reserve', metadata: ['aggregate.id' => ['number' => 'b,c', 'venue' => 'hall/Łódź']]),
            metadata: ['aggregate.id' => ['venue' => 'hall/Łódź', 'number' => 'b,c']],
        );
    }

    #[DataProvider('ordersOfTheIdentifiers')]
    public function test_a_decision_on_the_fetched_aggregate_is_refused_when_another_application_saves_it_meanwhile(array $identifiers): void
    {
        $ticketOffice = new class () {
            #[CommandHandler]
            public function sell(SellCountedSeatForSeveralIdentifiersDbalTest $command, #[Fetch('payload.seat')] CountedSeatForSeveralIdentifiersDbalTest $seat, SoldCountedSeatsForSeveralIdentifiersDbalTest $soldSeats): array
            {
                ($command->duringTheDecision)();

                return [new CountedSeatSoldForSeveralIdentifiersDbalTest('t-1')];
            }

            #[ConverterMethod]
            public function toArray(CountedSeatSoldForSeveralIdentifiersDbalTest $event): array
            {
                return ['ticketId' => $event->ticketId];
            }

            #[ConverterMethod]
            public function fromArray(array $event): CountedSeatSoldForSeveralIdentifiersDbalTest
            {
                return new CountedSeatSoldForSeveralIdentifiersDbalTest($event['ticketId']);
            }
        };
        $ecotone = $this->bootstrapWithDcb([SoldCountedSeatsForSeveralIdentifiersDbalTest::class, CountedSeatSoldForSeveralIdentifiersDbalTest::class, $ticketOffice::class], [$ticketOffice]);
        $otherApplication = $this->bootstrapWithDcb();
        $ecotone->sendCommandWithRouting('countedSeat.add', ['venue' => 'hall/Łódź', 'number' => 'b,c']);

        $this->expectException(DecisionModelConcurrencyException::class);
        $this->expectExceptionMessage('CountedSeat {"number":"b,c","venue":"hall/Łódź"} changed since it was loaded');

        $ecotone->sendCommand(new SellCountedSeatForSeveralIdentifiersDbalTest(
            seat: $identifiers,
            duringTheDecision: fn () => $otherApplication->sendCommandWithRouting('countedSeat.reserve', metadata: ['aggregate.id' => $identifiers]),
        ));
    }

    public function test_identifiers_too_long_for_the_counter_tag_are_refused_before_anything_is_stored(): void
    {
        $ecotone = $this->bootstrapWithDcb();

        try {
            $ecotone->sendCommandWithRouting('countedSeat.add', ['venue' => str_repeat('ż', 231), 'number' => '7']);
            self::fail('Expected identifiers longer than the counter tag to be refused');
        } catch (MessagingException $exception) {
            self::assertSame(EventSourcingErrorCode::TagValueTooLong, $exception->errorCode());
            self::assertSame(
                "Tag 'aggregate_CountedSeat' value cannot be longer than 255 characters, got 256. Tag the event with a shorter value, for example a hash or a UUID that stands for it. The value of a tag named 'aggregate_<aggregate type>' is the id of the aggregate, with several identifiers a JSON object of every identifier name and value: use shorter identifier values or shorter names of the #[Identifier] properties, or keep one #[Identifier] whose value stands for all of them, and the values themselves as plain properties.",
                $exception->getMessage(),
            );
        }
    }

    public function test_an_aggregate_without_a_value_for_one_of_its_identifiers_is_refused_and_not_counted(): void
    {
        $ecotone = $this->bootstrapWithDcb();

        try {
            $ecotone->sendCommandWithRouting('countedSeat.add', ['venue' => 'hall', 'number' => null]);
            self::fail('Expected an aggregate without one of its identifiers to be refused');
        } catch (MessagingException $exception) {
            self::assertSame(ModellingErrorCode::OneOfSeveralAggregateIdentifiersMissing, $exception->errorCode());
        }

        self::assertSame(0, $this->counterOf($ecotone, EventCriteria::tag('aggregate_CountedSeat', '{"number":"","venue":"hall"}')));
    }

    #[DataProvider('ordersOfTheIdentifiers')]
    public function test_a_boundary_on_an_aggregate_only_another_service_registers_fails_the_append_when_it_is_saved_during_the_decision(array $identifiers): void
    {
        $seats = $this->bootstrapWithDcb();
        $seats->sendCommandWithRouting('countedSeat.add', ['venue' => 'hall/Łódź', 'number' => 'b,c']);
        $ticketOffice = new class () {
            #[DecisionBoundary]
            public static function boundary(SellCountedSeatForSeveralIdentifiersDbalTest $command): EventCriteria
            {
                return EventCriteria::aggregate(CountedSeatForSeveralIdentifiersDbalTest::class, $command->seat);
            }

            #[CommandHandler]
            public function sell(SellCountedSeatForSeveralIdentifiersDbalTest $command): array
            {
                ($command->duringTheDecision)();

                return [new CountedSeatSoldForSeveralIdentifiersDbalTest('t-1')];
            }
        };
        $converter = new class () {
            #[ConverterMethod]
            public function toArray(CountedSeatSoldForSeveralIdentifiersDbalTest $event): array
            {
                return ['ticketId' => $event->ticketId];
            }

            #[ConverterMethod]
            public function fromArray(array $event): CountedSeatSoldForSeveralIdentifiersDbalTest
            {
                return new CountedSeatSoldForSeveralIdentifiersDbalTest($event['ticketId']);
            }
        };
        $shop = $this->bootstrapFlowTesting(
            classesToResolve: [$ticketOffice::class, CountedSeatSoldForSeveralIdentifiersDbalTest::class, $converter::class],
            containerOrAvailableServices: [self::getConnectionFactory(), $ticketOffice, $converter],
            extensionObjects: [DynamicConsistencyBoundaryConfiguration::createWithDefaults()],
            enabledModules: [ModulePackageList::DBAL_PACKAGE, ModulePackageList::EVENT_SOURCING_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );

        $this->expectException(DecisionModelConcurrencyException::class);

        $shop->sendCommand(new SellCountedSeatForSeveralIdentifiersDbalTest(
            seat: $identifiers,
            duringTheDecision: static fn () => $seats->sendCommandWithRouting('countedSeat.reserve', metadata: ['aggregate.id' => ['venue' => 'hall/Łódź', 'number' => 'b,c']]),
        ));
    }

    public static function oneOfTheIdentifiers(): iterable
    {
        yield 'plain value' => ['hall', 'one value was given without a name'];
        yield 'one entry' => [['number' => '7'], 'venue has no value'];
    }

    #[DataProvider('oneOfTheIdentifiers')]
    public function test_a_criterion_with_only_one_of_the_identifiers_is_refused(string|array $identifier, string $reason): void
    {
        $ecotone = $this->bootstrapWithDcb();

        try {
            $this->counterOf($ecotone, EventCriteria::aggregate(CountedSeatForSeveralIdentifiersDbalTest::class, $identifier));
            self::fail('Expected a criterion with only one of the identifiers to be refused');
        } catch (MessagingException $exception) {
            self::assertSame(ModellingErrorCode::OneOfSeveralAggregateIdentifiersMissing, $exception->errorCode());
            self::assertStringContainsString($reason, $exception->getMessage());
        }
    }

    private function counterOf(FlowTestSupport $ecotone, EventCriteria $criteria): int
    {
        return $ecotone->getGateway(EventStore::class)->loadByCriteria($criteria)->appendCondition->expectedTagVersions()[0]['expectedVersion'];
    }

    private function bootstrapWithDcb(array $classes = [], array $services = [], bool $registerSeat = true, bool $consoleTransaction = true, array $connections = [], array $extensions = [], bool $setup = true): FlowTestSupport
    {
        $converter = new #[MediaTypeConverter] class () implements Converter {
            public function matches(Type $sourceType, MediaType $sourceMediaType, Type $targetType, MediaType $targetMediaType): bool
            {
                return $sourceType->getTypeHint() === CountedSeatForSeveralIdentifiersDbalTest::class || $targetType->getTypeHint() === CountedSeatForSeveralIdentifiersDbalTest::class;
            }

            public function convert($source, Type $sourceType, MediaType $sourceMediaType, Type $targetType, MediaType $targetMediaType): string|CountedSeatForSeveralIdentifiersDbalTest
            {
                return $source instanceof CountedSeatForSeveralIdentifiersDbalTest
                    ? json_encode($source, JSON_THROW_ON_ERROR)
                    : new CountedSeatForSeveralIdentifiersDbalTest(...json_decode($source, associative: true, flags: JSON_THROW_ON_ERROR));
            }
        };

        return $this->bootstrapFlowTesting(
            classesToResolve: $registerSeat ? [CountedSeatForSeveralIdentifiersDbalTest::class, $converter::class, ...$classes] : [],
            containerOrAvailableServices: [...($connections ?: [self::getConnectionFactory()]), $converter, ...$services],
            extensionObjects: [
                DbalConfiguration::createWithDefaults()->withTransactionOnConsoleCommands($consoleTransaction)->withDocumentStore(enableDocumentStoreStateStoredRepository: true),
                DynamicConsistencyBoundaryConfiguration::createWithDefaults(),
                ...$extensions,
            ],
            enabledModules: [ModulePackageList::DBAL_PACKAGE, ModulePackageList::EVENT_SOURCING_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
            testConfiguration: TestConfiguration::createWithDefaults()->withDatabaseTablesSetUpOnBootstrap($setup),
        );
    }
}

final readonly class SellCountedSeatForSeveralIdentifiersDbalTest
{
    public function __construct(public array $seat, public Closure $duringTheDecision, #[EventTag('ticketId')] public string $ticketId = 't-1')
    {
    }
}

final readonly class CountedSeatSoldForSeveralIdentifiersDbalTest
{
    public function __construct(#[EventTag('ticketId')] public string $ticketId)
    {
    }
}

#[DecisionModel(tags: ['ticketId'])]
final class SoldCountedSeatsForSeveralIdentifiersDbalTest
{
    private int $sold = 0;

    #[Apply]
    public function whenSold(CountedSeatSoldForSeveralIdentifiersDbalTest $event): void
    {
        $this->sold++;
    }
}

#[Aggregate]
#[AggregateType('CountedSeat')]
final class CountedSeatForSeveralIdentifiersDbalTest
{
    public function __construct(
        #[Identifier] public readonly string $venue,
        #[Identifier] public readonly ?string $number,
        public bool $reserved = false,
    ) {
    }

    #[CommandHandler('countedSeat.add')]
    public static function add(array $command): self
    {
        return new self($command['venue'], $command['number']);
    }

    #[CommandHandler('countedSeat.reserve')]
    public function reserve(): void
    {
        $this->reserved = true;
    }

    #[CommandHandler('countedSeat.reserveAfter')]
    public function reserveAfter(Closure $anotherSave): void
    {
        $anotherSave();
        $this->reserved = true;
    }
}
