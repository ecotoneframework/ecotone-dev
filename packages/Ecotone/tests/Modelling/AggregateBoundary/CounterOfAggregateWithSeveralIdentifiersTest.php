<?php

declare(strict_types=1);

namespace Test\Ecotone\Modelling\AggregateBoundary;

use Ecotone\Api\Attribute\Aggregate;
use Ecotone\Api\Attribute\AggregateType;
use Ecotone\Api\Attribute\Apply;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\DecisionBoundary;
use Ecotone\Api\Attribute\DecisionModel;
use Ecotone\Api\Attribute\EventTag;
use Ecotone\Api\Attribute\Fetch;
use Ecotone\Api\Attribute\Identifier;
use Ecotone\Api\Attribute\Reference;
use Ecotone\Api\ErrorCode\ErrorCode;
use Ecotone\Api\ErrorCode\EventSourcingErrorCode;
use Ecotone\Api\ErrorCode\ModellingErrorCode;
use Ecotone\Api\EventSourcing\DecisionModelConcurrencyException;
use Ecotone\Api\EventSourcing\DynamicConsistencyBoundaryConfiguration;
use Ecotone\Api\EventSourcing\EventCriteria;
use Ecotone\Api\EventSourcing\EventStore;
use Ecotone\Api\Gateway\CommandBus;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Messaging\Config\ConfigurationException;
use Ecotone\Messaging\MessagingException;
use Ecotone\Test\LicenceTesting;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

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
final class CounterOfAggregateWithSeveralIdentifiersTest extends TestCase
{
    public static function ordersOfTheIdentifiers(): iterable
    {
        yield 'declared order' => [['venue' => 'hall/1', 'number' => 'b,c']];
        yield 'another order' => [['number' => 'b,c', 'venue' => 'hall/1']];
    }

    #[DataProvider('ordersOfTheIdentifiers')]
    public function test_the_counter_tag_is_the_same_whatever_order_the_identifiers_are_given_in(array $identifiers): void
    {
        $ecotone = $this->bootstrapWithDcb();
        $ecotone->sendCommandWithRouting('boundarySeat.add', ['venue' => 'hall/1', 'number' => 'b,c']);

        $ecotone->sendCommandWithRouting('boundarySeat.reserve', metadata: ['aggregate.id' => $identifiers]);

        $this->assertSame(2, $this->counterOf($ecotone, EventCriteria::tag('aggregate_BoundarySeat', '{"number":"b,c","venue":"hall/1"}')));
        $this->assertSame(2, $this->counterOf($ecotone, EventCriteria::aggregate(BoundarySeatForSeveralIdentifiersCounterTest::class, $identifiers)));
    }

    #[DataProvider('ordersOfTheIdentifiers')]
    public function test_a_handler_fetching_the_aggregate_fails_its_append_when_the_aggregate_is_saved_during_the_decision(array $identifiers): void
    {
        $ecotone = $this->bootstrapWithDcb();
        $ecotone->sendCommandWithRouting('boundarySeat.add', ['venue' => 'hall/1', 'number' => 'b,c']);

        $this->expectException(DecisionModelConcurrencyException::class);
        $this->expectExceptionMessage('BoundarySeat {"number":"b,c","venue":"hall/1"} changed since it was loaded');

        $ecotone->sendCommand(new SellTicketForFetchedSeatForSeveralIdentifiersCounterTest($identifiers));
    }

    #[DataProvider('ordersOfTheIdentifiers')]
    public function test_a_decision_boundary_on_the_aggregate_fails_the_append_when_the_aggregate_is_saved_during_the_decision(array $identifiers): void
    {
        $ecotone = $this->bootstrapWithDcb();
        $ecotone->sendCommandWithRouting('boundarySeat.add', ['venue' => 'hall/1', 'number' => 'b,c']);

        $this->expectException(DecisionModelConcurrencyException::class);
        $this->expectExceptionMessage('BoundarySeat {"number":"b,c","venue":"hall/1"} changed since it was loaded');

        $ecotone->sendCommand(new SellTicketWithinBoundaryForSeveralIdentifiersCounterTest($identifiers));
    }

