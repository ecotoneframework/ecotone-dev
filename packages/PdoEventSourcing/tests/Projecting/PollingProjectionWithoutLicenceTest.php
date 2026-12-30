<?php

declare(strict_types=1);

namespace Test\Ecotone\EventSourcing\Projecting;

use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\Polling;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Projecting\FromAggregateStream;
use Ecotone\Api\Projecting\Projection;
use Ecotone\Api\Projecting\ProjectionDelete;
use Ecotone\Api\Projecting\ProjectionInitialization;
use Ecotone\Api\Projecting\ProjectionReset;
use Test\Ecotone\EventSourcing\Fixture\Ticket\Command\RegisterTicket;
use Test\Ecotone\EventSourcing\Fixture\Ticket\Event\TicketWasRegistered;
use Test\Ecotone\EventSourcing\Fixture\Ticket\Ticket;
use Test\Ecotone\EventSourcing\Fixture\Ticket\TicketEventConverter;

/**
 * licence Apache-2.0
 * @internal
 */
final class PollingProjectionWithoutLicenceTest extends ProjectingTestCase
{
    public function test_polling_projection_projects_the_events_of_its_stream_when_its_endpoint_is_run(): void
    {
        $ecotone = $this->bootstrapWithPollingProjection();
        $ecotone->sendCommand(new RegisterTicket('1', 'Johny', 'alert'));
        $ecotone->sendCommand(new RegisterTicket('2', 'Johny', 'alert'));

        self::assertSame([], $ecotone->sendQueryWithRouting('ticketList.all'));

        $ecotone->run('ticket_list_poller', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertSame(['1', '2'], $ecotone->sendQueryWithRouting('ticketList.all'));
    }

    public function test_polling_projection_projects_only_the_events_appended_since_its_last_run(): void
    {
        $ecotone = $this->bootstrapWithPollingProjection();
        $ecotone->sendCommand(new RegisterTicket('1', 'Johny', 'alert'));
        $ecotone->run('ticket_list_poller', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        $ecotone->sendCommand(new RegisterTicket('2', 'Johny', 'alert'));
        $ecotone->run('ticket_list_poller', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertSame(['1', '2'], $ecotone->sendQueryWithRouting('ticketList.all'));
    }

    public function test_polling_projection_catches_up_the_events_appended_before_it_was_deployed(): void
    {
        $applicationBeforeTheProjection = $this->bootstrapFlowTesting(
            classesToResolve: [Ticket::class, TicketEventConverter::class],
            containerOrAvailableServices: [new TicketEventConverter(), self::getConnectionFactory()],
            enabledModules: [ModulePackageList::DBAL_PACKAGE, ModulePackageList::EVENT_SOURCING_PACKAGE],
        );
        $applicationBeforeTheProjection->sendCommand(new RegisterTicket('1', 'Johny', 'alert'));
        $applicationBeforeTheProjection->sendCommand(new RegisterTicket('2', 'Johny', 'alert'));

        $ecotone = $this->bootstrapWithPollingProjection();
        $ecotone->run('ticket_list_poller', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertSame(['1', '2'], $ecotone->sendQueryWithRouting('ticketList.all'));
    }

    public function test_polling_projection_is_initialized_from_the_console(): void
    {
        $ecotone = $this->bootstrapWithPollingProjection();

        $ecotone->runConsoleCommand('ecotone:projection:init', ['name' => 'ticket_list']);

        self::assertSame(1, $ecotone->sendQueryWithRouting('ticketList.initializations'));
    }

    public function test_polling_projection_is_backfilled_from_the_console(): void
    {
        $ecotone = $this->bootstrapWithPollingProjection();
        $ecotone->sendCommand(new RegisterTicket('1', 'Johny', 'alert'));
        $ecotone->sendCommand(new RegisterTicket('2', 'Johny', 'alert'));

        $ecotone->runConsoleCommand('ecotone:projection:backfill', ['name' => 'ticket_list']);

        self::assertSame(['1', '2'], $ecotone->sendQueryWithRouting('ticketList.all'));
    }

    public function test_polling_projection_is_rebuilt_from_the_console(): void
    {
        $ecotone = $this->bootstrapWithPollingProjection();
        $ecotone->sendCommand(new RegisterTicket('1', 'Johny', 'alert'));
        $ecotone->sendCommand(new RegisterTicket('2', 'Johny', 'alert'));
        $ecotone->run('ticket_list_poller', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        $ecotone->runConsoleCommand('ecotone:projection:rebuild', ['name' => 'ticket_list']);

        self::assertSame(1, $ecotone->sendQueryWithRouting('ticketList.resets'));
        self::assertSame(['1', '2'], $ecotone->sendQueryWithRouting('ticketList.all'));
    }

    public function test_polling_projection_is_deleted_from_the_console(): void
    {
        $ecotone = $this->bootstrapWithPollingProjection();
        $ecotone->sendCommand(new RegisterTicket('1', 'Johny', 'alert'));
        $ecotone->run('ticket_list_poller', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        $ecotone->runConsoleCommand('ecotone:projection:delete', ['name' => 'ticket_list']);

        self::assertSame(1, $ecotone->sendQueryWithRouting('ticketList.deletions'));
        self::assertSame([], $ecotone->sendQueryWithRouting('ticketList.all'));
    }

    private function bootstrapWithPollingProjection(): FlowTestSupport
    {
        $projection = new #[Projection('ticket_list'), Polling('ticket_list_poller'), FromAggregateStream(Ticket::class)] class () {
            private array $tickets = [];
            private int $initializations = 0;
            private int $resets = 0;
            private int $deletions = 0;

            #[EventHandler]
            public function whenRegistered(TicketWasRegistered $event): void
            {
                $this->tickets[] = $event->getTicketId();
            }

            #[ProjectionInitialization]
            public function initialize(): void
            {
                $this->initializations++;
            }

            #[ProjectionReset]
            public function reset(): void
            {
                $this->resets++;
                $this->tickets = [];
            }

            #[ProjectionDelete]
            public function delete(): void
            {
                $this->deletions++;
                $this->tickets = [];
            }

            #[QueryHandler('ticketList.all')]
            public function all(): array
            {
                return $this->tickets;
            }

            #[QueryHandler('ticketList.initializations')]
            public function initializations(): int
            {
                return $this->initializations;
            }

            #[QueryHandler('ticketList.resets')]
            public function resets(): int
            {
                return $this->resets;
            }

            #[QueryHandler('ticketList.deletions')]
            public function deletions(): int
            {
                return $this->deletions;
            }
        };

        return $this->bootstrapFlowTesting(
            classesToResolve: [$projection::class, Ticket::class, TicketEventConverter::class],
            containerOrAvailableServices: [$projection, new TicketEventConverter(), self::getConnectionFactory()],
            enabledModules: [ModulePackageList::DBAL_PACKAGE, ModulePackageList::EVENT_SOURCING_PACKAGE],
        );
    }
}
