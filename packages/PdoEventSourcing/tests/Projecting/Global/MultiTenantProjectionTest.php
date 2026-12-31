<?php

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
 */
declare(strict_types=1);

namespace Test\Ecotone\EventSourcing\Projecting\Global;

use Doctrine\DBAL\Connection;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\Polling;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\Attribute\Reference;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\Dbal\ExtensionObject\DbalConfiguration;
use Ecotone\Api\Dbal\ExtensionObject\MultiTenantConfiguration;
use Ecotone\Api\EventSourcing\EventSourcingConfiguration;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\PollingMetadata;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\Projecting\FromAggregateStream;
use Ecotone\Api\Projecting\FromStream;
use Ecotone\Api\Projecting\Projection;
use Ecotone\Api\Projecting\ProjectionDelete;
use Ecotone\Api\Projecting\ProjectionInitialization;
use Ecotone\Api\Projecting\ProjectionReset;
use Ecotone\Enqueue\ConnectionFactory;
use Ecotone\EventSourcing\Database\EventStreamTableManager;
use Ecotone\EventSourcing\Database\ProjectionStateTableManager;
use Ecotone\EventSourcing\StreamTableRegistry;
use Ecotone\Messaging\Support\InvalidArgumentException;
use Ecotone\Messaging\Support\LicensingException;
use Ecotone\Test\LicenceTesting;

use function get_class;

use Test\Ecotone\EventSourcing\Fixture\Ticket\Command\CloseTicket;
use Test\Ecotone\EventSourcing\Fixture\Ticket\Command\RegisterTicket;
use Test\Ecotone\EventSourcing\Fixture\Ticket\Event\TicketWasClosed;
use Test\Ecotone\EventSourcing\Fixture\Ticket\Event\TicketWasRegistered;
use Test\Ecotone\EventSourcing\Fixture\Ticket\Ticket;
use Test\Ecotone\EventSourcing\Fixture\Ticket\TicketEventConverter;
use Test\Ecotone\EventSourcing\Projecting\ProjectingTestCase;

/**
 * Multi-tenant projection tests using the new Projection system.
 *
 * @internal
 */
final class MultiTenantProjectionTest extends ProjectingTestCase
{
    public function test_building_synchronous_event_driven_projection_with_multi_tenancy(): void
    {
        $this->initializeMultiTenantDefaultStream();

        $projection = $this->createMultiTenantProjection();

        $ecotone = $this->bootstrapFlowTesting(
            classesToResolve: [get_class($projection), Ticket::class, TicketEventConverter::class],
            containerOrAvailableServices: [
                $projection,
                new TicketEventConverter(),
                'tenant_a_connection' => $this->connectionForTenantA(),
                'tenant_b_connection' => $this->connectionForTenantB(),
            ],
            extensionObjects: [
                EventSourcingConfiguration::createWithDefaults(),
                DbalConfiguration::createForTesting(),
                MultiTenantConfiguration::create('tenant', ['tenant_a' => 'tenant_a_connection', 'tenant_b' => 'tenant_b_connection', ]),
            ],
            enabledModules: [ModulePackageList::EVENT_SOURCING_PACKAGE, ModulePackageList::DBAL_PACKAGE, ],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );

        $ecotone->sendCommand(
            new RegisterTicket('123', 'Johnny', 'alert'),
            metadata: ['tenant' => 'tenant_a']
        );
        $ecotone->sendCommand(
            new RegisterTicket('122', 'Johnny', 'alert'),
            metadata: ['tenant' => 'tenant_b']
        );

        self::assertEquals(
            [['ticket_id' => '123', 'ticket_type' => 'alert']],
            $ecotone->sendQueryWithRouting('getInProgressTickets', metadata: ['tenant' => 'tenant_a'])
        );
        self::assertEquals(
            [['ticket_id' => '122', 'ticket_type' => 'alert']],
            $ecotone->sendQueryWithRouting('getInProgressTickets', metadata: ['tenant' => 'tenant_b'])
        );

        $ecotone->sendCommand(
            new RegisterTicket('124', 'Johnny', 'alert'),
            metadata: ['tenant' => 'tenant_b']
        );
        $ecotone->sendCommand(
            new CloseTicket('123'),
            metadata: ['tenant' => 'tenant_a']
        );

        self::assertEquals(
            [],
            $ecotone->sendQueryWithRouting('getInProgressTickets', metadata: ['tenant' => 'tenant_a'])
        );
        self::assertEquals(
            [
                ['ticket_id' => '122', 'ticket_type' => 'alert'],
                ['ticket_id' => '124', 'ticket_type' => 'alert'],
            ],
            $ecotone->sendQueryWithRouting('getInProgressTickets', metadata: ['tenant' => 'tenant_b'])
        );
    }

