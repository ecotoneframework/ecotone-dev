<?php

declare(strict_types=1);

namespace Test\Ecotone\EventSourcing\Projecting;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\Dbal\ExtensionObject\DbalConfiguration;
use Ecotone\Api\EventSourcing\EventSourcingConfiguration;
use Ecotone\Api\EventSourcing\EventStore;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Projecting\Projection;
use Ecotone\Api\Scheduling\Duration;
use Ecotone\Test\LicenceTesting;
use InvalidArgumentException;
use Test\Ecotone\EventSourcing\Projecting\Fixture\DbalTicketProjection;
use Test\Ecotone\EventSourcing\Projecting\Fixture\Ticket\CreateTicketCommand;
use Test\Ecotone\EventSourcing\Projecting\Fixture\Ticket\Ticket;
use Test\Ecotone\EventSourcing\Projecting\Fixture\Ticket\TicketEventConverter;

/**
 * licence Apache-2.0
 * @internal
 */
final class GapTrackingConfigurationTest extends ProjectingTestCase
{
    private ?Connection $lateWriterConnection = null;

    protected function tearDown(): void
    {
        if ($this->lateWriterConnection?->isTransactionActive()) {
            $this->lateWriterConnection->rollBack();
        }
        $this->lateWriterConnection?->close();
        parent::tearDown();
    }

    public function test_an_event_committed_into_a_gap_further_behind_than_the_configured_max_offset_is_not_projected(): void
    {
        $this->skipIfWritersAreSerialised();
        $ecotone = $this->bootstrapWithProjection(EventSourcingConfiguration::createWithDefaults()->withGapTracking(maxOffset: 1, timeout: Duration::seconds(60)));
        $lateWriter = $this->bootstrapLateWriter();
        $ecotone->sendCommand(new CreateTicketCommand('ticket-before-gap'));

        $this->lateWriterConnection->beginTransaction();
        $lateWriter->sendCommand(new CreateTicketCommand('ticket-committed-late'));
        $ecotone->sendCommand(new CreateTicketCommand('ticket-after-gap-1'));
        $ecotone->sendCommand(new CreateTicketCommand('ticket-after-gap-2'));
        $ecotone->sendCommand(new CreateTicketCommand('ticket-after-gap-3'));
        $this->lateWriterConnection->commit();
        $ecotone->triggerProjection(DbalTicketProjection::NAME);

        self::assertNull($ecotone->sendQueryWithRouting('getTicketStatus', 'ticket-committed-late'));
        self::assertSame(4, $ecotone->sendQueryWithRouting('getTicketsCount'));
    }

    public function test_an_event_committed_into_a_gap_within_the_configured_max_offset_is_projected(): void
    {
        $this->skipIfWritersAreSerialised();
        $ecotone = $this->bootstrapWithProjection(EventSourcingConfiguration::createWithDefaults()->withGapTracking(maxOffset: 10, timeout: Duration::seconds(60)));
        $lateWriter = $this->bootstrapLateWriter();
        $ecotone->sendCommand(new CreateTicketCommand('ticket-before-gap'));

        $this->lateWriterConnection->beginTransaction();
        $lateWriter->sendCommand(new CreateTicketCommand('ticket-committed-late'));
        $ecotone->sendCommand(new CreateTicketCommand('ticket-after-gap-1'));
        $ecotone->sendCommand(new CreateTicketCommand('ticket-after-gap-2'));
        $ecotone->sendCommand(new CreateTicketCommand('ticket-after-gap-3'));
        $this->lateWriterConnection->commit();
        $ecotone->triggerProjection(DbalTicketProjection::NAME);

        self::assertSame('created', $ecotone->sendQueryWithRouting('getTicketStatus', 'ticket-committed-late'));
        self::assertSame(5, $ecotone->sendQueryWithRouting('getTicketsCount'));
    }

    public function test_gap_tracking_with_a_max_offset_below_one_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('EventSourcingConfiguration::withGapTracking(maxOffset: 0) cannot track any gap: maxOffset is how many positions behind the newest projected event a gap is still waited for. Pass a maxOffset of 1 or more (the default is 5000).');

        EventSourcingConfiguration::createWithDefaults()->withGapTracking(maxOffset: 0, timeout: Duration::seconds(60));
    }

    public function test_gap_tracking_with_a_timeout_that_is_not_positive_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('EventSourcingConfiguration::withGapTracking(timeout: 0 seconds) cannot track any gap: timeout is how long a gap is waited for before it is given up. Pass a positive timeout (the default is 60 seconds).');

        EventSourcingConfiguration::createWithDefaults()->withGapTracking(maxOffset: 5000, timeout: Duration::seconds(0));
    }

    private function bootstrapWithProjection(EventSourcingConfiguration $eventSourcingConfiguration): FlowTestSupport
    {
        $connectionFactory = self::getConnectionFactory();
        $projection = new #[Projection(DbalTicketProjection::NAME)] class ($connectionFactory->establishConnection()) extends DbalTicketProjection {
        };
        $ecotone = $this->bootstrapFlowTesting(
            classesToResolve: [$projection::class],
            containerOrAvailableServices: [$projection, new TicketEventConverter(), $connectionFactory],
            extensionObjects: [DbalConfiguration::createForTesting(), $eventSourcingConfiguration],
            enabledModules: [ModulePackageList::EVENT_SOURCING_PACKAGE, ModulePackageList::DBAL_PACKAGE],
            pathToRootCatalog: __DIR__ . '/../../',
            licenceKey: LicenceTesting::VALID_LICENCE,
            namespaces: ['Test\Ecotone\EventSourcing\Projecting\Fixture\Ticket'],
        );
        $eventStore = $ecotone->getGateway(EventStore::class);
        if ($eventStore->hasStream(Ticket::STREAM_NAME)) {
            $eventStore->delete(Ticket::STREAM_NAME);
        }
        $ecotone->setupDatabaseTables();
        $ecotone->deleteProjection(DbalTicketProjection::NAME)->initializeProjection(DbalTicketProjection::NAME);

        return $ecotone;
    }

    private function bootstrapLateWriter(): FlowTestSupport
    {
        $lateWriterConnectionFactory = new DbalConnectionFactory(getenv('DATABASE_DSN') ?: 'pgsql://ecotone:secret@127.0.0.1:5432/ecotone');
        $this->lateWriterConnection = $lateWriterConnectionFactory->establishConnection();

        return EcotoneLite::bootstrapFlowTesting(
            containerOrAvailableServices: [new TicketEventConverter(), DbalConnectionFactory::class => $lateWriterConnectionFactory],
            extensionObjects: [DbalConfiguration::createForTesting()],
            enabledModules: [ModulePackageList::EVENT_SOURCING_PACKAGE, ModulePackageList::DBAL_PACKAGE],
            pathToRootCatalog: __DIR__ . '/../../',
            licenceKey: LicenceTesting::VALID_LICENCE,
            namespaces: ['Test\Ecotone\EventSourcing\Projecting\Fixture\Ticket'],
        );
    }

    private function skipIfWritersAreSerialised(): void
    {
        if (self::getConnectionFactory()->establishConnection()->getDatabasePlatform() instanceof SQLitePlatform) {
            self::markTestSkipped('SQLite admits one writer at a time, so no append can commit while another is still open and no event can be committed into a gap.');
        }
    }
}
