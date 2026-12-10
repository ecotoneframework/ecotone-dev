<?php

declare(strict_types=1);

namespace Test\Ecotone\EventSourcing\Projecting;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Ecotone\Api\Attribute\Apply;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Converter;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\EventSourcingAggregate;
use Ecotone\Api\Attribute\Identifier;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\Dbal\ExtensionObject\DbalConfiguration;
use Ecotone\Api\EventSourcing\EventSourcingConfiguration;
use Ecotone\Api\EventSourcing\EventStore;
use Ecotone\Api\EventSourcing\Stream;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Modelling\WithAggregateVersioning;
use Ecotone\Api\Projecting\FromStream;
use Ecotone\Api\Projecting\Projection;
use Ecotone\Api\Scheduling\Duration;
use Ecotone\Messaging\Config\ConfigurationException;
use Ecotone\Test\LicenceTesting;

/**
 * licence Apache-2.0
 * @internal
 */
final class GapTrackingConfigurationTest extends ProjectingTestCase
{
    public const PROJECTION = 'tickets_for_gap_tracking_test';

    private ?Connection $lateWriterConnection = null;

    protected function tearDown(): void
    {
        if ($this->lateWriterConnection?->isTransactionActive()) {
            $this->lateWriterConnection->rollBack();
        }
        $this->lateWriterConnection?->close();
        parent::tearDown();
    }

    public function test_an_event_committed_into_a_gap_further_behind_than_the_configured_positions_is_not_projected(): void
    {
        $this->skipIfWritersAreSerialised();
        $ecotone = $this->bootstrapWithProjection(EventSourcingConfiguration::createWithDefaults()->withGapTracking(maxPositionsBehind: 1, cutOffAfter: Duration::seconds(60)));
        $this->leaveAGapOpenWithThreeTicketsAfterIt($ecotone);

        $this->lateWriterConnection->commit();
        $ecotone->triggerProjection(self::PROJECTION);

        self::assertFalse($ecotone->sendQueryWithRouting('isTicketProjected', 'ticket-committed-late'));
        self::assertSame(4, $ecotone->sendQueryWithRouting('getProjectedTicketsCount'));
    }

    public function test_an_event_committed_into_a_gap_within_the_configured_positions_is_projected(): void
    {
        $this->skipIfWritersAreSerialised();
        $ecotone = $this->bootstrapWithProjection(EventSourcingConfiguration::createWithDefaults()->withGapTracking(maxPositionsBehind: 10, cutOffAfter: Duration::seconds(60)));
        $this->leaveAGapOpenWithThreeTicketsAfterIt($ecotone);

        $this->lateWriterConnection->commit();
        $ecotone->triggerProjection(self::PROJECTION);

        self::assertTrue($ecotone->sendQueryWithRouting('isTicketProjected', 'ticket-committed-late'));
        self::assertSame(5, $ecotone->sendQueryWithRouting('getProjectedTicketsCount'));
    }

    public function test_an_event_committed_into_a_gap_after_the_configured_cut_off_is_not_projected(): void
    {
        $this->skipIfWritersAreSerialised();
        $ecotone = $this->bootstrapWithProjection(EventSourcingConfiguration::createWithDefaults()->withGapTracking(maxPositionsBehind: 10, cutOffAfter: Duration::seconds(60)));
        $this->leaveAGapOpenWithThreeTicketsAfterIt($ecotone);
        $ecotone->triggerProjection(self::PROJECTION);

        $ecotone->advanceTimeBy(Duration::seconds(120));
        $ecotone->triggerProjection(self::PROJECTION);
        $this->lateWriterConnection->commit();
        $ecotone->triggerProjection(self::PROJECTION);

        self::assertFalse($ecotone->sendQueryWithRouting('isTicketProjected', 'ticket-committed-late'));
        self::assertSame(4, $ecotone->sendQueryWithRouting('getProjectedTicketsCount'));
    }