    public function test_a_tag_value_over_255_characters_is_refused_naming_the_way_out(): void
    {
        $ecotone = $this->bootstrapWithDcb();

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage("Tag 'ticketId' value cannot be longer than 255 characters, got 256. Tag the event with a shorter value, for example a hash or a UUID that stands for it.");

        $ecotone->getGateway(EventStore::class)->appendTo('tickets', [new TicketSoldForSeveralIdentifiersCounterTest(str_repeat('ż', 256))]);
    }

    #[DataProvider('ordersOfTheIdentifiers')]
    public function test_a_combined_and_narrowed_criterion_finds_the_counter_of_the_aggregate_in_any_order(array $identifiers): void
    {
        $ecotone = $this->bootstrapWithDcb();
        $ecotone->sendCommandWithRouting('boundarySeat.add', ['venue' => 'hall/1', 'number' => 'b,c']);

        $criteria = EventCriteria::aggregate(BoundarySeatForSeveralIdentifiersCounterTest::class, $identifiers)
            ->ofTypes(TicketSoldForSeveralIdentifiersCounterTest::class)
            ->or(EventCriteria::tag('ticketId', 't-1'));

        $this->assertSame(1, $this->counterOf($ecotone, $criteria));
    }

    #[DataProvider('ordersOfTheIdentifiers')]
    public function test_a_boundary_on_an_aggregate_the_application_does_not_register_fails_the_append_when_it_is_saved_during_the_decision(array $identifiers): void
    {
        $ticketOffice = new class () {
            #[DecisionBoundary]
            public static function boundary(SellTicketWithinBoundaryForSeveralIdentifiersCounterTest $command): EventCriteria
            {
                return EventCriteria::aggregate(BoundarySeatForSeveralIdentifiersCounterTest::class, $command->seat);
            }

            #[CommandHandler]
            public function sell(SellTicketWithinBoundaryForSeveralIdentifiersCounterTest $command, #[Reference] EventStore $eventStore): array
            {
                $eventStore->appendTo('seats_of_another_service', [new SeatSavedForSeveralIdentifiersCounterTest('{"number":"b,c","venue":"hall/1"}')]);

                return [new TicketSoldForSeveralIdentifiersCounterTest('t-1')];
            }
        };
        $ecotone = $this->bootstrapWithoutTheAggregate($ticketOffice);

        $this->expectException(DecisionModelConcurrencyException::class);

        $ecotone->sendCommand(new SellTicketWithinBoundaryForSeveralIdentifiersCounterTest($identifiers));
    }

    public static function identifiersThatNameNoCounter(): iterable
    {
        $threePartSeat = new #[Aggregate] #[AggregateType('ThreePartSeat')] class () {
            #[Identifier]
            public string $venue;
            #[Identifier]
            public string $row;
            #[Identifier]
            public string $number;
        };
        $seatWithOneIdentifier = new #[Aggregate] #[AggregateType('SeatWithOneIdentifier')] class () {
            #[Identifier]
            public string $seatId;
        };