    public function test_building_asynchronous_event_driven_projection_with_multi_tenancy(): void
    {
        $this->initializeMultiTenantDefaultStream();

        $projection = $this->createAsyncMultiTenantProjection();

        $ecotone = $this->bootstrapFlowTesting(
            classesToResolve: [get_class($projection), Ticket::class, TicketEventConverter::class],
            containerOrAvailableServices: [
                $projection,
                new TicketEventConverter(),
                'tenant_a_connection' => $this->connectionForTenantA(),
                'tenant_b_connection' => $this->connectionForTenantB(),
            ],
            extensionObjects: [
                EventSourcingConfiguration::createWithDefaults(),
                MultiTenantConfiguration::create('tenant', ['tenant_a' => 'tenant_a_connection', 'tenant_b' => 'tenant_b_connection', ]),
                SimpleMessageChannelBuilder::createQueueChannel('async_projection_channel'),
                PollingMetadata::create('async_projection_channel')->withExecutionAmountLimit(3)->withExecutionTimeLimitInMilliseconds(5000),
            ],
            enabledModules: [ModulePackageList::EVENT_SOURCING_PACKAGE, ModulePackageList::DBAL_PACKAGE, ],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );

        $ecotone->sendCommand(
            new RegisterTicket('123', 'Johnny', 'alert'),
            metadata: ['tenant' => 'tenant_a']
        );
        $ecotone->sendCommand(
            new RegisterTicket('122', 'Johnny', 'alert'),
            metadata: ['tenant' => 'tenant_b']
        );
        $ecotone->run('async_projection_channel');

        self::assertEquals(
            [['ticket_id' => '123', 'ticket_type' => 'alert']],
            $ecotone->sendQueryWithRouting('getInProgressTickets', metadata: ['tenant' => 'tenant_a'])
        );
        self::assertEquals(
            [['ticket_id' => '122', 'ticket_type' => 'alert']],
            $ecotone->sendQueryWithRouting('getInProgressTickets', metadata: ['tenant' => 'tenant_b'])
        );

        $ecotone->sendCommand(
            new RegisterTicket('124', 'Johnny', 'alert'),
            metadata: ['tenant' => 'tenant_b']
        );
        $ecotone->sendCommand(
            new CloseTicket('123'),
            metadata: ['tenant' => 'tenant_a']
        );

        $ecotone->run('async_projection_channel');

        self::assertEquals(
            [],
            $ecotone->sendQueryWithRouting('getInProgressTickets', metadata: ['tenant' => 'tenant_a'])
        );
        self::assertEquals(
            [
                ['ticket_id' => '122', 'ticket_type' => 'alert'],
                ['ticket_id' => '124', 'ticket_type' => 'alert'],
            ],
            $ecotone->sendQueryWithRouting('getInProgressTickets', metadata: ['tenant' => 'tenant_b'])
        );
    }

