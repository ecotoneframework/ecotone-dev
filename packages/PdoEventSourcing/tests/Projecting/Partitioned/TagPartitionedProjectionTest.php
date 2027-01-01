<?php

declare(strict_types=1);

namespace Test\Ecotone\EventSourcing\Projecting\Partitioned;

use Ecotone\Api\Attribute\Apply;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Converter;
use Ecotone\Api\Attribute\DecisionModel;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\EventTag;
use Ecotone\Api\Attribute\InternalHandler;
use Ecotone\Api\Attribute\NamedEvent;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\EventSourcing\DynamicConsistencyBoundaryConfiguration;
use Ecotone\Api\EventSourcing\Event;
use Ecotone\Api\EventSourcing\EventCriteria;
use Ecotone\Api\EventSourcing\EventSourcingConfiguration;
use Ecotone\Api\EventSourcing\EventStore;
use Ecotone\Api\ExtensionObject\DistributedServiceMap;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\MediaType;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\ExtensionObject\TestConfiguration;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Projecting\FromTaggedStream;
use Ecotone\Api\Projecting\Partitioned;
use Ecotone\Api\Projecting\PartitionTagValue;
use Ecotone\Api\Projecting\Projection;
use Ecotone\Api\Projecting\ProjectionDelete;
use Ecotone\Api\Projecting\ProjectionExecution;
use Ecotone\Api\Projecting\ProjectionReset;
use Ecotone\Api\Projecting\ProjectionState;
use Ecotone\Api\Projecting\ProjectionStateGateway;
use Ecotone\Api\Pulse\PulseConfiguration;
use Ecotone\Test\LicenceTesting;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Test\Ecotone\EventSourcing\Projecting\ProjectingTestCase;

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
final class TagPartitionedProjectionTest extends ProjectingTestCase
{
    public static function implementations(): iterable
    {
        yield 'in-memory' => ['in-memory'];
        yield 'in-memory-without-event-sourcing-module' => ['in-memory-without-event-sourcing-module'];
        yield 'dbal' => ['dbal'];
        yield 'dbal-manager-registry' => ['dbal-manager-registry'];
    }

    #[DataProvider('implementations')]
    public function test_a_projection_partitioned_by_a_tag_keeps_its_state_per_value_of_the_tag(string $implementation): void
    {
        $projection = $this->concertSeatsProjection();
        $ecotone = $this->bootstrap($implementation, [$projection]);

        $ecotone->sendCommand(new ReserveSeatForTaggedProjection('concert-1', 'A1'));
        $ecotone->sendCommand(new ReserveSeatForTaggedProjection('concert-2', 'B1'));
        $ecotone->sendCommand(new ReserveSeatForTaggedProjection('concert-1', 'A2'));

        self::assertSame(['concert-1' => ['A1', 'A2'], 'concert-2' => ['B1']], $ecotone->sendQueryWithRouting('concert.reservedSeats'));
        self::assertSame(['concert-1' => 2, 'concert-2' => 1], $ecotone->sendQueryWithRouting('concert.reservationsCountedInState'));
    }

    #[DataProvider('implementations')]
    public function test_a_partition_longer_than_one_loading_batch_is_rebuilt_page_by_page(string $implementation): void
    {
        $projection = $this->concertSeatsProjection();
        $ecotone = $this->bootstrap($implementation, [$projection]);
        foreach (['A1', 'A2', 'A3', 'A4', 'A5'] as $seatId) {
            $ecotone->sendCommand(new ReserveSeatForTaggedProjection('concert-1', $seatId));
        }

        $ecotone->runConsoleCommand('ecotone:projection:rebuild', ['name' => 'concert_seats']);

        self::assertSame(['concert-1' => ['A1', 'A2', 'A3', 'A4', 'A5']], $ecotone->sendQueryWithRouting('concert.reservedSeats'));
        self::assertSame(['concert-1' => 5], $ecotone->sendQueryWithRouting('concert.reservationsCountedInState'));
    }

