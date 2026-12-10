<?php

declare(strict_types=1);

namespace Test\Ecotone\EventSourcing\Integration;

use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\EventSourcing\EventSourcingConfiguration;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Projecting\FromAggregateStream;
use Ecotone\Api\Projecting\Projection;
use Ecotone\Messaging\Config\ConfigurationException;
use Test\Ecotone\EventSourcing\EventSourcingMessagingTestCase;
use Test\Ecotone\EventSourcing\Fixture\Ticket\Command\RegisterTicket;
use Test\Ecotone\EventSourcing\Fixture\Ticket\Event\TicketWasRegistered;
use Test\Ecotone\EventSourcing\Fixture\Ticket\Ticket;
use Test\Ecotone\EventSourcing\Fixture\Ticket\TicketEventConverter;

/**
 * licence Apache-2.0
 * @internal
 */
final class EventSourcingWithoutDbalModuleTest extends EventSourcingMessagingTestCase
{
    public function test_a_database_event_store_without_the_dbal_module_is_refused_at_bootstrap(): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage("Event sourcing is configured to store events in the database, but the DBAL module is not enabled. The event stream, projection state and tag tables belong to the DBAL module: without it nothing can create them (ecotone:migration:database:setup and \$ecotone->setupDatabaseTables() are the DBAL module's), so every append and every projection would fail on a missing table. Enable it by adding ModulePackageList::DBAL_PACKAGE to the module packages - EcotoneLite::bootstrap(..., enabledModules: [ModulePackageList::EVENT_SOURCING_PACKAGE, ModulePackageList::DBAL_PACKAGE, ...]), or 'dbal' in enabledModulePackageNames - the Symfony bundle option, the config/ecotone.php key in Laravel or the EcotoneConfig argument in Tempest. To keep the events in memory instead, register EventSourcingConfiguration::createInMemory().");

        EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [Ticket::class],
            containerOrAvailableServices: [new TicketEventConverter(), DbalConnectionFactory::class => self::getConnectionFactory()],
            enabledModules: [ModulePackageList::EVENT_SOURCING_PACKAGE],
        );
    }

    public function test_an_in_memory_event_store_needs_no_dbal_module(): void
    {
        $ecotone = EcotoneLite::bootstrapFlowTesting(
            [Ticket::class],
            [new TicketEventConverter()],
            extensionObjects: [EventSourcingConfiguration::createInMemory()],
            enabledModules: [ModulePackageList::EVENT_SOURCING_PACKAGE],
        );

        $ecotone->sendCommand(new RegisterTicket('1', 'Johnny', 'alert'));

        self::assertSame('Johnny', $ecotone->sendQueryWithRouting('ticket.getAssignedPerson', metadata: ['aggregate.id' => '1']));
    }

    public function test_an_application_outside_a_flow_test_projects_events_of_an_in_memory_event_store(): void
    {
        $projection = new #[Projection('in_memory_registered_tickets'), FromAggregateStream(Ticket::class)] class () {
            private array $ticketIds = [];

            #[EventHandler(endpointId: 'inMemoryRegisteredTickets.add')]
            public function add(TicketWasRegistered $event): void
            {
                $this->ticketIds[] = $event->getTicketId();
            }

            #[QueryHandler('inMemoryRegisteredTickets.all')]
            public function all(): array
            {
                return $this->ticketIds;
            }
        };

        $ecotone = EcotoneLite::bootstrap(
            classesToResolve: [Ticket::class, $projection::class],
            containerOrAvailableServices: [new TicketEventConverter(), $projection],
            extensionObjects: [EventSourcingConfiguration::createInMemory()],
            enabledModules: [ModulePackageList::EVENT_SOURCING_PACKAGE],
        );

        $ecotone->runConsoleCommand('ecotone:projection:init', ['name' => 'in_memory_registered_tickets']);
        $ecotone->getCommandBus()->send(new RegisterTicket('1', 'Johnny', 'alert'));

        self::assertSame(['1'], $ecotone->getQueryBus()->sendWithRouting('inMemoryRegisteredTickets.all'));
    }
}
