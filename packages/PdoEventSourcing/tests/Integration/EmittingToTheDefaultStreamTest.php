<?php

declare(strict_types=1);

namespace Test\Ecotone\EventSourcing\Integration;

use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\EventSourcing\EmitToStream;
use Ecotone\Api\EventSourcing\EventSourcingConfiguration;
use Ecotone\Api\EventSourcing\EventStore;
use Ecotone\Api\EventSourcing\EventStreamEmitter;
use Ecotone\Api\EventSourcing\Stream;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\TestConfiguration;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Projecting\FromAggregateStream;
use Ecotone\Api\Projecting\Projection;
use Ecotone\Messaging\Config\ConfigurationException;
use Ecotone\Test\LicenceTesting;
use PHPUnit\Framework\Attributes\DataProvider;
use Test\Ecotone\EventSourcing\EventSourcingMessagingTestCase;
use Test\Ecotone\EventSourcing\Fixture\Ticket\Command\CloseTicket;
use Test\Ecotone\EventSourcing\Fixture\Ticket\Command\RegisterTicket;
use Test\Ecotone\EventSourcing\Fixture\Ticket\Event\TicketWasClosed;
use Test\Ecotone\EventSourcing\Fixture\Ticket\Event\TicketWasRegistered;
use Test\Ecotone\EventSourcing\Fixture\Ticket\Ticket;
use Test\Ecotone\EventSourcing\Fixture\Ticket\TicketEventConverter;
use Test\Ecotone\EventSourcing\Fixture\TicketEmittingProjection\TicketListUpdated;
use Test\Ecotone\EventSourcing\Fixture\TicketEmittingProjection\TicketListUpdatedConverter;

/**
 * licence Apache-2.0
 * @internal
 */
final class EmittingToTheDefaultStreamTest extends EventSourcingMessagingTestCase
{
    #[DataProvider('licences')]
    public function test_emitting_explicitly_to_the_default_stream_keeps_it_in_the_table_the_application_configured(?string $licenceKey): void
    {
        $configuration = EventSourcingConfiguration::createWithDefaults()->withDefaultEventStreamTableName('ticket_events');
        $connections = [DbalConnectionFactory::class => $this->getConnectionFactory()];
        $withoutTheProjection = $this->application($configuration, $connections, $licenceKey);
        $withoutTheProjection->sendCommand(new RegisterTicket('100', 'Johnny', 'alert'));

        $withTheProjection = $this->application($configuration, $connections, $licenceKey, $this->projectionEmittingToTheDefaultStream());
        $withTheProjection->sendCommand(new RegisterTicket('123', 'Johnny', 'alert'));
        $withTheProjection->sendCommand(new CloseTicket('100'));

        $expected = [TicketWasRegistered::class, TicketWasRegistered::class, TicketListUpdated::class, TicketListUpdated::class, TicketWasClosed::class];
        self::assertEqualsCanonicalizing($expected, $this->eventNamesOfTheDefaultStream($withTheProjection));
        self::assertEqualsCanonicalizing($expected, $this->eventNamesOfTheDefaultStream($this->application($configuration, $connections, $licenceKey)));
        self::assertTrue($withTheProjection->sendQueryWithRouting('ticket.isClosed', metadata: ['aggregate.id' => '100']));
    }

    public function test_a_stream_attribute_naming_the_default_stream_keeps_it_on_the_connection_the_application_configured(): void
    {
        $configuration = EventSourcingConfiguration::create('reporting_connection');
        $connections = [DbalConnectionFactory::class => $this->connectionForTenantA(), 'reporting_connection' => $this->connectionForTenantB()];
        $this->application($configuration, $connections, null)->sendCommand(new RegisterTicket('100', 'Johnny', 'alert'));
        $declaringTheDefaultStream = new #[Stream('ecotone_event_stream')] class () {
        };

        $ecotone = $this->application($configuration, $connections, null, $declaringTheDefaultStream);
        $ecotone->sendCommand(new RegisterTicket('123', 'Johnny', 'alert'));