    #[DataProvider('implementations')]
    public function test_triggering_a_deleted_projection_replays_every_value_of_the_tag(string $implementation): void
    {
        $projection = $this->concertSeatsProjection();
        $ecotone = $this->bootstrap($implementation, [$projection]);
        $ecotone->sendCommand(new ReserveSeatForTaggedProjection('concert-1', 'A1'));
        $ecotone->sendCommand(new ReserveSeatForTaggedProjection('concert-2', 'B1'));
        $ecotone->sendCommand(new ReserveSeatForTaggedProjection('concert-1', 'A2'));

        $ecotone->deleteProjection('concert_seats');
        self::assertSame([], $ecotone->sendQueryWithRouting('concert.reservedSeats'));

        $ecotone->initializeProjection('concert_seats')->triggerProjection('concert_seats');

        self::assertSame(['concert-1' => ['A1', 'A2'], 'concert-2' => ['B1']], $ecotone->sendQueryWithRouting('concert.reservedSeats'));
        self::assertSame(['concert-1' => 2, 'concert-2' => 1], $ecotone->sendQueryWithRouting('concert.reservationsCountedInState'));
    }

    #[DataProvider('implementations')]
    public function test_an_event_carrying_several_values_of_the_tag_reaches_each_of_their_partitions_once(string $implementation): void
    {
        $projection = $this->concertSeatsProjection();
        $ecotone = $this->bootstrap($implementation, [$projection]);

        $ecotone->sendCommand(new ReserveSeatForTaggedProjection('concert-1', 'A1'));
        $ecotone->sendCommand(new SellFestivalPassForTaggedProjection('concert-1', ['concert-1', 'concert-2'], 'pass-1'));

        self::assertSame(['concert-1' => ['A1', 'pass-1'], 'concert-2' => ['pass-1']], $ecotone->sendQueryWithRouting('concert.reservedSeats'));
        self::assertSame(['concert-1' => 2, 'concert-2' => 1], $ecotone->sendQueryWithRouting('concert.reservationsCountedInState'));
    }

    #[DataProvider('implementations')]
    public function test_rebuilding_resets_and_replays_each_value_of_the_tag_on_its_own(string $implementation): void
    {
        $projection = $this->concertSeatsProjection();
        $ecotone = $this->bootstrap($implementation, [$projection]);
        $ecotone->sendCommand(new ReserveSeatForTaggedProjection('concert-1', 'A1'));
        $ecotone->sendCommand(new ReserveSeatForTaggedProjection('concert-2', 'B1'));
        $ecotone->sendCommand(new SellFestivalPassForTaggedProjection('concert-2', ['concert-1', 'concert-2'], 'pass-1'));

        $ecotone->runConsoleCommand('ecotone:projection:rebuild', ['name' => 'concert_seats']);

        self::assertSame(['concert-1' => ['A1', 'pass-1'], 'concert-2' => ['B1', 'pass-1']], $ecotone->sendQueryWithRouting('concert.reservedSeats'));
        self::assertSame(['concert-1' => 2, 'concert-2' => 2], $ecotone->sendQueryWithRouting('concert.reservationsCountedInState'));
        self::assertSame(['concert-1', 'concert-2'], $ecotone->sendQueryWithRouting('concert.resetConcerts'));
    }

    #[DataProvider('implementations')]
    public function test_backfilling_a_deleted_projection_projects_every_value_of_the_tag(string $implementation): void
    {
        $projection = $this->concertSeatsProjection();
        $ecotone = $this->bootstrap($implementation, [$projection]);
        $ecotone->sendCommand(new ReserveSeatForTaggedProjection('concert-1', 'A1'));
        $ecotone->sendCommand(new ReserveSeatForTaggedProjection('concert-2', 'B1'));
        $ecotone->deleteProjection('concert_seats');

        $ecotone->initializeProjection('concert_seats');
        $ecotone->runConsoleCommand('ecotone:projection:backfill', ['name' => 'concert_seats']);

        self::assertSame(['concert-1' => ['A1'], 'concert-2' => ['B1']], $ecotone->sendQueryWithRouting('concert.reservedSeats'));
    }