    public function test_multi_tenancy_do_work_with_polling_endpoint(): void
    {
        $this->initializeMultiTenantDefaultStream();

        $projection = $this->createPollingMultiTenantProjection();

        $ecotone = $this->bootstrapFlowTesting(
            classesToResolve: [get_class($projection), Ticket::class, TicketEventConverter::class],
            containerOrAvailableServices: [
                $projection,
                new TicketEventConverter(),
                'tenant_a_connection' => $this->connectionForTenantA(),
                'tenant_b_connection' => $this->connectionForTenantB(),
            ],
            extensionObjects: [
                EventSourcingConfiguration::createWithDefaults(),
                MultiTenantConfiguration::create('tenant', ['tenant_a' => 'tenant_a_connection', 'tenant_b' => 'tenant_b_connection', ]),
            ],
            enabledModules: [ModulePackageList::EVENT_SOURCING_PACKAGE, ModulePackageList::DBAL_PACKAGE, ],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );

        $ecotone->sendCommand(
            new RegisterTicket('123', 'Johnny', 'alert'),
            metadata: ['tenant' => 'tenant_a']
        );

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Lack of context about tenant in Message Headers. Please add `tenant` header metadata to your message.');

        // Polling projection without tenant context should throw exception
        $ecotone->triggerProjection('polling_multi_tenant_projection');
    }

