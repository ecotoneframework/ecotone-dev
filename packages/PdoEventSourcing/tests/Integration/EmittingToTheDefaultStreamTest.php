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