        yield 'one left out' => [$threePartSeat::class, ['number' => '7', 'venue' => 'hall'], ModellingErrorCode::OneOfSeveralAggregateIdentifiersMissing, 'has several identifiers (venue, row, number), and row has no value'];
        yield 'without names' => [BoundarySeatForSeveralIdentifiersCounterTest::class, ['hall', '7'], ModellingErrorCode::OneOfSeveralAggregateIdentifiersMissing, 'they have to be named, but were given as a list'];
        yield 'one not declared' => [BoundarySeatForSeveralIdentifiersCounterTest::class, ['number' => '7', 'venue' => 'hall', 'row' => 'A'], EventSourcingErrorCode::EventCriteriaAggregateIdentifierNotDeclared, 'EventCriteria::aggregate() was given row for ' . BoundarySeatForSeveralIdentifiersCounterTest::class . ', which declares the identifiers (venue, number). Give a value for each declared identifier under its own name and nothing else.'];
        yield 'one without a name besides all named' => [BoundarySeatForSeveralIdentifiersCounterTest::class, ['number' => '7', 'venue' => 'hall', 'A'], EventSourcingErrorCode::EventCriteriaAggregateIdentifierNotDeclared, 'EventCriteria::aggregate() was given one value without a name for ' . BoundarySeatForSeveralIdentifiersCounterTest::class . ', which declares the identifiers (venue, number). Give a value for each declared identifier under its own name and nothing else.'];
        yield 'two without a name and one not declared besides all named' => [BoundarySeatForSeveralIdentifiersCounterTest::class, ['number' => '7', 'venue' => 'hall', 'A', 'row' => 'B', 'C'], EventSourcingErrorCode::EventCriteriaAggregateIdentifierNotDeclared, 'EventCriteria::aggregate() was given row, 2 values without a name for '];
        yield 'one misspelled' => [BoundarySeatForSeveralIdentifiersCounterTest::class, ['numer' => '7', 'venue' => 'hall'], ModellingErrorCode::OneOfSeveralAggregateIdentifiersMissing, 'has several identifiers (venue, number), and number has no value'];
        yield 'none' => [BoundarySeatForSeveralIdentifiersCounterTest::class, [], ModellingErrorCode::OneOfSeveralAggregateIdentifiersMissing, 'and venue, number have no value'];
        yield 'none for a class with one identifier' => [$seatWithOneIdentifier::class, [], ModellingErrorCode::AggregateIdentifierValueMissing, 'EventCriteria::aggregate() was given an empty array for '];
        yield 'a map of several for a class with one identifier' => [$seatWithOneIdentifier::class, ['number' => '7', 'venue' => 'hall'], ModellingErrorCode::AggregateIdentifierIsArray, 'EventCriteria::aggregate() was given 2 values for '];
        yield 'class that cannot be loaded' => ['Shop\\UnknownSeat', ['number' => '7', 'venue' => 'hall'], EventSourcingErrorCode::EventCriteriaAggregateClassNotFound, 'EventCriteria::aggregate() cannot load the class Shop\\UnknownSeat, whose #[AggregateType] and identifiers name the counter tag. Pass the class of an aggregate this application can autoload; the class of an aggregate another service stores has to be installed here too.'];
    }

    #[DataProvider('identifiersThatNameNoCounter')]
    public function test_a_criterion_on_an_aggregate_the_application_does_not_register_is_refused_when_its_counter_cannot_be_named(string $aggregateClass, array $identifiers, ErrorCode $errorCode, string $message): void
    {
        $ecotone = $this->bootstrapWithoutTheAggregate(new class () {
        });

        try {
            $this->counterOf($ecotone, EventCriteria::aggregate($aggregateClass, $identifiers));
            $this->fail('Expected a criterion that names no counter to be refused');
        } catch (MessagingException $exception) {
            $this->assertSame($errorCode, $exception->errorCode());
            $this->assertStringContainsString($message, $exception->getMessage());
        }
    }

    public static function oneOfTheIdentifiers(): iterable
    {
        yield 'plain value' => ['hall/1', ModellingErrorCode::OneOfSeveralAggregateIdentifiersMissing, 'has several identifiers (venue, number), and they have to be named, but one value was given without a name, where nothing tells which identifier it belongs to.'];
        yield 'one entry without a name' => [['hall/1'], ModellingErrorCode::OneOfSeveralAggregateIdentifiersMissing, 'one value was given without a name'];
        yield 'one entry' => [['venue' => 'hall/1'], ModellingErrorCode::OneOfSeveralAggregateIdentifiersMissing, 'has several identifiers (venue, number), and number has no value'];
        yield 'one entry not declared' => [['row' => 'A'], ModellingErrorCode::OneOfSeveralAggregateIdentifiersMissing, 'has several identifiers (venue, number), and venue, number have no value'];
    }

    #[DataProvider('oneOfTheIdentifiers')]
    public function test_a_boundary_with_only_one_of_the_identifiers_is_refused(string|array $identifier, ErrorCode $errorCode, string $message): void
    {
        $ecotone = $this->bootstrapWithDcb();

        try {
            $ecotone->sendCommand(new SellTicketWithinBoundaryForSeveralIdentifiersCounterTest($identifier));
            $this->fail('Expected a boundary with only one of the identifiers to be refused');
        } catch (MessagingException $exception) {
            $this->assertSame($errorCode, $exception->errorCode());
            $this->assertStringContainsString($message, $exception->getMessage());
        }
    }

    #[DataProvider('oneOfTheIdentifiers')]
    public function test_a_narrowed_and_combined_criterion_with_only_one_of_the_identifiers_is_refused(string|array $identifier, ErrorCode $errorCode, string $message): void
    {
        $ecotone = $this->bootstrapWithDcb();
        $criteria = EventCriteria::tag('ticketId', 't-1')
            ->or(EventCriteria::aggregate(BoundarySeatForSeveralIdentifiersCounterTest::class, $identifier)->andTag('ticketId', 't-1')->ofTypes(TicketSoldForSeveralIdentifiersCounterTest::class)->afterTagSequence(0));

        try {
            $ecotone->getGateway(EventStore::class)->loadByCriteria($criteria);
            $this->fail('Expected a criterion with only one of the identifiers to be refused');
        } catch (MessagingException $exception) {
            $this->assertSame($errorCode, $exception->errorCode());
            $this->assertStringContainsString($message, $exception->getMessage());
        }
    }

    public static function textsOfAllIdentifiers(): iterable
    {
        yield 'alphabetical order' => ['{"number":"b,c","venue":"hall/1"}'];
        yield 'another order' => ['{"venue":"hall/1","number":"b,c"}'];
    }

    #[DataProvider('textsOfAllIdentifiers')]
    public function test_the_text_of_all_identifiers_is_taken_as_the_id_of_the_aggregate(string $aggregateId): void
    {
        $ecotone = $this->bootstrapWithDcb();
        $ecotone->sendCommandWithRouting('boundarySeat.add', ['venue' => 'hall/1', 'number' => 'b,c']);

        $this->assertSame(1, $this->counterOf($ecotone, EventCriteria::aggregate(BoundarySeatForSeveralIdentifiersCounterTest::class, $aggregateId)));
    }

    public static function identifierOfALocker(): iterable
    {
        yield 'plain value' => ['l-1'];
        yield 'named' => [['lockerId' => 'l-1']];
        yield 'under another name' => [['id' => 'l-1']];
    }

    #[DataProvider('identifierOfALocker')]
    public function test_an_aggregate_with_one_identifier_is_counted_under_its_value(string|array $identifier): void
    {
        $locker = $this->locker();
        $ecotone = $this->bootstrapWithLocker($locker);

        $ecotone->sendCommandWithRouting('locker.add');

        $this->assertSame(1, $this->counterOf($ecotone, EventCriteria::aggregate($locker::class, $identifier)));
    }

    public static function valuesThatAreNotOneIdentifier(): iterable
    {
        yield 'empty array' => [[], ModellingErrorCode::AggregateIdentifierValueMissing, 'which has one identifier (lockerId). Pass its value.'];
        yield 'list' => [['l-1', 'l-2'], ModellingErrorCode::AggregateIdentifierIsArray, 'EventCriteria::aggregate() was given 2 values for '];
        yield 'map' => [['lockerId' => 'l-1', 'hall' => 'h-1'], ModellingErrorCode::AggregateIdentifierIsArray, 'which has one identifier (lockerId). Pass the value of that identifier alone; to watch several aggregates, combine one criterion for each with or().'];
    }

    #[DataProvider('valuesThatAreNotOneIdentifier')]
    public function test_a_criterion_on_an_aggregate_with_one_identifier_given_none_or_several_is_refused(array $identifiers, ErrorCode $errorCode, string $message): void
    {
        $locker = $this->locker();
        $ecotone = $this->bootstrapWithLocker($locker);

        try {
            $this->counterOf($ecotone, EventCriteria::aggregate($locker::class, $identifiers));
            $this->fail('Expected a criterion without exactly one identifier to be refused');
        } catch (MessagingException $exception) {
            $this->assertSame($errorCode, $exception->errorCode());
            $this->assertStringContainsString($message, $exception->getMessage());
        }
    }

    private function locker(): object
    {
        return new #[Aggregate] #[AggregateType('Locker')] class () {
            #[Identifier]
            private string $lockerId = 'l-1';

            #[CommandHandler('locker.add')]
            public static function add(): self
            {
                return new self();
            }
        };
    }

    private function bootstrapWithLocker(object $locker): FlowTestSupport
    {
        return EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$locker::class],
            extensionObjects: [DynamicConsistencyBoundaryConfiguration::createWithDefaults()],
            enabledModules: [],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }

    private function bootstrapWithoutTheAggregate(object $ticketOffice): FlowTestSupport
    {
        return EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [TicketSoldForSeveralIdentifiersCounterTest::class, SeatSavedForSeveralIdentifiersCounterTest::class, $ticketOffice::class],
            containerOrAvailableServices: [$ticketOffice],
            extensionObjects: [DynamicConsistencyBoundaryConfiguration::createWithDefaults()],
            enabledModules: [],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }

    private function counterOf(FlowTestSupport $ecotone, EventCriteria $criteria): int
    {
        return $ecotone->getGateway(EventStore::class)->loadByCriteria($criteria)->appendCondition->expectedTagVersions()[0]['expectedVersion'];
    }

    private function bootstrapWithDcb(): FlowTestSupport
    {
        $ticketOffice = new class () {
            #[CommandHandler]
            public function sellForFetchedSeat(SellTicketForFetchedSeatForSeveralIdentifiersCounterTest $command, #[Fetch('payload.seat')] BoundarySeatForSeveralIdentifiersCounterTest $seat, SoldTicketsForSeveralIdentifiersCounterTest $soldTickets, #[Reference] CommandBus $commandBus): array
            {
                $commandBus->sendWithRouting('boundarySeat.reserve', metadata: ['aggregate.id' => ['venue' => $seat->venue, 'number' => $seat->number]]);

                return [new TicketSoldForSeveralIdentifiersCounterTest('t-1')];
            }

            #[DecisionBoundary]
            public static function boundary(SellTicketWithinBoundaryForSeveralIdentifiersCounterTest $command): EventCriteria
            {
                return EventCriteria::aggregate(BoundarySeatForSeveralIdentifiersCounterTest::class, $command->seat);
            }

            #[CommandHandler]
            public function sellWithinBoundary(SellTicketWithinBoundaryForSeveralIdentifiersCounterTest $command, #[Reference] CommandBus $commandBus): array
            {
                $commandBus->sendWithRouting('boundarySeat.reserve', metadata: ['aggregate.id' => ['venue' => 'hall/1', 'number' => 'b,c']]);

                return [new TicketSoldForSeveralIdentifiersCounterTest('t-1')];
            }
        };

        return EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [BoundarySeatForSeveralIdentifiersCounterTest::class, TicketSoldForSeveralIdentifiersCounterTest::class, SoldTicketsForSeveralIdentifiersCounterTest::class, $ticketOffice::class],
            containerOrAvailableServices: [$ticketOffice],
            extensionObjects: [DynamicConsistencyBoundaryConfiguration::createWithDefaults()],
            enabledModules: [],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }
}

final readonly class SellTicketForFetchedSeatForSeveralIdentifiersCounterTest
{
    public function __construct(public array $seat, public string $ticketId = 't-1')
    {
    }
}

final readonly class SellTicketWithinBoundaryForSeveralIdentifiersCounterTest
{
    public function __construct(public string|array $seat)
    {
    }
}

final readonly class SeatSavedForSeveralIdentifiersCounterTest
{
    public function __construct(#[EventTag('aggregate_BoundarySeat')] public string $seat)
    {
    }
}

final readonly class TicketSoldForSeveralIdentifiersCounterTest
{
    public function __construct(#[EventTag('ticketId')] public string $ticketId)
    {
    }
}

#[DecisionModel(tags: ['ticketId'])]
final class SoldTicketsForSeveralIdentifiersCounterTest
{
    private int $sold = 0;

    #[Apply]
    public function whenSold(TicketSoldForSeveralIdentifiersCounterTest $event): void
    {
        $this->sold++;
    }
}

#[Aggregate]
#[AggregateType('BoundarySeat')]
final class BoundarySeatForSeveralIdentifiersCounterTest
{
    public bool $reserved = false;

    private function __construct(
        #[Identifier] public string $venue,
        #[Identifier] public string $number,
    ) {
    }

    #[CommandHandler('boundarySeat.add')]
    public static function add(array $command): self
    {
        return new self($command['venue'], $command['number']);
    }

    #[CommandHandler('boundarySeat.reserve')]
    public function reserve(): void
    {
        $this->reserved = true;
    }
}
