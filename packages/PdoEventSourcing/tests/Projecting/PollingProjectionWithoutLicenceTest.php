<?php

declare(strict_types=1);

namespace Test\Ecotone\EventSourcing\Projecting;

use Doctrine\DBAL\Connection;
use Ecotone\Api\Attribute\AggregateType;
use Ecotone\Api\Attribute\Apply;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Converter;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\EventSourcingAggregate;
use Ecotone\Api\Attribute\Identifier;
use Ecotone\Api\Attribute\Polling;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\InstantRetryConfiguration;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Modelling\WithAggregateVersioning;
use Ecotone\Api\Projecting\FromAggregateStream;
use Ecotone\Api\Projecting\Projection;
use Ecotone\Api\Projecting\ProjectionDelete;
use Ecotone\Api\Projecting\ProjectionInitialization;
use Ecotone\Api\Projecting\ProjectionReset;
use RuntimeException;
use Throwable;

/**
 * licence Apache-2.0
 * @internal
 */
final class PollingProjectionWithoutLicenceTest extends ProjectingTestCase
{
    public function test_polling_projection_projects_the_events_of_its_stream_when_its_endpoint_is_run(): void
    {
        $ecotone = $this->bootstrapWithPollingProjection();
        $ecotone->sendCommand(new RegisterTicketForPollingWithoutLicence('1'));
        $ecotone->sendCommand(new RegisterTicketForPollingWithoutLicence('2'));

        self::assertSame([], $ecotone->sendQueryWithRouting('ticketList.all'));

        $ecotone->run('ticket_list_poller', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertSame(['1', '2'], $ecotone->sendQueryWithRouting('ticketList.all'));
    }

    public function test_polling_projection_projects_only_the_events_appended_since_its_last_run(): void
    {
        $ecotone = $this->bootstrapWithPollingProjection();
        $ecotone->sendCommand(new RegisterTicketForPollingWithoutLicence('1'));
        $ecotone->run('ticket_list_poller', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        $ecotone->sendCommand(new RegisterTicketForPollingWithoutLicence('2'));
        $ecotone->run('ticket_list_poller', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertSame(['1', '2'], $ecotone->sendQueryWithRouting('ticketList.all'));
    }

    public function test_polling_projection_catches_up_the_events_appended_before_it_was_deployed(): void
    {
        $applicationBeforeTheProjection = $this->bootstrapWithTickets([]);
        $applicationBeforeTheProjection->sendCommand(new RegisterTicketForPollingWithoutLicence('1'));
        $applicationBeforeTheProjection->sendCommand(new RegisterTicketForPollingWithoutLicence('2'));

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
        $ecotone->sendCommand(new RegisterTicketForPollingWithoutLicence('1'));
        $ecotone->sendCommand(new RegisterTicketForPollingWithoutLicence('2'));

        $ecotone->runConsoleCommand('ecotone:projection:backfill', ['name' => 'ticket_list']);

        self::assertSame(['1', '2'], $ecotone->sendQueryWithRouting('ticketList.all'));
    }

    public function test_polling_projection_is_rebuilt_from_the_console(): void
    {
        $ecotone = $this->bootstrapWithPollingProjection();
        $ecotone->sendCommand(new RegisterTicketForPollingWithoutLicence('1'));
        $ecotone->sendCommand(new RegisterTicketForPollingWithoutLicence('2'));
        $ecotone->run('ticket_list_poller', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        $ecotone->runConsoleCommand('ecotone:projection:rebuild', ['name' => 'ticket_list']);

        self::assertSame(1, $ecotone->sendQueryWithRouting('ticketList.resets'));
        self::assertSame(['1', '2'], $ecotone->sendQueryWithRouting('ticketList.all'));
    }

    public function test_polling_projection_is_deleted_from_the_console(): void
    {
        $ecotone = $this->bootstrapWithPollingProjection();
        $ecotone->sendCommand(new RegisterTicketForPollingWithoutLicence('1'));
        $ecotone->run('ticket_list_poller', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        $ecotone->runConsoleCommand('ecotone:projection:delete', ['name' => 'ticket_list']);

        self::assertSame(1, $ecotone->sendQueryWithRouting('ticketList.deletions'));
        self::assertSame([], $ecotone->sendQueryWithRouting('ticketList.all'));
    }

    public function test_polling_projection_whose_handler_fails_once_is_retried_in_the_same_run_and_projects_every_event_once(): void
    {
        $ecotone = $this->bootstrapWithStoredTicketListFailingOnTheSecondTicket(timesToFail: 1);
        $ecotone->sendCommand(new RegisterTicketForPollingWithoutLicence('1'));
        $ecotone->sendCommand(new RegisterTicketForPollingWithoutLicence('2'));
        $ecotone->sendCommand(new RegisterTicketForPollingWithoutLicence('3'));

        $ecotone->run('stored_ticket_list_poller', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertSame(['1', '2', '3'], $ecotone->sendQueryWithRouting('storedTicketList.all'));
    }

    public function test_polling_projection_whose_run_failed_projects_every_event_once_when_it_is_run_again(): void
    {
        $ecotone = $this->bootstrapWithStoredTicketListFailingOnTheSecondTicket(timesToFail: 4);
        $ecotone->sendCommand(new RegisterTicketForPollingWithoutLicence('1'));
        $ecotone->sendCommand(new RegisterTicketForPollingWithoutLicence('2'));
        $ecotone->sendCommand(new RegisterTicketForPollingWithoutLicence('3'));

        $failure = null;
        try {
            $ecotone->run('stored_ticket_list_poller', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        } catch (Throwable $exception) {
            $failure = $exception;
        }

        self::assertSame('Ticket 2 cannot be projected yet', $failure?->getMessage());
        self::assertSame([], $ecotone->sendQueryWithRouting('storedTicketList.all'));

        $ecotone->run('stored_ticket_list_poller', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertSame(['1', '2', '3'], $ecotone->sendQueryWithRouting('storedTicketList.all'));
    }

    public function test_polling_projection_whose_handler_fails_once_fails_the_run_when_instant_retries_are_turned_off(): void
    {
        $ecotone = $this->bootstrapWithStoredTicketListFailingOnTheSecondTicket(
            timesToFail: 1,
            extensionObjects: [InstantRetryConfiguration::createWithDefaults()->withAsynchronousEndpointsRetry(false)],
        );
        $ecotone->sendCommand(new RegisterTicketForPollingWithoutLicence('1'));
        $ecotone->sendCommand(new RegisterTicketForPollingWithoutLicence('2'));
        $ecotone->sendCommand(new RegisterTicketForPollingWithoutLicence('3'));

        $failure = null;
        try {
            $ecotone->run('stored_ticket_list_poller', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        } catch (Throwable $exception) {
            $failure = $exception;
        }

        self::assertSame('Ticket 2 cannot be projected yet', $failure?->getMessage());
        self::assertSame([], $ecotone->sendQueryWithRouting('storedTicketList.all'));

        $ecotone->run('stored_ticket_list_poller', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertSame(['1', '2', '3'], $ecotone->sendQueryWithRouting('storedTicketList.all'));
    }

    private function bootstrapWithStoredTicketListFailingOnTheSecondTicket(int $timesToFail, array $extensionObjects = []): FlowTestSupport
    {
        $projection = new #[Projection('stored_ticket_list'), Polling('stored_ticket_list_poller'), FromAggregateStream(TicketForPollingWithoutLicence::class)] class (self::getConnectionFactory()->createContext()->getDbalConnection(), $timesToFail) {
            public function __construct(private Connection $connection, private int $timesToFail)
            {
            }

            #[ProjectionInitialization]
            public function initialize(): void
            {
                $this->connection->executeStatement('CREATE TABLE IF NOT EXISTS stored_ticket_list (ticket_id VARCHAR(36) NOT NULL)');
            }

            #[ProjectionDelete]
            public function delete(): void
            {
                $this->connection->executeStatement('DROP TABLE IF EXISTS stored_ticket_list');
            }

            #[EventHandler]
            public function whenRegistered(TicketForPollingWithoutLicenceWasRegistered $event): void
            {
                if ($event->ticketId === '2' && $this->timesToFail > 0) {
                    $this->timesToFail--;

                    throw new RuntimeException('Ticket 2 cannot be projected yet');
                }
                $this->connection->insert('stored_ticket_list', ['ticket_id' => $event->ticketId]);
            }

            #[QueryHandler('storedTicketList.all')]
            public function all(): array
            {
                return $this->connection->fetchFirstColumn('SELECT ticket_id FROM stored_ticket_list ORDER BY ticket_id');
            }
        };
        $ecotone = $this->bootstrapWithTickets([$projection], $extensionObjects);
        $ecotone->runConsoleCommand('ecotone:projection:delete', ['name' => 'stored_ticket_list']);
        $ecotone->runConsoleCommand('ecotone:projection:init', ['name' => 'stored_ticket_list']);

        return $ecotone;
    }

    private function bootstrapWithPollingProjection(): FlowTestSupport
    {
        $projection = new #[Projection('ticket_list'), Polling('ticket_list_poller'), FromAggregateStream(TicketForPollingWithoutLicence::class)] class () {
            private array $tickets = [];
            private int $initializations = 0;
            private int $resets = 0;
            private int $deletions = 0;

            #[EventHandler]
            public function whenRegistered(TicketForPollingWithoutLicenceWasRegistered $event): void
            {
                $this->tickets[] = $event->ticketId;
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

        return $this->bootstrapWithTickets([$projection]);
    }

    private function bootstrapWithTickets(array $projections, array $extensionObjects = []): FlowTestSupport
    {
        $converter = new class () {
            #[Converter]
            public function toArray(TicketForPollingWithoutLicenceWasRegistered $event): array
            {
                return ['ticketId' => $event->ticketId];
            }

            #[Converter]
            public function fromArray(array $event): TicketForPollingWithoutLicenceWasRegistered
            {
                return new TicketForPollingWithoutLicenceWasRegistered($event['ticketId']);
            }
        };

        return $this->bootstrapFlowTesting(
            classesToResolve: [TicketForPollingWithoutLicence::class, $converter::class, ...array_map(fn (object $projection): string => $projection::class, $projections)],
            containerOrAvailableServices: [$converter, self::getConnectionFactory(), ...$projections],
            extensionObjects: $extensionObjects,
            enabledModules: [ModulePackageList::DBAL_PACKAGE, ModulePackageList::EVENT_SOURCING_PACKAGE],
        );
    }
}

#[EventSourcingAggregate]
#[AggregateType('TicketForPollingWithoutLicence')]
final class TicketForPollingWithoutLicence
{
    use WithAggregateVersioning;

    #[Identifier]
    private string $ticketId;

    #[CommandHandler]
    public static function register(RegisterTicketForPollingWithoutLicence $command): array
    {
        return [new TicketForPollingWithoutLicenceWasRegistered($command->ticketId)];
    }

    #[Apply]
    public function applyRegistered(TicketForPollingWithoutLicenceWasRegistered $event): void
    {
        $this->ticketId = $event->ticketId;
    }
}

final class RegisterTicketForPollingWithoutLicence
{
    public function __construct(public readonly string $ticketId)
    {
    }
}

final class TicketForPollingWithoutLicenceWasRegistered
{
    public function __construct(public readonly string $ticketId)
    {
    }
}