    public function test_a_finishing_run_of_a_polling_projection_has_no_tenant_to_project_for(): void
    {
        $this->initializeMultiTenantDefaultStream();
        $projection = $this->createPollingMultiTenantProjection();
        $ecotone = $this->bootstrapFlowTesting(
            classesToResolve: [get_class($projection), Ticket::class, TicketEventConverter::class],
            containerOrAvailableServices: [
                $projection,
                new TicketEventConverter(),
                'tenant_a_connection' => $this->connectionForTenantA(),
                'tenant_b_connection' => $this->connectionForTenantB(),
            ],
            extensionObjects: [
                EventSourcingConfiguration::createWithDefaults(),
                MultiTenantConfiguration::create(tenantHeaderName: 'tenant', tenantToConnectionMapping: ['tenant_a' => 'tenant_a_connection', 'tenant_b' => 'tenant_b_connection']),
            ],
            enabledModules: [ModulePackageList::EVENT_SOURCING_PACKAGE, ModulePackageList::DBAL_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
        $ecotone->sendCommand(new RegisterTicket(ticketId: '123', assignedPerson: 'Johnny', ticketType: 'alert'), metadata: ['tenant' => 'tenant_a']);

        $this->expectExceptionMessage('Lack of context about tenant in Message Headers. Please add `tenant` header metadata to your message.');

        $ecotone->run('polling_multi_tenant_projection_runner', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
    }

    public function test_multi_tenant_connection_with_projection_requires_licence(): void
    {
        $projection = new #[Projection('test'), FromStream('test_stream')] class {
            #[EventHandler('*')]
            public function handle(array $event): void
            {
            }
        };

        $this->expectException(LicensingException::class);

        $this->bootstrapFlowTesting(
            [$projection::class],
            [$projection],
            extensionObjects: [
                MultiTenantConfiguration::create('tenant', ['tenant_a' => 'tenant_a_connection', 'tenant_b' => 'tenant_b_connection', ]),
            ],
            enabledModules: [ModulePackageList::EVENT_SOURCING_PACKAGE, ModulePackageList::DBAL_PACKAGE, ],
        );
    }

    private function createMultiTenantProjection(): object
    {
        return new #[Projection('multi_tenant_projection'), FromAggregateStream(Ticket::class)] class () {
            #[QueryHandler('getInProgressTickets')]
            public function getTickets(#[Reference(DbalConnectionFactory::class)] ConnectionFactory $connectionFactory): array
            {
                return $this->getConnection($connectionFactory)->executeQuery(<<<SQL
                        SELECT * FROM in_progress_tickets ORDER BY ticket_id ASC
                    SQL)->fetchAllAssociative();
            }

            #[EventHandler(endpointId: 'multiTenantProjection.addTicket')]
            public function addTicket(TicketWasRegistered $event, #[Reference(DbalConnectionFactory::class)] ConnectionFactory $connectionFactory): void
            {
                $this->getConnection($connectionFactory)->executeStatement(<<<SQL
                        INSERT INTO in_progress_tickets VALUES (?,?)
                    SQL, [$event->getTicketId(), $event->getTicketType()]);
            }

            #[EventHandler(endpointId: 'multiTenantProjection.closeTicket')]
            public function closeTicket(TicketWasClosed $event, #[Reference(DbalConnectionFactory::class)] ConnectionFactory $connectionFactory): void
            {
                $this->getConnection($connectionFactory)->executeStatement(<<<SQL
                        DELETE FROM in_progress_tickets WHERE ticket_id = ?
                    SQL, [$event->getTicketId()]);
            }

            #[ProjectionInitialization]
            public function initialization(#[Reference(DbalConnectionFactory::class)] ConnectionFactory $connectionFactory): void
            {
                $this->getConnection($connectionFactory)->executeStatement(<<<SQL
                        CREATE TABLE IF NOT EXISTS in_progress_tickets (
                            ticket_id VARCHAR(36) PRIMARY KEY,
                            ticket_type VARCHAR(25)
                        )
                    SQL);
            }

            #[ProjectionDelete]
            public function delete(#[Reference(DbalConnectionFactory::class)] ConnectionFactory $connectionFactory): void
            {
                $this->getConnection($connectionFactory)->executeStatement(<<<SQL
                        DROP TABLE IF EXISTS in_progress_tickets
                    SQL);
            }

            #[ProjectionReset]
            public function reset(#[Reference(DbalConnectionFactory::class)] ConnectionFactory $connectionFactory): void
            {
                $this->getConnection($connectionFactory)->executeStatement(<<<SQL
                        DELETE FROM in_progress_tickets
                    SQL);
            }

            private function getConnection(ConnectionFactory $connectionFactory): Connection
            {
                return $connectionFactory->createContext()->getDbalConnection();
            }
        };
    }

    private function createAsyncMultiTenantProjection(): object
    {
        return new #[Asynchronous('async_projection_channel'), Projection('async_multi_tenant_projection'), FromAggregateStream(Ticket::class)] class () {
            #[QueryHandler('getInProgressTickets')]
            public function getTickets(#[Reference(DbalConnectionFactory::class)] ConnectionFactory $connectionFactory): array
            {
                return $this->getConnection($connectionFactory)->executeQuery(<<<SQL
                        SELECT * FROM in_progress_tickets ORDER BY ticket_id ASC
                    SQL)->fetchAllAssociative();
            }

            #[EventHandler(endpointId: 'asyncMultiTenantProjection.addTicket')]
            public function addTicket(TicketWasRegistered $event, #[Reference(DbalConnectionFactory::class)] ConnectionFactory $connectionFactory): void
            {
                $this->getConnection($connectionFactory)->executeStatement(<<<SQL
                        INSERT INTO in_progress_tickets VALUES (?,?)
                    SQL, [$event->getTicketId(), $event->getTicketType()]);
            }

            #[EventHandler(endpointId: 'asyncMultiTenantProjection.closeTicket')]
            public function closeTicket(TicketWasClosed $event, #[Reference(DbalConnectionFactory::class)] ConnectionFactory $connectionFactory): void
            {
                $this->getConnection($connectionFactory)->executeStatement(<<<SQL
                        DELETE FROM in_progress_tickets WHERE ticket_id = ?
                    SQL, [$event->getTicketId()]);
            }

            #[ProjectionInitialization]
            public function initialization(#[Reference(DbalConnectionFactory::class)] ConnectionFactory $connectionFactory): void
            {
                $this->getConnection($connectionFactory)->executeStatement(<<<SQL
                        CREATE TABLE IF NOT EXISTS in_progress_tickets (
                            ticket_id VARCHAR(36) PRIMARY KEY,
                            ticket_type VARCHAR(25)
                        )
                    SQL);
            }

            #[ProjectionDelete]
            public function delete(#[Reference(DbalConnectionFactory::class)] ConnectionFactory $connectionFactory): void
            {
                $this->getConnection($connectionFactory)->executeStatement(<<<SQL
                        DROP TABLE IF EXISTS in_progress_tickets
                    SQL);
            }

            #[ProjectionReset]
            public function reset(#[Reference(DbalConnectionFactory::class)] ConnectionFactory $connectionFactory): void
            {
                $this->getConnection($connectionFactory)->executeStatement(<<<SQL
                        DELETE FROM in_progress_tickets
                    SQL);
            }

            private function getConnection(ConnectionFactory $connectionFactory): Connection
            {
                return $connectionFactory->createContext()->getDbalConnection();
            }
        };
    }

    private function createPollingMultiTenantProjection(): object
    {
        return new #[Projection('polling_multi_tenant_projection'), Polling('polling_multi_tenant_projection_runner'), FromAggregateStream(Ticket::class)] class () {
            #[QueryHandler('getInProgressTickets')]
            public function getTickets(#[Reference(DbalConnectionFactory::class)] ConnectionFactory $connectionFactory): array
            {
                return $this->getConnection($connectionFactory)->executeQuery(<<<SQL
                        SELECT * FROM in_progress_tickets ORDER BY ticket_id ASC
                    SQL)->fetchAllAssociative();
            }

            #[EventHandler(endpointId: 'pollingMultiTenantProjection.addTicket')]
            public function addTicket(TicketWasRegistered $event, #[Reference(DbalConnectionFactory::class)] ConnectionFactory $connectionFactory): void
            {
                $this->getConnection($connectionFactory)->executeStatement(<<<SQL
                        INSERT INTO in_progress_tickets VALUES (?,?)
                    SQL, [$event->getTicketId(), $event->getTicketType()]);
            }

            #[EventHandler(endpointId: 'pollingMultiTenantProjection.closeTicket')]
            public function closeTicket(TicketWasClosed $event, #[Reference(DbalConnectionFactory::class)] ConnectionFactory $connectionFactory): void
            {
                $this->getConnection($connectionFactory)->executeStatement(<<<SQL
                        DELETE FROM in_progress_tickets WHERE ticket_id = ?
                    SQL, [$event->getTicketId()]);
            }

            #[ProjectionInitialization]
            public function initialization(#[Reference(DbalConnectionFactory::class)] ConnectionFactory $connectionFactory): void
            {
                $this->getConnection($connectionFactory)->executeStatement(<<<SQL
                        CREATE TABLE IF NOT EXISTS in_progress_tickets (
                            ticket_id VARCHAR(36) PRIMARY KEY,
                            ticket_type VARCHAR(25)
                        )
                    SQL);
            }

            #[ProjectionDelete]
            public function delete(#[Reference(DbalConnectionFactory::class)] ConnectionFactory $connectionFactory): void
            {
                $this->getConnection($connectionFactory)->executeStatement(<<<SQL
                        DROP TABLE IF EXISTS in_progress_tickets
                    SQL);
            }

            #[ProjectionReset]
            public function reset(#[Reference(DbalConnectionFactory::class)] ConnectionFactory $connectionFactory): void
            {
                $this->getConnection($connectionFactory)->executeStatement(<<<SQL
                        DELETE FROM in_progress_tickets
                    SQL);
            }

            private function getConnection(ConnectionFactory $connectionFactory): Connection
            {
                return $connectionFactory->createContext()->getDbalConnection();
            }
        };
    }

    private function initializeMultiTenantDefaultStream(): void
    {
        foreach ([$this->connectionForTenantA(), $this->connectionForTenantB()] as $connectionFactory) {
            $connection = $connectionFactory->createContext()->getDbalConnection();
            (new EventStreamTableManager([StreamTableRegistry::DEFAULT_STREAM], true))->createTable($connection);
            (new ProjectionStateTableManager(ProjectionStateTableManager::DEFAULT_TABLE_NAME, true))->createTable($connection);
        }
    }
}