    public function test_an_event_committed_into_a_gap_before_the_configured_cut_off_is_projected(): void
    {
        $this->skipIfWritersAreSerialised();
        $ecotone = $this->bootstrapWithProjection(EventSourcingConfiguration::createWithDefaults()->withGapTracking(maxPositionsBehind: 10, cutOffAfter: Duration::seconds(60)));
        $this->leaveAGapOpenWithThreeTicketsAfterIt($ecotone);
        $ecotone->triggerProjection(self::PROJECTION);

        $ecotone->advanceTimeBy(Duration::seconds(30));
        $ecotone->triggerProjection(self::PROJECTION);
        $this->lateWriterConnection->commit();
        $ecotone->triggerProjection(self::PROJECTION);

        self::assertTrue($ecotone->sendQueryWithRouting('isTicketProjected', 'ticket-committed-late'));
        self::assertSame(5, $ecotone->sendQueryWithRouting('getProjectedTicketsCount'));
    }

    public function test_an_event_committed_into_a_gap_thirty_minutes_later_is_projected_by_default(): void
    {
        $this->skipIfWritersAreSerialised();
        $ecotone = $this->bootstrapWithProjection(EventSourcingConfiguration::createWithDefaults());
        $this->leaveAGapOpenWithThreeTicketsAfterIt($ecotone);
        $ecotone->triggerProjection(self::PROJECTION);

        $ecotone->advanceTimeBy(Duration::minutes(30));
        $ecotone->triggerProjection(self::PROJECTION);
        $this->lateWriterConnection->commit();
        $ecotone->triggerProjection(self::PROJECTION);

        self::assertTrue($ecotone->sendQueryWithRouting('isTicketProjected', 'ticket-committed-late'));
        self::assertSame(5, $ecotone->sendQueryWithRouting('getProjectedTicketsCount'));
    }

    public function test_an_event_committed_into_a_gap_nine_hours_later_is_not_projected_by_default(): void
    {
        $this->skipIfWritersAreSerialised();
        $ecotone = $this->bootstrapWithProjection(EventSourcingConfiguration::createWithDefaults());
        $this->leaveAGapOpenWithThreeTicketsAfterIt($ecotone);
        $ecotone->triggerProjection(self::PROJECTION);

        $ecotone->advanceTimeBy(Duration::hours(9));
        $ecotone->triggerProjection(self::PROJECTION);
        $this->lateWriterConnection->commit();
        $ecotone->triggerProjection(self::PROJECTION);

        self::assertFalse($ecotone->sendQueryWithRouting('isTicketProjected', 'ticket-committed-late'));
        self::assertSame(4, $ecotone->sendQueryWithRouting('getProjectedTicketsCount'));
    }

    public function test_gap_tracking_with_less_than_one_position_behind_is_refused(): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('EventSourcingConfiguration::withGapTracking(maxPositionsBehind: 0) cannot track any gap: a skipped position is kept for an event committed late only while it is at most that many positions behind the newest projected event. Pass 1 or more (the default is 5000).');