        $expected = [TicketWasRegistered::class, TicketWasRegistered::class];
        self::assertSame($expected, $this->eventNamesOfTheDefaultStream($ecotone));
        self::assertSame($expected, $this->eventNamesOfTheDefaultStream($this->application($configuration, $connections, null)));
    }

    public function test_a_stream_attribute_naming_the_default_stream_keeps_it_in_the_table_the_application_configured(): void
    {
        $configuration = EventSourcingConfiguration::createWithDefaults()->withDefaultEventStreamTableName('ticket_events');
        $connections = [DbalConnectionFactory::class => $this->getConnectionFactory()];
        $this->application($configuration, $connections, null)->sendCommand(new RegisterTicket('100', 'Johnny', 'alert'));
        $declaringTheDefaultStream = new #[Stream('ecotone_event_stream')] class () {
        };

        $ecotone = $this->application($configuration, $connections, null, $declaringTheDefaultStream);
        $ecotone->sendCommand(new RegisterTicket('123', 'Johnny', 'alert'));

        $expected = [TicketWasRegistered::class, TicketWasRegistered::class];
        self::assertSame($expected, $this->eventNamesOfTheDefaultStream($ecotone));
        self::assertSame($expected, $this->eventNamesOfTheDefaultStream($this->application($configuration, $connections, null)));
    }

    public function test_emitting_to_the_default_stream_as_a_stream_of_ecotone_1x_is_refused(): void
    {
        $projection = new #[Projection('default_stream_as_legacy'), FromAggregateStream(Ticket::class), EmitToStream(legacyStreamName: 'ecotone_event_stream')] class () {
            #[EventHandler(endpointId: 'defaultStreamAsLegacy.addTicket')]
            public function addTicket(TicketWasRegistered $event): void
            {
            }
        };

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage(
            "#[EmitToStream(legacyStreamName: 'ecotone_event_stream')] on " . $projection::class . " names the default stream 'ecotone_event_stream' and stores it in the table '_" . sha1('ecotone_event_stream') . "' on the connection '" . DbalConnectionFactory::class . "', "
            . "while EventSourcingConfiguration stores the default stream in the table 'ticket_events' on the connection '" . DbalConnectionFactory::class . "'. "
            . 'The default stream holds the events of every aggregate without #[Stream], so it has one table on one connection. '
            . "To emit to the default stream, use #[EmitToStream('ecotone_event_stream')] or remove the attribute. "
            . 'To store the default stream elsewhere, use EventSourcingConfiguration::create($connectionReferenceName)->withDefaultEventStreamTableName($tableName). '
            . 'To emit to a stream of its own, name another stream.'
        );

        $this->application(
            EventSourcingConfiguration::createWithDefaults()->withDefaultEventStreamTableName('ticket_events'),
            [DbalConnectionFactory::class => $this->getConnectionFactory()],
            null,
            $projection,
        );
    }

    public function test_emitting_to_the_default_stream_on_another_connection_than_the_configured_one_is_refused(): void
    {
        $projection = new #[Projection('default_stream_elsewhere'), FromAggregateStream(Ticket::class), EmitToStream('ecotone_event_stream', connectionReferenceName: 'reporting_connection')] class () {
            #[EventHandler(endpointId: 'defaultStreamElsewhere.addTicket')]
            public function addTicket(TicketWasRegistered $event): void
            {
            }
        };

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage(
            "#[EmitToStream('ecotone_event_stream', connectionReferenceName: 'reporting_connection')] on " . $projection::class . " names the default stream 'ecotone_event_stream' and stores it in the table 'ecotone_event_stream' on the connection 'reporting_connection', "
            . "while EventSourcingConfiguration stores the default stream in the table 'ecotone_event_stream' on the connection '" . DbalConnectionFactory::class . "'. "
        );

        $this->application(
            EventSourcingConfiguration::createWithDefaults(),
            [DbalConnectionFactory::class => $this->connectionForTenantA(), 'reporting_connection' => $this->connectionForTenantB()],
            null,
            $projection,
        );
    }

    public static function licences(): iterable
    {
        yield 'with an Enterprise licence' => [LicenceTesting::VALID_LICENCE];
        yield 'without a licence' => [null];
    }

    private function projectionEmittingToTheDefaultStream(): object
    {
        return new #[Projection('emitting_to_the_default_stream'), FromAggregateStream(Ticket::class), EmitToStream('ecotone_event_stream')] class () {
            #[EventHandler(endpointId: 'emittingToTheDefaultStream.addTicket')]
            public function addTicket(TicketWasRegistered $event, EventStreamEmitter $eventStreamEmitter): void
            {
                $eventStreamEmitter->emit([new TicketListUpdated($event->getTicketId())]);
            }
        };
    }

    private function eventNamesOfTheDefaultStream(FlowTestSupport $ecotone): array
    {
        return array_map(fn ($event) => $event->eventName, $ecotone->getGateway(EventStore::class)->load('ecotone_event_stream'));
    }

    private function application(EventSourcingConfiguration $configuration, array $connections, ?string $licenceKey, object ...$services): FlowTestSupport
    {
        return $this->bootstrapFlowTesting(
            classesToResolve: [Ticket::class, TicketEventConverter::class, TicketListUpdatedConverter::class, TicketListUpdated::class, ...array_map(fn (object $service) => $service::class, $services)],
            containerOrAvailableServices: [...$services, new TicketEventConverter(), new TicketListUpdatedConverter(), ...$connections],
            extensionObjects: [$configuration],
            enabledModules: [ModulePackageList::DBAL_PACKAGE, ModulePackageList::EVENT_SOURCING_PACKAGE],
            pathToRootCatalog: __DIR__ . '/../../',
            licenceKey: $licenceKey,
            testConfiguration: TestConfiguration::createWithDefaults()->withDefaultInstantRetries(false),
        );
    }
}