    #[DataProvider('implementations')]
    public function test_an_asynchronous_projection_partitioned_by_a_tag_projects_once_its_channel_runs(string $implementation): void
    {
        $seats = $this->concertSeatsProjection();
        $sales = $this->concertSalesProjection();
        $ecotone = $this->bootstrap(
            $implementation,
            [$seats, $sales],
            [SimpleMessageChannelBuilder::createQueueChannel('concert_projections', conversionMediaType: MediaType::createApplicationXPHPSerialized())],
        );

        $ecotone->sendCommand(new ReserveSeatForTaggedProjection('concert-1', 'A1'));
        $ecotone->sendCommand(new SellFestivalPassForTaggedProjection('concert-1', ['concert-1', 'concert-2'], 'pass-1'));

        self::assertSame(['concert-1' => ['A1', 'pass-1'], 'concert-2' => ['pass-1']], $ecotone->sendQueryWithRouting('concert.reservedSeats'));
        self::assertSame([], $ecotone->sendQueryWithRouting('concert.sales'));

        $ecotone->run('concert_projections', ExecutionPollingMetadata::createWithFinishWhenNoMessages()->withExecutionTimeLimitInMilliseconds(10000));

        self::assertSame(['concert-1' => 2, 'concert-2' => 1], $ecotone->sendQueryWithRouting('concert.sales'));
    }

    #[DataProvider('implementations')]
    public function test_a_named_event_and_a_plain_class_event_of_one_tag_value_are_both_projected_live_and_on_rebuild(string $implementation): void
    {
        $projection = new #[Projection('concert_upgrades'), FromTaggedStream('concert'), Partitioned] class () {
            public array $seats = [];

            #[EventHandler]
            public function whenReserved(SeatReservedForTaggedProjection $event): void
            {
                $this->seats[$event->concertId][] = 'reserved ' . $event->seatId;
            }

            #[EventHandler]
            public function whenUpgraded(SeatUpgradedForTaggedProjection $event): void
            {
                $this->seats[$event->concertId][] = 'upgraded ' . $event->seatId;
            }

            #[QueryHandler('concert.upgrades')]
            public function upgrades(): array
            {
                ksort($this->seats);

                return $this->seats;
            }

            #[ProjectionReset]
            public function reset(#[PartitionTagValue] string $concertId): void
            {
                unset($this->seats[$concertId]);
            }
        };
        $ecotone = $this->bootstrap($implementation, [$projection]);

        $ecotone->sendCommand(new ReserveSeatForTaggedProjection('concert-1', 'A1'));
        $ecotone->sendCommand(new UpgradeSeatForTaggedProjection('concert-1', 'A1'));
        $ecotone->sendCommand(new UpgradeSeatForTaggedProjection('concert-2', 'B1'));

        self::assertSame(['concert-1' => ['reserved A1', 'upgraded A1'], 'concert-2' => ['upgraded B1']], $ecotone->sendQueryWithRouting('concert.upgrades'));

        $ecotone->runConsoleCommand('ecotone:projection:rebuild', ['name' => 'concert_upgrades']);

        self::assertSame(['concert-1' => ['reserved A1', 'upgraded A1'], 'concert-2' => ['upgraded B1']], $ecotone->sendQueryWithRouting('concert.upgrades'));
    }

    #[DataProvider('implementations')]
    public function test_loading_a_tag_value_narrowed_to_the_class_of_a_named_event_returns_that_event(string $implementation): void
    {
        $ecotone = $this->bootstrap($implementation, []);
        $ecotone->sendCommand(new ReserveSeatForTaggedProjection('concert-1', 'A1'));
        $ecotone->sendCommand(new UpgradeSeatForTaggedProjection('concert-1', 'A1'));

        $events = $ecotone->getGateway(EventStore::class)->loadByCriteria(EventCriteria::tag('concert', 'concert-1')->ofTypes(SeatUpgradedForTaggedProjection::class))->events;

        self::assertEquals([new SeatUpgradedForTaggedProjection('concert-1', 'A1')], array_map(static fn (Event $event): object => $event->getPayload(), $events));
    }

    #[DataProvider('implementations')]
    public function test_a_handler_typed_on_a_concrete_parent_receives_a_named_event_extending_it_live_and_on_rebuild(string $implementation): void
    {
        $projection = new #[Projection('concert_changes'), FromTaggedStream('concert'), Partitioned] class () {
            private array $changes = [];

            #[EventHandler]
            public function whenChanged(SeatChangedForTaggedProjection $event): void
            {
                $this->changes[] = $event;
            }

            #[QueryHandler('concert.changes')]
            public function changes(): array
            {
                return $this->changes;
            }

            #[ProjectionReset]
            public function reset(): void
            {
                $this->changes = [];
            }
        };
        $ecotone = $this->bootstrap($implementation, [$projection]);

