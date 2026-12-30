<?php

declare(strict_types=1);

namespace Test\Ecotone\EventSourcing\Integration;

use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\Headers;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\Attribute\Reference;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\Dbal\ExtensionObject\DbalBackedMessageChannelBuilder;
use Ecotone\Api\EventSourcing\EmitToStream;
use Ecotone\Api\EventSourcing\EventStore;
use Ecotone\Api\EventSourcing\EventStreamEmitter;
use Ecotone\Api\EventSourcing\Stream;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\TestConfiguration;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Projecting\FromAggregateStream;
use Ecotone\Api\Projecting\FromStream;
use Ecotone\Api\Projecting\Projection;
use Ecotone\Api\Projecting\ProjectionFlush;
use Ecotone\EventSourcing\StreamTableRegistry;
use Ecotone\Messaging\Config\ConfigurationException;
use Ecotone\Test\LicenceTesting;
use PHPUnit\Framework\Attributes\DataProvider;
use Test\Ecotone\EventSourcing\EventSourcingMessagingTestCase;
use Test\Ecotone\EventSourcing\Fixture\Ticket\Command\RegisterTicket;
use Test\Ecotone\EventSourcing\Fixture\Ticket\Event\TicketWasRegistered;
use Test\Ecotone\EventSourcing\Fixture\Ticket\Ticket;
use Test\Ecotone\EventSourcing\Fixture\Ticket\TicketEventConverter;
use Test\Ecotone\EventSourcing\Fixture\TicketEmittingProjection\TicketListUpdated;
use Test\Ecotone\EventSourcing\Fixture\TicketEmittingProjection\TicketListUpdatedConverter;

/**
 * @internal
 */
/**
 * licence Apache-2.0
 * @internal
 */
final class EventStreamEmitterStreamTest extends EventSourcingMessagingTestCase
{
    private const EMIT_OUTSIDE_PROJECTION_MESSAGE = 'EventStreamEmitter::emit() was called where no projection is handling an event. '
        . 'emit() links events to the stream of the projection handling the current event, and there is none on this path, so there is no stream to link them to. '
        . "Call emit() from a #[Projection]'s event handler or its #[ProjectionFlush] method, or, to write events from any other handler, "
        . 'call EventStreamEmitter::linkTo($streamName, $events) and declare that stream with #[Stream($streamName)] on the class that owns it.';

    public function test_emitting_without_stream_attribute_writes_to_default_table(): void
    {
        $projection = new #[Projection('emitting_to_default_stream'), FromAggregateStream(Ticket::class)] class () {
            #[EventHandler(endpointId: 'emittingToDefaultStream.addTicket')]
            public function addTicket(TicketWasRegistered $event, EventStreamEmitter $eventStreamEmitter): void
            {
                $eventStreamEmitter->emit([new TicketListUpdated($event->getTicketId())]);
            }
        };

        $ecotone = $this->bootstrap($projection);
        $ecotone->sendCommand(new RegisterTicket('123', 'Johnny', 'alert'));

        $eventStore = $ecotone->getGateway(EventStore::class);
        $events = $eventStore->load(StreamTableRegistry::DEFAULT_STREAM);