        EventSourcingConfiguration::createWithDefaults()->withGapTracking(maxPositionsBehind: 0, cutOffAfter: Duration::seconds(60));
    }

    public function test_gap_tracking_with_a_cut_off_that_is_not_positive_is_refused(): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('EventSourcingConfiguration::withGapTracking(cutOffAfter: 0 seconds) cannot track any gap: cutOffAfter is how long a skipped position is kept for an event committed late, before it is cut off. Pass a positive duration (the default is 8 hours).');

        EventSourcingConfiguration::createWithDefaults()->withGapTracking(maxPositionsBehind: 5000, cutOffAfter: Duration::seconds(0));
    }

    private function leaveAGapOpenWithThreeTicketsAfterIt(FlowTestSupport $ecotone): void
    {
        $lateWriter = $this->bootstrapLateWriter();
        $ecotone->sendCommand(new CreateTicketForGapTrackingTest('ticket-before-gap'));

        $this->lateWriterConnection->beginTransaction();
        $lateWriter->sendCommand(new CreateTicketForGapTrackingTest('ticket-committed-late'));
        $ecotone->sendCommand(new CreateTicketForGapTrackingTest('ticket-after-gap-1'));
        $ecotone->sendCommand(new CreateTicketForGapTrackingTest('ticket-after-gap-2'));
        $ecotone->sendCommand(new CreateTicketForGapTrackingTest('ticket-after-gap-3'));
    }

    private function bootstrapWithProjection(EventSourcingConfiguration $eventSourcingConfiguration): FlowTestSupport
    {
        $projection = new #[Projection(GapTrackingConfigurationTest::PROJECTION), FromStream(TicketForGapTrackingTest::STREAM, TicketForGapTrackingTest::class)] class () {
            private array $projectedTickets = [];

            #[EventHandler]
            public function whenTicketCreated(TicketCreatedForGapTrackingTest $event): void
            {
                $this->projectedTickets[] = $event->ticketId;
            }

            #[QueryHandler('isTicketProjected')]
            public function isTicketProjected(string $ticketId): bool
            {
                return in_array($ticketId, $this->projectedTickets, true);
            }

            #[QueryHandler('getProjectedTicketsCount')]
            public function getProjectedTicketsCount(): int
            {
                return count($this->projectedTickets);
            }
        };
        $converter = $this->ticketEventConverter();
        $ecotone = $this->bootstrapFlowTesting(
            classesToResolve: [$projection::class, $converter::class, TicketForGapTrackingTest::class],
            containerOrAvailableServices: [$projection, $converter, self::getConnectionFactory()],
            extensionObjects: [DbalConfiguration::createForTesting(), $eventSourcingConfiguration],
            enabledModules: [ModulePackageList::EVENT_SOURCING_PACKAGE, ModulePackageList::DBAL_PACKAGE],
            pathToRootCatalog: __DIR__ . '/../../',
            initialTime: new DateTimeImmutable('2026-01-01 12:00:00'),
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
        $eventStore = $ecotone->getGateway(EventStore::class);
        if ($eventStore->hasStream(TicketForGapTrackingTest::STREAM)) {
            $eventStore->delete(TicketForGapTrackingTest::STREAM);
        }
        $ecotone->setupDatabaseTables();
        $ecotone->deleteProjection(self::PROJECTION)->initializeProjection(self::PROJECTION);

        return $ecotone;
    }

    private function bootstrapLateWriter(): FlowTestSupport
    {
        $lateWriterConnectionFactory = new DbalConnectionFactory(getenv('DATABASE_DSN') ?: 'pgsql://ecotone:secret@127.0.0.1:5432/ecotone');
        $this->lateWriterConnection = $lateWriterConnectionFactory->establishConnection();
        $converter = $this->ticketEventConverter();

        return EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$converter::class, TicketForGapTrackingTest::class],
            containerOrAvailableServices: [$converter, DbalConnectionFactory::class => $lateWriterConnectionFactory],
            extensionObjects: [DbalConfiguration::createForTesting()],
            enabledModules: [ModulePackageList::EVENT_SOURCING_PACKAGE, ModulePackageList::DBAL_PACKAGE],
            pathToRootCatalog: __DIR__ . '/../../',
            initialTime: new DateTimeImmutable('2026-01-01 12:00:00'),
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }

    private function ticketEventConverter(): object
    {
        return new class () {
            #[Converter]
            public function from(TicketCreatedForGapTrackingTest $event): array
            {
                return ['ticketId' => $event->ticketId];
            }

            #[Converter]
            public function to(array $event): TicketCreatedForGapTrackingTest
            {
                return new TicketCreatedForGapTrackingTest($event['ticketId']);
            }
        };
    }

    private function skipIfWritersAreSerialised(): void
    {
        if (self::getConnectionFactory()->establishConnection()->getDatabasePlatform() instanceof SQLitePlatform) {
            self::markTestSkipped('SQLite admits one writer at a time, so no append can commit while another is still open and no event can be committed into a gap.');
        }
    }
}

final readonly class CreateTicketForGapTrackingTest
{
    public function __construct(public string $ticketId)
    {
    }
}

final readonly class TicketCreatedForGapTrackingTest
{
    public function __construct(public string $ticketId)
    {
    }
}

#[EventSourcingAggregate]
#[Stream(self::STREAM)]
final class TicketForGapTrackingTest
{
    use WithAggregateVersioning;

    public const STREAM = 'tickets_for_gap_tracking_test';

    #[Identifier]
    public string $ticketId;

    #[CommandHandler]
    public static function create(CreateTicketForGapTrackingTest $command): array
    {
        return [new TicketCreatedForGapTrackingTest($command->ticketId)];
    }

    #[Apply]
    public function applyTicketCreated(TicketCreatedForGapTrackingTest $event): void
    {
        $this->ticketId = $event->ticketId;
    }
}