        $ecotone->sendCommand(new ReserveSeatForTaggedProjection('concert-1', 'A1'));
        $ecotone->sendCommand(new UpgradeSeatForTaggedProjection('concert-1', 'A1'));
        self::assertEquals([new SeatUpgradedForTaggedProjection('concert-1', 'A1')], $ecotone->sendQueryWithRouting('concert.changes'));

        $ecotone->runConsoleCommand('ecotone:projection:rebuild', ['name' => 'concert_changes']);
        self::assertEquals([new SeatUpgradedForTaggedProjection('concert-1', 'A1')], $ecotone->sendQueryWithRouting('concert.changes'));
    }

    #[DataProvider('implementations')]
    public function test_a_handler_typed_on_an_interface_receives_each_event_of_it_carrying_the_tag_live_and_on_rebuild(string $implementation): void
    {
        $projection = new #[Projection('concert_sales'), FromTaggedStream('concert'), Partitioned] class () {
            private array $sales = [];

            #[EventHandler]
            public function whenSold(SaleForTaggedProjection $event, #[PartitionTagValue] string $concertId): void
            {
                $this->sales[$concertId][] = $event::class;
            }

            #[QueryHandler('concert.sales')]
            public function sales(): array
            {
                return $this->sales;
            }

            #[ProjectionReset]
            public function reset(#[PartitionTagValue] string $concertId): void
            {
                unset($this->sales[$concertId]);
            }
        };
        $ecotone = $this->bootstrap($implementation, [$projection]);
        $expected = ['concert-1' => [SeatReservedForTaggedProjection::class, FestivalPassSoldForTaggedProjection::class], 'concert-2' => [FestivalPassSoldForTaggedProjection::class]];

        $ecotone->sendCommand(new ReserveSeatForTaggedProjection('concert-1', 'A1'));
        $ecotone->sendCommand(new ReleaseSeatForTaggedProjection('concert-1', 'A1'));
        $ecotone->sendCommand(new SellFestivalPassForTaggedProjection(concertId: 'concert-1', concertIds: ['concert-1', 'concert-2'], passId: 'pass-1'));
        self::assertEquals($expected, $ecotone->sendQueryWithRouting('concert.sales'));

        $ecotone->runConsoleCommand('ecotone:projection:rebuild', ['name' => 'concert_sales']);
        self::assertEquals($expected, $ecotone->sendQueryWithRouting('concert.sales'));
    }

    public static function implementationsWhoseEventsOutliveTheApplication(): iterable
    {
        yield 'dbal' => ['dbal'];
        yield 'dbal-manager-registry' => ['dbal-manager-registry'];
    }

    #[DataProvider('implementationsWhoseEventsOutliveTheApplication')]
    public function test_a_handler_routed_by_an_event_name_no_class_of_the_application_declares_projects_the_stored_events_of_that_name_when_triggered_and_on_rebuild(string $implementation): void
    {
        $writer = $this->bootstrap($implementation, []);
        $writer->sendCommand(new UpgradeSeatForTaggedProjection('concert-1', 'A1'));
        $writer->sendCommand(new UpgradeSeatForTaggedProjection('concert-2', 'B1'));
        $writer->sendCommand(new UpgradeSeatForTaggedProjection('concert-1', 'A2'));

        $projection = new #[Projection('concert_upgrades_by_name'), FromTaggedStream('concert'), Partitioned] class () {
            public array $seats = [];

            #[EventHandler('tagged_projection.seat_upgraded')]
            public function whenUpgraded(array $event): void
            {
                $this->seats[$event['concertId']][] = $event['seatId'];
            }

            #[QueryHandler('concert.upgradesByName')]
            public function upgrades(): array
            {
                ksort($this->seats);

                return $this->seats;
            }

            #[ProjectionReset]
            public function reset(#[PartitionTagValue] string $concertId): void
            {
                unset($this->seats[$concertId]);
            }
        };
        $reader = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [SeatReservedForTaggedProjection::class],
            containerOrAvailableServices: [$projection, DbalConnectionFactory::class => self::getConnectionFactory(isRegistry: $implementation === 'dbal-manager-registry')],
            extensionObjects: [DynamicConsistencyBoundaryConfiguration::createWithDefaults(), EventSourcingConfiguration::createWithDefaults()],
            enabledModules: [ModulePackageList::DBAL_PACKAGE, ModulePackageList::EVENT_SOURCING_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );

        $reader->initializeProjection('concert_upgrades_by_name')->triggerProjection('concert_upgrades_by_name');

        self::assertSame(['concert-1' => ['A1', 'A2'], 'concert-2' => ['B1']], $reader->sendQueryWithRouting('concert.upgradesByName'));

        $reader->runConsoleCommand('ecotone:projection:rebuild', ['name' => 'concert_upgrades_by_name']);

        self::assertSame(['concert-1' => ['A1', 'A2'], 'concert-2' => ['B1']], $reader->sendQueryWithRouting('concert.upgradesByName'));
    }

    public static function implementationsWithEventSourcingModule(): iterable
    {
        yield 'in-memory' => ['in-memory'];
        yield 'dbal' => ['dbal'];
    }

    #[DataProvider('implementationsWithEventSourcingModule')]
    public function test_a_projection_state_gateway_reads_the_state_of_one_value_of_the_tag(string $implementation): void
    {
        $projection = $this->concertSeatsProjection();
        $ecotone = $this->bootstrap($implementation, [$projection], classesToResolve: [ConcertReservationsStateForTaggedProjection::class]);

        $ecotone->sendCommand(new ReserveSeatForTaggedProjection('concert-1', 'A1'));
        $ecotone->sendCommand(new ReserveSeatForTaggedProjection('concert-1', 'A2'));
        $ecotone->sendCommand(new ReserveSeatForTaggedProjection('concert-2', 'B1'));

        $state = $ecotone->getGateway(ConcertReservationsStateForTaggedProjection::class);
        self::assertSame(['reservations' => 2], $state->forConcert('concert-1'));
        self::assertSame(['reservations' => 1], $state->forConcert('concert-2'));
        self::assertSame([], $state->forConcert('concert-404'));
    }

    #[DataProvider('implementations')]
    public function test_resetting_one_of_two_projections_over_a_tag_leaves_the_other_untouched(string $implementation): void
    {
        $seats = $this->concertSeatsProjection();
        $sales = $this->concertSalesProjection();
        $ecotone = $this->bootstrap($implementation, [$seats, $sales], [SimpleMessageChannelBuilder::createQueueChannel('concert_projections')]);
        $ecotone->sendCommand(new ReserveSeatForTaggedProjection('concert-1', 'A1'));
        $ecotone->sendCommand(new ReserveSeatForTaggedProjection('concert-2', 'B1'));
        $ecotone->run('concert_projections', ExecutionPollingMetadata::createWithFinishWhenNoMessages()->withExecutionTimeLimitInMilliseconds(10000));

        $ecotone->resetProjection('concert_sales');

        self::assertSame(['concert-1' => 1, 'concert-2' => 1], $ecotone->sendQueryWithRouting('concert.sales'));
        self::assertSame(['concert-1' => ['A1'], 'concert-2' => ['B1']], $ecotone->sendQueryWithRouting('concert.reservedSeats'));
        self::assertSame([], $ecotone->sendQueryWithRouting('concert.resetConcerts'));
    }

    #[DataProvider('implementations')]
    public function test_pulse_reports_the_partitions_of_a_tag_partitioned_projection_and_rebuilds_it(string $implementation): void
    {
        $pulse = new class () {
            public array $snapshots = [];

            #[InternalHandler('ecotone.pulse.snapshot_received')]
            public function received(string $snapshot): void
            {
                $this->snapshots[] = $snapshot;
            }
        };
        $channels = [
            SimpleMessageChannelBuilder::createQueueChannel('concert_service_channel'),
            SimpleMessageChannelBuilder::createQueueChannel('pulse_channel'),
            SimpleMessageChannelBuilder::createQueueChannel('concert_projections'),
        ];
        $sales = $this->concertSalesProjection();
        $concertService = $this->bootstrap($implementation, [$sales], [
            ...$channels,
            DistributedServiceMap::initialize()->withCommandMapping(targetServiceName: 'ecotone_pulse', channelName: 'pulse_channel'),
            ServiceConfiguration::createWithDefaults()->withServiceName('concert_service'),
            PulseConfiguration::createWithDefaults('ecotone_pulse'),
        ]);
        $pulseService = EcotoneLite::bootstrapFlowTesting(
            containerOrAvailableServices: [$pulse],
            extensionObjects: [
                ...$channels,
                DistributedServiceMap::initialize()->withCommandMapping(targetServiceName: 'concert_service', channelName: 'concert_service_channel'),
                ServiceConfiguration::createWithDefaults()->withServiceName('ecotone_pulse'),
            ],
            enabledModules: [],
            licenceKey: LicenceTesting::VALID_LICENCE,
            testConfiguration: TestConfiguration::createWithDefaults()->withDefaultInstantRetries(false),
        );
        $askPulse = function (string $routingKey, string $payload) use ($pulse, $pulseService, $concertService): array {
            $pulseService->getDistributedBus()->sendMessage('concert_service', $routingKey, $payload, MediaType::APPLICATION_JSON, replyRoutingKey: 'ecotone.pulse.snapshot_received');
            $concertService->run('concert_service_channel', ExecutionPollingMetadata::createWithFinishWhenNoMessages()->withExecutionTimeLimitInMilliseconds(10000));
            $pulseService->run('pulse_channel', ExecutionPollingMetadata::createWithFinishWhenNoMessages()->withExecutionTimeLimitInMilliseconds(10000));

            return json_decode(array_pop($pulse->snapshots), true, flags: JSON_THROW_ON_ERROR);
        };

        $concertService->sendCommand(new ReserveSeatForTaggedProjection('concert-1', 'A1'));
        $concertService->sendCommand(new ReserveSeatForTaggedProjection('concert-2', 'B1'));
        $behind = $askPulse('ecotone.pulse.snapshot', '{}')['projections'][0];
        $concertService->run('concert_projections', ExecutionPollingMetadata::createWithFinishWhenNoMessages()->withExecutionTimeLimitInMilliseconds(10000));
        $caughtUp = $askPulse('ecotone.pulse.snapshot', '{}')['projections'][0];

        self::assertSame(['concert_sales', true], [$behind['name'], $behind['partitioned']]);
        self::assertSame(['total' => 2, 'inspected' => 2, 'behind' => 2, 'atLeast' => false], $behind['partitions']);
        self::assertSame(['total' => 2, 'inspected' => 2, 'behind' => 0, 'atLeast' => false], $caughtUp['partitions']);

        $askPulse('ecotone.pulse.projections.rebuild', json_encode(['projection' => 'concert_sales'], JSON_THROW_ON_ERROR));

        self::assertSame(['concert-1' => 1, 'concert-2' => 1], $concertService->sendQueryWithRouting('concert.sales'));
    }

    private function concertSalesProjection(): object
    {
        return new #[Projection('concert_sales'), FromTaggedStream('concert'), Partitioned, Asynchronous('concert_projections')] class () {
            public array $sales = [];

            #[EventHandler]
            public function whenReserved(SeatReservedForTaggedProjection $event, #[PartitionTagValue] string $concertId): void
            {
                $this->sales[$concertId] = ($this->sales[$concertId] ?? 0) + 1;
            }

            #[EventHandler]
            public function whenPassSold(FestivalPassSoldForTaggedProjection $event, #[PartitionTagValue] string $concertId): void
            {
                $this->sales[$concertId] = ($this->sales[$concertId] ?? 0) + 1;
            }

            #[QueryHandler('concert.sales')]
            public function sales(): array
            {
                ksort($this->sales);

                return $this->sales;
            }

            #[ProjectionReset]
            public function reset(#[PartitionTagValue] string $concertId): void
            {
                unset($this->sales[$concertId]);
            }

            #[ProjectionDelete]
            public function delete(): void
            {
                $this->sales = [];
            }
        };
    }

    private function concertSeatsProjection(): object
    {
        return new #[Projection('concert_seats'), FromTaggedStream('concert'), Partitioned, ProjectionExecution(eventLoadingBatchSize: 2)] class () {
            public array $reservedSeats = [];
            public array $reservationsCountedInState = [];
            public array $resetConcerts = [];

            #[EventHandler]
            public function whenReserved(SeatReservedForTaggedProjection $event, #[ProjectionState] array $state = []): array
            {
                $this->reservedSeats[$event->concertId][] = $event->seatId;
                $state['reservations'] = ($state['reservations'] ?? 0) + 1;
                $this->reservationsCountedInState[$event->concertId] = $state['reservations'];

                return $state;
            }

            #[EventHandler]
            public function whenReleased(SeatReleasedForTaggedProjection $event, #[ProjectionState] array $state = []): array
            {
                $this->reservedSeats[$event->concertId] = array_values(array_diff($this->reservedSeats[$event->concertId] ?? [], [$event->seatId]));
                $state['reservations'] = ($state['reservations'] ?? 0) - 1;
                $this->reservationsCountedInState[$event->concertId] = $state['reservations'];

                return $state;
            }

            #[EventHandler]
            public function whenPassSold(FestivalPassSoldForTaggedProjection $event, #[PartitionTagValue] string $concertId, #[ProjectionState] array $state = []): array
            {
                $this->reservedSeats[$concertId][] = $event->passId;
                $state['reservations'] = ($state['reservations'] ?? 0) + 1;
                $this->reservationsCountedInState[$concertId] = $state['reservations'];

                return $state;
            }

            #[QueryHandler('concert.resetConcerts')]
            public function resetConcerts(): array
            {
                sort($this->resetConcerts);

                return $this->resetConcerts;
            }

            #[QueryHandler('concert.reservedSeats')]
            public function reservedSeats(): array
            {
                ksort($this->reservedSeats);

                return $this->reservedSeats;
            }

            #[QueryHandler('concert.reservationsCountedInState')]
            public function reservationsCountedInState(): array
            {
                ksort($this->reservationsCountedInState);

                return $this->reservationsCountedInState;
            }

            #[ProjectionReset]
            public function reset(#[PartitionTagValue] string $concertId): void
            {
                $this->resetConcerts[] = $concertId;
                unset($this->reservedSeats[$concertId], $this->reservationsCountedInState[$concertId]);
            }

            #[ProjectionDelete]
            public function delete(): void
            {
                $this->reservedSeats = [];
                $this->reservationsCountedInState = [];
            }
        };
    }

    private function bootstrap(string $implementation, array $projections, array $extensionObjects = [], array $classesToResolve = []): FlowTestSupport
    {
        $seatReservations = new class () {
            #[CommandHandler]
            public function reserve(ReserveSeatForTaggedProjection $command, ConcertSeatingForTaggedProjection $concert): array
            {
                if ($concert->isTaken($command->seatId)) {
                    throw new RuntimeException("Seat {$command->seatId} of {$command->concertId} is already taken");
                }

                return [new SeatReservedForTaggedProjection($command->concertId, $command->seatId)];
            }

            #[CommandHandler]
            public function sellPass(SellFestivalPassForTaggedProjection $command, ConcertSeatingForTaggedProjection $concert): array
            {
                return [new FestivalPassSoldForTaggedProjection($command->concertIds, $command->passId)];
            }

            #[CommandHandler]
            public function upgrade(UpgradeSeatForTaggedProjection $command, ConcertSeatingForTaggedProjection $concert): array
            {
                return [new SeatUpgradedForTaggedProjection($command->concertId, $command->seatId)];
            }

            #[CommandHandler]
            public function release(ReleaseSeatForTaggedProjection $command, ConcertSeatingForTaggedProjection $concert): array
            {
                return $concert->isTaken($command->seatId) ? [new SeatReleasedForTaggedProjection($command->concertId, $command->seatId)] : [];
            }
        };
        $converter = new class () {
            #[Converter]
            public function fromReserved(SeatReservedForTaggedProjection $event): array
            {
                return ['concertId' => $event->concertId, 'seatId' => $event->seatId];
            }

            #[Converter]
            public function toReserved(array $event): SeatReservedForTaggedProjection
            {
                return new SeatReservedForTaggedProjection($event['concertId'], $event['seatId']);
            }

            #[Converter]
            public function fromPassSold(FestivalPassSoldForTaggedProjection $event): array
            {
                return ['concertIds' => $event->concertIds, 'passId' => $event->passId];
            }

            #[Converter]
            public function toPassSold(array $event): FestivalPassSoldForTaggedProjection
            {
                return new FestivalPassSoldForTaggedProjection($event['concertIds'], $event['passId']);
            }

            #[Converter]
            public function fromUpgraded(SeatUpgradedForTaggedProjection $event): array
            {
                return ['concertId' => $event->concertId, 'seatId' => $event->seatId];
            }

            #[Converter]
            public function toUpgraded(array $event): SeatUpgradedForTaggedProjection
            {
                return new SeatUpgradedForTaggedProjection($event['concertId'], $event['seatId']);
            }

            #[Converter]
            public function fromReleased(SeatReleasedForTaggedProjection $event): array
            {
                return ['concertId' => $event->concertId, 'seatId' => $event->seatId];
            }

            #[Converter]
            public function toReleased(array $event): SeatReleasedForTaggedProjection
            {
                return new SeatReleasedForTaggedProjection($event['concertId'], $event['seatId']);
            }
        };

        $classesToResolve = [
            ...array_map(fn (object $projection): string => $projection::class, $projections),
            $seatReservations::class,
            $converter::class,
            ConcertSeatingForTaggedProjection::class,
            SeatReservedForTaggedProjection::class,
            SeatReleasedForTaggedProjection::class,
            SeatUpgradedForTaggedProjection::class,
            FestivalPassSoldForTaggedProjection::class,
            ...$classesToResolve,
        ];
        $services = [...$projections, $seatReservations, $converter];

        if ($implementation === 'in-memory-without-event-sourcing-module') {
            return EcotoneLite::bootstrapFlowTesting(
                classesToResolve: $classesToResolve,
                containerOrAvailableServices: $services,
                extensionObjects: [DynamicConsistencyBoundaryConfiguration::createWithDefaults(), ...$extensionObjects],
                licenceKey: LicenceTesting::VALID_LICENCE,
                testConfiguration: TestConfiguration::createWithDefaults()->withDefaultInstantRetries(false),
            );
        }

        return EcotoneLite::bootstrapFlowTesting(
            classesToResolve: $classesToResolve,
            containerOrAvailableServices: [...$services, ...($implementation === 'in-memory' ? [] : [DbalConnectionFactory::class => self::getConnectionFactory(isRegistry: $implementation === 'dbal-manager-registry')])],
            extensionObjects: [
                DynamicConsistencyBoundaryConfiguration::createWithDefaults(),
                ...$extensionObjects,
            ],
            enabledModules: [ModulePackageList::DBAL_PACKAGE, ModulePackageList::EVENT_SOURCING_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
            testConfiguration: TestConfiguration::createWithDefaults()->withDefaultInstantRetries(false),
        );
    }
}

interface ConcertReservationsStateForTaggedProjection
{
    #[ProjectionStateGateway('concert_seats')]
    public function forConcert(string $concertId): array;
}

final readonly class ReserveSeatForTaggedProjection
{
    public function __construct(
        public string $concertId,
        public string $seatId,
    ) {
    }
}

final readonly class ReleaseSeatForTaggedProjection
{
    public function __construct(
        public string $concertId,
        public string $seatId,
    ) {
    }
}

final readonly class SellFestivalPassForTaggedProjection
{
    /**
     * @param string[] $concertIds
     */
    public function __construct(
        public string $concertId,
        public array $concertIds,
        public string $passId,
    ) {
    }
}

final readonly class FestivalPassSoldForTaggedProjection implements SaleForTaggedProjection
{
    /**
     * @param string[] $concertIds
     */
    public function __construct(
        #[EventTag('concert')] public array $concertIds,
        public string $passId,
    ) {
    }
}

final readonly class SeatReservedForTaggedProjection implements SaleForTaggedProjection
{
    public function __construct(
        #[EventTag('concert')] public string $concertId,
        public string $seatId,
    ) {
    }
}

final readonly class UpgradeSeatForTaggedProjection
{
    public function __construct(
        public string $concertId,
        public string $seatId,
    ) {
    }
}

#[NamedEvent('tagged_projection.seat_upgraded')]
final readonly class SeatUpgradedForTaggedProjection extends SeatChangedForTaggedProjection
{
}

readonly class SeatChangedForTaggedProjection
{
    public function __construct(
        #[EventTag('concert')] public string $concertId,
        public string $seatId,
    ) {
    }
}

final readonly class SeatReleasedForTaggedProjection
{
    public function __construct(
        #[EventTag('concert')] public string $concertId,
        public string $seatId,
    ) {
    }
}

#[DecisionModel]
final class ConcertSeatingForTaggedProjection
{
    private array $takenSeats = [];

    #[Apply]
    public function reserved(SeatReservedForTaggedProjection $event): void
    {
        $this->takenSeats[$event->seatId] = true;
    }

    #[Apply]
    public function released(SeatReleasedForTaggedProjection $event): void
    {
        unset($this->takenSeats[$event->seatId]);
    }

    public function isTaken(string $seatId): bool
    {
        return isset($this->takenSeats[$seatId]);
    }
}

interface SaleForTaggedProjection
{
}