        self::assertSame(
            [TicketWasRegistered::class, TicketListUpdated::class],
            array_map(fn ($event) => $event->eventName, $events)
        );
        self::assertFalse(self::tableExists($this->getConnection(), 'emitted_notifications'));
    }

    #[DataProvider('licences')]
    public function test_emitting_writes_to_the_stream_the_projection_emits_to(?string $licenceKey): void
    {
        $projection = new #[Projection('emitting_to_its_stream'), FromAggregateStream(Ticket::class), EmitToStream('emitted_notifications')] class () {
            #[EventHandler(endpointId: 'emittingToItsStream.addTicket')]
            public function addTicket(TicketWasRegistered $event, EventStreamEmitter $eventStreamEmitter): void
            {
                $eventStreamEmitter->emit([new TicketListUpdated($event->getTicketId())]);
            }
        };

        $ecotone = $this->bootstrap($projection, $licenceKey);
        $ecotone->sendCommand(new RegisterTicket('123', 'Johnny', 'alert'));

        $eventStore = $ecotone->getGateway(EventStore::class);
        self::assertSame(
            [TicketWasRegistered::class],
            array_map(fn ($event) => $event->eventName, $eventStore->load('ecotone_event_stream'))
        );
        self::assertEquals(
            [new TicketListUpdated('123')],
            array_map(fn ($event) => $event->getPayload(), $eventStore->load('emitted_notifications'))
        );
    }

    #[DataProvider('licences')]
    public function test_emitting_from_a_flush_method_writes_to_the_stream_the_projection_emits_to(?string $licenceKey): void
    {
        $projection = new #[Projection('emitting_on_flush'), FromAggregateStream(Ticket::class), EmitToStream('emitted_notifications')] class () {
            private array $ticketIds = [];

            #[EventHandler(endpointId: 'emittingOnFlush.addTicket')]
            public function addTicket(TicketWasRegistered $event): void
            {
                $this->ticketIds[] = $event->getTicketId();
            }

            #[ProjectionFlush]
            public function flush(#[Reference] EventStreamEmitter $eventStreamEmitter): void
            {
                $eventStreamEmitter->emit(array_map(fn (string $ticketId) => new TicketListUpdated($ticketId), $this->ticketIds));
                $this->ticketIds = [];
            }
        };

        $ecotone = $this->bootstrap($projection, $licenceKey);
        $ecotone->sendCommand(new RegisterTicket('123', 'Johnny', 'alert'));

        self::assertEquals(
            [new TicketListUpdated('123')],
            array_map(fn ($event) => $event->getPayload(), $ecotone->getGateway(EventStore::class)->load('emitted_notifications'))
        );
    }

    #[DataProvider('licences')]
    public function test_an_emitted_event_is_stored_without_the_name_of_the_projection_that_emitted_it(?string $licenceKey): void
    {
        $projection = new #[Projection('projection_kept_off_the_event'), FromAggregateStream(Ticket::class), EmitToStream('emitted_notifications')] class () {
            #[EventHandler(endpointId: 'projectionKeptOffTheEvent.addTicket')]
            public function addTicket(TicketWasRegistered $event, EventStreamEmitter $eventStreamEmitter): void
            {
                $eventStreamEmitter->emit([new TicketListUpdated($event->getTicketId())]);
            }
        };

        $ecotone = $this->bootstrap($projection, $licenceKey);
        $ecotone->sendCommand(new RegisterTicket('123', 'Johnny', 'alert'));

        $stored = $ecotone->getGateway(EventStore::class)->load('emitted_notifications');
        self::assertCount(1, $stored);
        self::assertNotContains('projection_kept_off_the_event', $stored[0]->metadata);
    }

    public function test_an_emitted_event_is_published_without_the_name_of_the_projection_that_emitted_it(): void
    {
        $projection = new #[Projection('projection_kept_off_the_message'), FromAggregateStream(Ticket::class), EmitToStream('emitted_notifications')] class () {
            #[EventHandler(endpointId: 'projectionKeptOffTheMessage.addTicket')]
            public function addTicket(TicketWasRegistered $event, EventStreamEmitter $eventStreamEmitter): void
            {
                $eventStreamEmitter->emit([new TicketListUpdated($event->getTicketId())]);
            }
        };
        $subscriber = new class () {
            private array $headersOfEmittedEvents = [];

            #[EventHandler(endpointId: 'subscriberOfEmittedEvents.whenEmitted')]
            public function whenEmitted(TicketListUpdated $event, #[Headers] array $headers): void
            {
                $this->headersOfEmittedEvents[] = $headers;
            }

            #[QueryHandler('getHeadersOfEmittedEvents')]
            public function headersOfEmittedEvents(): array
            {
                return $this->headersOfEmittedEvents;
            }
        };

        $ecotone = $this->bootstrap($projection, null, $subscriber);
        $ecotone->sendCommand(new RegisterTicket('123', 'Johnny', 'alert'));

        $published = $ecotone->sendQueryWithRouting('getHeadersOfEmittedEvents');
        self::assertCount(1, $published);
        self::assertNotContains('projection_kept_off_the_message', $published[0]);
    }

    #[DataProvider('licences')]
    public function test_emitting_to_a_stream_of_ecotone_1x_appends_to_the_events_already_in_it(?string $licenceKey): void
    {
        $downstream = $this->projectionReadingTheStreamOfEcotone1x();
        $applicationBeforeTheUpgrade = $this->bootstrap(
            new #[Stream(legacyStreamName: 'projection_ticket_list')] class () {
                #[CommandHandler('recordTicketListUpdate')]
                public function record(string $ticketId, EventStreamEmitter $eventStreamEmitter): void
                {
                    $eventStreamEmitter->linkTo('projection_ticket_list', [new TicketListUpdated($ticketId)]);
                }
            },
            $licenceKey,
            $downstream,
        );
        $applicationBeforeTheUpgrade->sendCommandWithRouting('recordTicketListUpdate', '100');
        self::assertSame(['100'], $applicationBeforeTheUpgrade->sendQueryWithRouting('getUpdatedTickets'));

        $projection = new #[Projection('ticket_list'), FromAggregateStream(Ticket::class), EmitToStream(legacyStreamName: 'projection_ticket_list')] class () {
            #[EventHandler(endpointId: 'ticketList.addTicket')]
            public function addTicket(TicketWasRegistered $event, EventStreamEmitter $eventStreamEmitter): void
            {
                $eventStreamEmitter->emit([new TicketListUpdated($event->getTicketId())]);
            }
        };
        $ecotone = $this->bootstrap($projection, $licenceKey, $downstream);
        $ecotone->sendCommand(new RegisterTicket('123', 'Johnny', 'alert'));

        self::assertEquals(
            [new TicketListUpdated('100'), new TicketListUpdated('123')],
            array_map(fn ($event) => $event->getPayload(), $ecotone->getGateway(EventStore::class)->load('projection_ticket_list'))
        );
        self::assertSame(['100', '123'], $ecotone->sendQueryWithRouting('getUpdatedTickets'));
    }

    #[DataProvider('licences')]
    public function test_emitting_to_a_stream_on_another_connection_stores_the_event_on_that_connection(?string $licenceKey): void
    {
        $projection = new #[Projection('emitting_to_the_reporting_connection'), FromAggregateStream(Ticket::class), EmitToStream('emitted_notifications', connectionReferenceName: 'reporting_connection')] class () {
            #[EventHandler(endpointId: 'emittingToTheReportingConnection.addTicket')]
            public function addTicket(TicketWasRegistered $event, EventStreamEmitter $eventStreamEmitter): void
            {
                $eventStreamEmitter->emit([new TicketListUpdated($event->getTicketId())]);
            }
        };
        $ecotone = $this->bootstrapFlowTesting(
            classesToResolve: [Ticket::class, TicketEventConverter::class, TicketListUpdatedConverter::class, TicketListUpdated::class, $projection::class],
            containerOrAvailableServices: [
                $projection,
                new TicketEventConverter(),
                new TicketListUpdatedConverter(),
                DbalConnectionFactory::class => $this->connectionForTenantA(),
                'reporting_connection' => $this->connectionForTenantB(),
            ],
            enabledModules: [ModulePackageList::DBAL_PACKAGE, ModulePackageList::EVENT_SOURCING_PACKAGE],
            pathToRootCatalog: __DIR__ . '/../../',
            licenceKey: $licenceKey,
            testConfiguration: TestConfiguration::createWithDefaults()->withDefaultInstantRetries(false),
        );

        $ecotone->sendCommand(new RegisterTicket('123', 'Johnny', 'alert'));

        $emitted = fn (FlowTestSupport $application): array => array_map(fn ($event) => $event->getPayload(), $application->getGateway(EventStore::class)->load('emitted_notifications'));
        self::assertEquals([new TicketListUpdated('123')], $emitted($ecotone));
        self::assertEquals([new TicketListUpdated('123')], $emitted($this->applicationReadingEmittedNotificationsOn($this->connectionForTenantB())));
        self::assertSame([], $emitted($this->applicationReadingEmittedNotificationsOn($this->connectionForTenantA())));
    }

    #[DataProvider('licences')]
    public function test_an_asynchronous_projection_emits_to_the_stream_the_projection_emits_to(?string $licenceKey): void
    {
        $projection = new #[Projection('emitting_asynchronously'), Asynchronous('emitting_projections'), FromAggregateStream(Ticket::class), EmitToStream('emitted_notifications')] class () {
            #[EventHandler(endpointId: 'emittingAsynchronously.addTicket')]
            public function addTicket(TicketWasRegistered $event, EventStreamEmitter $eventStreamEmitter): void
            {
                $eventStreamEmitter->emit([new TicketListUpdated($event->getTicketId())]);
            }
        };
        $ecotone = $this->bootstrapFlowTesting(
            classesToResolve: [Ticket::class, TicketEventConverter::class, TicketListUpdatedConverter::class, TicketListUpdated::class, $projection::class],
            containerOrAvailableServices: [
                $projection,
                new TicketEventConverter(),
                new TicketListUpdatedConverter(),
                DbalConnectionFactory::class => $this->getConnectionFactory(),
            ],
            extensionObjects: [DbalBackedMessageChannelBuilder::create('emitting_projections')],
            enabledModules: [ModulePackageList::DBAL_PACKAGE, ModulePackageList::EVENT_SOURCING_PACKAGE],
            pathToRootCatalog: __DIR__ . '/../../',
            licenceKey: $licenceKey,
            testConfiguration: TestConfiguration::createWithDefaults()->withDefaultInstantRetries(false),
        );
        $eventStore = $ecotone->getGateway(EventStore::class);

        $ecotone->sendCommand(new RegisterTicket('123', 'Johnny', 'alert'));
        self::assertSame([], $eventStore->load('emitted_notifications'));

        $ecotone->run('emitting_projections', ExecutionPollingMetadata::createWithTestingSetup());

        self::assertEquals(
            [new TicketListUpdated('123')],
            array_map(fn ($event) => $event->getPayload(), $eventStore->load('emitted_notifications'))
        );
        self::assertSame(
            [TicketWasRegistered::class],
            array_map(fn ($event) => $event->eventName, $eventStore->load('ecotone_event_stream'))
        );
    }

    #[DataProvider('licences')]
    public function test_emitting_in_a_flow_test_without_a_connection_writes_to_the_stream_the_projection_emits_to(?string $licenceKey): void
    {
        $projection = new #[Projection('emitting_in_memory'), FromAggregateStream(Ticket::class), EmitToStream('emitted_notifications')] class () {
            #[EventHandler(endpointId: 'emittingInMemory.addTicket')]
            public function addTicket(TicketWasRegistered $event, EventStreamEmitter $eventStreamEmitter): void
            {
                $eventStreamEmitter->emit([new TicketListUpdated($event->getTicketId())]);
            }
        };
        $ecotone = $this->bootstrapFlowTesting(
            classesToResolve: [Ticket::class, TicketEventConverter::class, TicketListUpdatedConverter::class, TicketListUpdated::class, $projection::class],
            containerOrAvailableServices: [$projection, new TicketEventConverter(), new TicketListUpdatedConverter()],
            enabledModules: [ModulePackageList::DBAL_PACKAGE, ModulePackageList::EVENT_SOURCING_PACKAGE],
            pathToRootCatalog: __DIR__ . '/../../',
            licenceKey: $licenceKey,
            testConfiguration: TestConfiguration::createWithDefaults()->withDefaultInstantRetries(false),
        );

        $ecotone->sendCommand(new RegisterTicket('123', 'Johnny', 'alert'));

        $eventStore = $ecotone->getGateway(EventStore::class);
        self::assertEquals(
            [new TicketListUpdated('123')],
            array_map(fn ($event) => $event->getPayload(), $eventStore->load('emitted_notifications'))
        );
        self::assertSame(
            [TicketWasRegistered::class],
            array_map(fn ($event) => $event->eventName, $eventStore->load('ecotone_event_stream'))
        );
    }

    #[DataProvider('licences')]
    public function test_two_projections_emit_to_the_same_stream(?string $licenceKey): void
    {
        $registered = new #[Projection('registered_tickets'), FromAggregateStream(Ticket::class), EmitToStream('emitted_notifications')] class () {
            #[EventHandler(endpointId: 'registeredTickets.addTicket')]
            public function addTicket(TicketWasRegistered $event, EventStreamEmitter $eventStreamEmitter): void
            {
                $eventStreamEmitter->emit([new TicketListUpdated('registered-' . $event->getTicketId())]);
            }
        };
        $audited = new #[Projection('audited_tickets'), FromAggregateStream(Ticket::class), EmitToStream('emitted_notifications')] class () {
            #[EventHandler(endpointId: 'auditedTickets.addTicket')]
            public function addTicket(TicketWasRegistered $event, EventStreamEmitter $eventStreamEmitter): void
            {
                $eventStreamEmitter->emit([new TicketListUpdated('audited-' . $event->getTicketId())]);
            }
        };

        $ecotone = $this->bootstrap($registered, $licenceKey, $audited);
        $ecotone->sendCommand(new RegisterTicket('123', 'Johnny', 'alert'));

        self::assertEqualsCanonicalizing(
            [new TicketListUpdated('registered-123'), new TicketListUpdated('audited-123')],
            array_map(fn ($event) => $event->getPayload(), $ecotone->getGateway(EventStore::class)->load('emitted_notifications'))
        );
    }

    #[DataProvider('licences')]
    public function test_emitting_to_a_stream_another_class_declares_the_same_way(?string $licenceKey): void
    {
        $projection = new #[Projection('emitting_to_a_shared_stream'), FromAggregateStream(Ticket::class), EmitToStream('emitted_notifications')] class () {
            #[EventHandler(endpointId: 'emittingToASharedStream.addTicket')]
            public function addTicket(TicketWasRegistered $event, EventStreamEmitter $eventStreamEmitter): void
            {
                $eventStreamEmitter->emit([new TicketListUpdated($event->getTicketId())]);
            }
        };
        $notifications = new #[Stream('emitted_notifications')] class () {
            #[CommandHandler('notifyAboutTicket')]
            public function notify(string $ticketId, EventStreamEmitter $eventStreamEmitter): void
            {
                $eventStreamEmitter->linkTo('emitted_notifications', [new TicketListUpdated($ticketId)]);
            }
        };

        $ecotone = $this->bootstrap($projection, $licenceKey, $notifications);
        $ecotone->sendCommandWithRouting('notifyAboutTicket', '100');
        $ecotone->sendCommand(new RegisterTicket('123', 'Johnny', 'alert'));

        self::assertEquals(
            [new TicketListUpdated('100'), new TicketListUpdated('123')],
            array_map(fn ($event) => $event->getPayload(), $ecotone->getGateway(EventStore::class)->load('emitted_notifications'))
        );
    }

    public function test_emitting_to_a_stream_another_class_declares_as_a_stream_of_ecotone_1x_is_refused(): void
    {
        $projection = new #[Projection('emitting_to_a_new_table'), FromAggregateStream(Ticket::class), EmitToStream('projection_ticket_list')] class () {
            #[EventHandler(endpointId: 'emittingToANewTable.addTicket')]
            public function addTicket(TicketWasRegistered $event): void
            {
            }
        };
        $legacyStream = new #[Stream(legacyStreamName: 'projection_ticket_list')] class () {
        };

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage(
            "The stream 'projection_ticket_list' is declared in two ways that store it in different places: "
            . "#[EmitToStream('projection_ticket_list')] on " . $projection::class . " in the table 'projection_ticket_list' on the connection '" . DbalConnectionFactory::class . "', and "
            . "#[Stream(legacyStreamName: 'projection_ticket_list')] on " . $legacyStream::class . " in the table '_" . sha1('projection_ticket_list') . "' on the connection '" . DbalConnectionFactory::class . "'. "
            . 'A stream has one table on one connection, so the events written through one declaration would never be read through the other. '
            . "Declare it the same way in both places: #[EmitToStream(legacyStreamName: 'projection_ticket_list')] on the first or #[Stream('projection_ticket_list')] on the second. "
            . 'Or name another stream in one of them.'
        );

        $this->bootstrap($projection, LicenceTesting::VALID_LICENCE, $legacyStream);
    }

    public function test_two_projections_emitting_to_one_stream_on_different_connections_are_refused(): void
    {
        $onDefaultConnection = new #[Projection('emitting_on_the_default_connection'), FromAggregateStream(Ticket::class), EmitToStream('emitted_notifications')] class () {
            #[EventHandler(endpointId: 'emittingOnTheDefaultConnection.addTicket')]
            public function addTicket(TicketWasRegistered $event): void
            {
            }
        };
        $onReportingConnection = new #[Projection('emitting_on_the_reporting_connection'), FromAggregateStream(Ticket::class), EmitToStream('emitted_notifications', connectionReferenceName: 'reporting_connection')] class () {
            #[EventHandler(endpointId: 'emittingOnTheReportingConnection.addTicket')]
            public function addTicket(TicketWasRegistered $event): void
            {
            }
        };

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage(
            "The stream 'emitted_notifications' is declared in two ways that store it in different places: "
            . "#[EmitToStream('emitted_notifications')] on " . $onDefaultConnection::class . " in the table 'emitted_notifications' on the connection '" . DbalConnectionFactory::class . "', and "
            . "#[EmitToStream('emitted_notifications', connectionReferenceName: 'reporting_connection')] on " . $onReportingConnection::class . " in the table 'emitted_notifications' on the connection 'reporting_connection'. "
            . 'A stream has one table on one connection, so the events written through one declaration would never be read through the other. '
            . "Declare it the same way in both places: #[EmitToStream('emitted_notifications', connectionReferenceName: 'reporting_connection')] on the first or #[EmitToStream('emitted_notifications')] on the second. "
            . 'Or name another stream in one of them.'
        );

        $this->bootstrap($onDefaultConnection, LicenceTesting::VALID_LICENCE, $onReportingConnection);
    }

    #[DataProvider('licences')]
    public function test_emitting_explicitly_to_the_default_stream_of_the_aggregate_the_projection_reads(?string $licenceKey): void
    {
        $projection = new #[Projection('emitting_beside_its_aggregate'), FromAggregateStream(Ticket::class), EmitToStream('ecotone_event_stream')] class () {
            private int $handled = 0;

            #[EventHandler(endpointId: 'emittingBesideItsAggregate.addTicket')]
            public function addTicket(TicketWasRegistered $event, EventStreamEmitter $eventStreamEmitter): void
            {
                $this->handled++;
                $eventStreamEmitter->emit([new TicketListUpdated($event->getTicketId())]);
            }

            #[QueryHandler('getHandledCount')]
            public function handledCount(): int
            {
                return $this->handled;
            }
        };

        $ecotone = $this->bootstrap($projection, $licenceKey);
        $ecotone->sendCommand(new RegisterTicket('123', 'Johnny', 'alert'));

        self::assertSame(
            [TicketWasRegistered::class, TicketListUpdated::class],
            array_map(fn ($event) => $event->eventName, $ecotone->getGateway(EventStore::class)->load('ecotone_event_stream'))
        );
        self::assertSame(1, $ecotone->sendQueryWithRouting('getHandledCount'));
    }

    #[DataProvider('licences')]
    public function test_emitting_to_a_stream_the_projection_reads_whole_without_handling_what_it_emits(?string $licenceKey): void
    {
        $projection = new #[Projection('emitting_into_what_it_reads'), FromStream('ticket_feed'), EmitToStream('ticket_feed')] class () {
            private int $handled = 0;

            #[EventHandler(endpointId: 'emittingIntoWhatItReads.addTicket')]
            public function addTicket(TicketWasRegistered $event, EventStreamEmitter $eventStreamEmitter): void
            {
                $this->handled++;
                $eventStreamEmitter->emit([new TicketListUpdated($event->getTicketId())]);
            }

            #[QueryHandler('getHandledCount')]
            public function handledCount(): int
            {
                return $this->handled;
            }
        };
        $feed = new class () {
            #[CommandHandler('feedTicket')]
            public function feed(string $ticketId, EventStreamEmitter $eventStreamEmitter): void
            {
                $eventStreamEmitter->linkTo('ticket_feed', [new TicketWasRegistered($ticketId, 'Johnny', 'alert')]);
            }
        };

        $ecotone = $this->bootstrap($projection, $licenceKey, $feed);
        $ecotone->sendCommandWithRouting('feedTicket', '123');

        self::assertSame(
            [TicketWasRegistered::class, TicketListUpdated::class],
            array_map(fn ($event) => $event->eventName, $ecotone->getGateway(EventStore::class)->load('ticket_feed'))
        );
        self::assertSame(1, $ecotone->sendQueryWithRouting('getHandledCount'));
    }

    public function test_emit_to_stream_naming_both_a_stream_and_a_stream_of_ecotone_1x_is_refused(): void
    {
        $projection = new #[Projection('naming_both'), FromAggregateStream(Ticket::class), EmitToStream('ticket_list_updates', legacyStreamName: 'projection_ticket_list')] class () {
            #[EventHandler(endpointId: 'namingBoth.addTicket')]
            public function addTicket(TicketWasRegistered $event): void
            {
            }
        };

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage(
            "#[EmitToStream] names both the stream 'ticket_list_updates' and the Ecotone 1.x stream 'projection_ticket_list', and EventStreamEmitter::emit() writes to one stream. "
            . "A stream Ecotone 1.x created keeps its name, because the projections reading it store their position under it: use #[EmitToStream(legacyStreamName: 'projection_ticket_list')]. "
            . "For a new, empty stream use #[EmitToStream('ticket_list_updates')]."
        );

        $this->bootstrap($projection);
    }

    public function test_emit_to_stream_naming_no_stream_is_refused(): void
    {
        $projection = new #[Projection('naming_none'), FromAggregateStream(Ticket::class), EmitToStream] class () {
            #[EventHandler(endpointId: 'namingNone.addTicket')]
            public function addTicket(TicketWasRegistered $event): void
            {
            }
        };

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage(
            '#[EmitToStream] names no stream, so EventStreamEmitter::emit() has nowhere to write. '
            . "Name the stream: #[EmitToStream('order_list_updates')], or for a stream Ecotone 1.x created, #[EmitToStream(legacyStreamName: 'projection_order_list')]. "
            . 'To emit to the default stream ecotone_event_stream, remove the attribute.'
        );

        $this->bootstrap($projection);
    }

    public function test_a_stream_declared_on_a_projection_is_refused(): void
    {
        $projection = new #[Projection('declaring_a_stream'), FromAggregateStream(Ticket::class), Stream('emitted_notifications')] class () {
            #[EventHandler(endpointId: 'declaringAStream.addTicket')]
            public function addTicket(TicketWasRegistered $event): void
            {
            }
        };

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage(
            '#[Stream] is declared on the projection ' . $projection::class . ', where it could be read as the stream the projection reads or as the stream it emits to. '
            . "Replace it with #[EmitToStream('emitted_notifications')] to make EventStreamEmitter::emit() write there, which also declares the stream for EventStreamEmitter::linkTo(). "
            . "The streams the projection reads are named with #[FromStream] or #[FromAggregateStream]; to declare a stream it reads, move #[Stream('emitted_notifications')] to the class that owns the stream's events, or to any other class Ecotone scans."
        );

        $this->bootstrap($projection);
    }

    public function test_a_stream_of_ecotone_1x_declared_on_a_projection_is_refused(): void
    {
        $projection = new #[Projection('declaring_a_legacy_stream'), FromAggregateStream(Ticket::class), Stream(legacyStreamName: 'projection_ticket_list', connectionReferenceName: 'reporting_connection')] class () {
            #[EventHandler(endpointId: 'declaringALegacyStream.addTicket')]
            public function addTicket(TicketWasRegistered $event): void
            {
            }
        };

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage(
            '#[Stream] is declared on the projection ' . $projection::class . ', where it could be read as the stream the projection reads or as the stream it emits to. '
            . "Replace it with #[EmitToStream(legacyStreamName: 'projection_ticket_list', connectionReferenceName: 'reporting_connection')] to make EventStreamEmitter::emit() write there, which also declares the stream for EventStreamEmitter::linkTo(). "
            . "The streams the projection reads are named with #[FromStream] or #[FromAggregateStream]; to declare a stream it reads, move #[Stream(legacyStreamName: 'projection_ticket_list', connectionReferenceName: 'reporting_connection')] to the class that owns the stream's events, or to any other class Ecotone scans."
        );

        $this->bootstrap($projection);
    }

    public function test_emit_to_stream_on_a_class_that_is_not_a_projection_is_refused(): void
    {
        $handler = new #[EmitToStream('emitted_notifications')] class () {
            #[CommandHandler('emitToStreamOutsideProjection')]
            public function handle(string $ticketId): void
            {
            }
        };

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage(
            '#[EmitToStream] is declared on ' . $handler::class . ', which is not a projection. '
            . 'It names the stream EventStreamEmitter::emit() writes to, and emit() works only where a projection handles an event. '
            . "Add #[Projection] to the class, or declare the stream with #[Stream('emitted_notifications')] and write to it with EventStreamEmitter::linkTo('emitted_notifications', \$events)."
        );

        $this->bootstrap($handler);
    }

    public function test_emitting_without_a_licence_writes_to_the_default_stream(): void
    {
        $projection = new #[Projection('unlicensed_emitting_to_default_stream'), FromAggregateStream(Ticket::class)] class () {
            #[EventHandler(endpointId: 'unlicensedEmittingToDefaultStream.addTicket')]
            public function addTicket(TicketWasRegistered $event, EventStreamEmitter $eventStreamEmitter): void
            {
                $eventStreamEmitter->emit([new TicketListUpdated($event->getTicketId())]);
            }
        };

        $ecotone = $this->bootstrap($projection, licenceKey: null);
        $ecotone->sendCommand(new RegisterTicket('123', 'Johnny', 'alert'));

        self::assertEquals(
            [new TicketListUpdated('123')],
            array_map(
                fn ($event) => $event->getPayload(),
                array_values(array_filter(
                    $ecotone->getGateway(EventStore::class)->load(StreamTableRegistry::DEFAULT_STREAM),
                    fn ($event) => $event->eventName === TicketListUpdated::class
                ))
            )
        );
    }

    public function test_linking_to_the_stream_a_projection_emits_to(): void
    {
        $projection = new #[Projection('linking_to_declared_stream'), FromAggregateStream(Ticket::class), EmitToStream('emitted_notifications')] class () {
            #[EventHandler(endpointId: 'linkingToDeclaredStream.addTicket')]
            public function addTicket(TicketWasRegistered $event, EventStreamEmitter $eventStreamEmitter): void
            {
                $eventStreamEmitter->linkTo('emitted_notifications', [new TicketListUpdated($event->getTicketId())]);
            }
        };

        $ecotone = $this->bootstrap($projection);
        $ecotone->sendCommand(new RegisterTicket('123', 'Johnny', 'alert'));

        self::assertCount(1, $ecotone->getGateway(EventStore::class)->load('emitted_notifications'));
    }

    public function test_linking_without_a_licence_writes_to_the_stream_a_projection_emits_to(): void
    {
        $projection = new #[Projection('unlicensed_linking_to_declared_stream'), FromAggregateStream(Ticket::class), EmitToStream('emitted_notifications')] class () {
            #[EventHandler(endpointId: 'unlicensedLinkingToDeclaredStream.addTicket')]
            public function addTicket(TicketWasRegistered $event, EventStreamEmitter $eventStreamEmitter): void
            {
                $eventStreamEmitter->linkTo('emitted_notifications', [new TicketListUpdated($event->getTicketId())]);
            }
        };

        $ecotone = $this->bootstrap($projection, licenceKey: null);
        $ecotone->sendCommand(new RegisterTicket('123', 'Johnny', 'alert'));

        self::assertEquals(
            [new TicketListUpdated('123')],
            array_map(fn ($event) => $event->getPayload(), $ecotone->getGateway(EventStore::class)->load('emitted_notifications'))
        );
    }

    public function test_emitting_from_a_command_handler_outside_a_projection_is_refused(): void
    {
        $ecotone = $this->bootstrap($this->commandHandlerEmittingOutsideProjection());

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage(self::EMIT_OUTSIDE_PROJECTION_MESSAGE);

        $ecotone->sendCommandWithRouting('emitOutsideProjection', '123');
    }

    public function test_emitting_without_a_licence_from_a_command_handler_outside_a_projection_is_refused(): void
    {
        $ecotone = $this->bootstrap($this->commandHandlerEmittingOutsideProjection(), licenceKey: null);

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage(self::EMIT_OUTSIDE_PROJECTION_MESSAGE);

        $ecotone->sendCommandWithRouting('emitOutsideProjection', '123');
    }

    public function test_linking_to_undeclared_stream_is_rejected(): void
    {
        $projection = new #[Projection('linking_to_undeclared_stream'), FromAggregateStream(Ticket::class)] class () {
            #[EventHandler(endpointId: 'linkingToUndeclaredStream.addTicket')]
            public function addTicket(TicketWasRegistered $event, EventStreamEmitter $eventStreamEmitter): void
            {
                $eventStreamEmitter->linkTo('never_declared_stream', [new TicketListUpdated($event->getTicketId())]);
            }
        };

        $ecotone = $this->bootstrap($projection);

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessageMatches('/never_declared_stream/');

        $ecotone->sendCommand(new RegisterTicket('123', 'Johnny', 'alert'));
    }

    #[DataProvider('licences')]
    public function test_projection_reads_from_emitted_stream(?string $licenceKey): void
    {
        $emitting = new #[Projection('emitting_for_downstream'), FromAggregateStream(Ticket::class), EmitToStream('emitted_notifications')] class () {
            #[EventHandler(endpointId: 'emittingForDownstream.addTicket')]
            public function addTicket(TicketWasRegistered $event, EventStreamEmitter $eventStreamEmitter): void
            {
                $eventStreamEmitter->emit([new TicketListUpdated($event->getTicketId())]);
            }
        };
        $downstream = new #[Projection('downstream_of_emitted'), FromStream('emitted_notifications')] class () {
            private array $updated = [];

            #[EventHandler(endpointId: 'downstreamOfEmitted.onUpdate')]
            public function onUpdate(TicketListUpdated $event): void
            {
                $this->updated[] = $event->ticketId;
            }

            #[QueryHandler('getUpdatedTickets')]
            public function getUpdated(): array
            {
                return $this->updated;
            }
        };

        $ecotone = $this->bootstrap($emitting, $licenceKey, $downstream);

        $ecotone->sendCommand(new RegisterTicket('123', 'Johnny', 'alert'));

        self::assertSame(['123'], $ecotone->sendQueryWithRouting('getUpdatedTickets'));
    }

    public static function licences(): iterable
    {
        yield 'with an Enterprise licence' => [LicenceTesting::VALID_LICENCE];
        yield 'without a licence' => [null];
    }

    private function projectionReadingTheStreamOfEcotone1x(): object
    {
        return new #[Projection('downstream_of_ticket_list'), FromStream('projection_ticket_list')] class () {
            private array $updated = [];

            #[EventHandler(endpointId: 'downstreamOfTicketList.onUpdate')]
            public function onUpdate(TicketListUpdated $event): void
            {
                $this->updated[] = $event->ticketId;
            }

            #[QueryHandler('getUpdatedTickets')]
            public function getUpdated(): array
            {
                return $this->updated;
            }
        };
    }

    private function applicationReadingEmittedNotificationsOn(object $connectionFactory): FlowTestSupport
    {
        $stream = new #[Stream('emitted_notifications')] class () {
        };

        return $this->bootstrapFlowTesting(
            classesToResolve: [$stream::class, TicketListUpdatedConverter::class, TicketListUpdated::class],
            containerOrAvailableServices: [new TicketListUpdatedConverter(), DbalConnectionFactory::class => $connectionFactory],
            enabledModules: [ModulePackageList::DBAL_PACKAGE, ModulePackageList::EVENT_SOURCING_PACKAGE],
            pathToRootCatalog: __DIR__ . '/../../',
        );
    }

    private function commandHandlerEmittingOutsideProjection(): object
    {
        return new class () {
            #[CommandHandler('emitOutsideProjection')]
            public function handle(string $ticketId, EventStreamEmitter $eventStreamEmitter): void
            {
                $eventStreamEmitter->emit([new TicketListUpdated($ticketId)]);
            }
        };
    }

    private function bootstrap(object $projection, ?string $licenceKey = LicenceTesting::VALID_LICENCE, object ...$collaborators): FlowTestSupport
    {
        return $this->bootstrapFlowTesting(
            classesToResolve: [Ticket::class, TicketEventConverter::class, TicketListUpdatedConverter::class, TicketListUpdated::class, $projection::class, ...array_map(fn (object $collaborator) => $collaborator::class, $collaborators)],
            containerOrAvailableServices: [
                $projection,
                ...$collaborators,
                new TicketEventConverter(),
                new TicketListUpdatedConverter(),
                DbalConnectionFactory::class => $this->getConnectionFactory(),
            ],
            enabledModules: [ModulePackageList::DBAL_PACKAGE, ModulePackageList::EVENT_SOURCING_PACKAGE],
            pathToRootCatalog: __DIR__ . '/../../',
            licenceKey: $licenceKey,
            environment: 'prod',
            testConfiguration: TestConfiguration::createWithDefaults()->withDefaultInstantRetries(false),
        );
    }
}
