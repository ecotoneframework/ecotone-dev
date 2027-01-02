<?php

declare(strict_types=1);

namespace Test\Ecotone\EventSourcing\Integration;

use Ecotone\Api\Attribute\ChannelInterceptor;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\ErrorCode\EventSourcingErrorCode;
use Ecotone\Api\EventSourcing\ErrorCode\DbalEventSourcingErrorCode;
use Ecotone\Api\EventSourcing\Event;
use Ecotone\Api\EventSourcing\EventSourcingConfiguration;
use Ecotone\Api\EventSourcing\EventStore;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Projecting\FromAggregateStream;
use Ecotone\Api\Projecting\FromStream;
use Ecotone\Api\Projecting\FromTaggedStream;
use Ecotone\Api\Projecting\Partitioned;
use Ecotone\Api\Projecting\Projection;
use Ecotone\Api\Projecting\ProjectionBackfill;
use Ecotone\Messaging\Config\ConfigurationException;
use Ecotone\Test\LicenceTesting;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;
use Test\Ecotone\EventSourcing\EventSourcingMessagingTestCase;

/**
 * licence Apache-2.0
 * @internal
 */
final class OneEventStoreTest extends EventSourcingMessagingTestCase
{
    #[DataProvider('projectionsNamingAnEventStore')]
    public function test_a_projection_naming_an_event_store_is_refused_at_start(object $projection, string $found, string $toWrite, string $name): void
    {
        $exception = self::refusalOf(static fn () => EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$projection::class],
            containerOrAvailableServices: [$projection],
            licenceKey: LicenceTesting::VALID_LICENCE,
        ));

        self::assertSame(EventSourcingErrorCode::EventStoreNameOnAttribute->value, $exception->getCode());
        self::assertSame(
            "{$found} names an event store, but there is one event store, always injected as " . EventStore::class . ", and every projection reads it. Write {$toWrite}. "
            . "If your application injects the event store as '{$name}', inject " . EventStore::class . " there, or make '{$name}' an alias of it in your own container.",
            $exception->getMessage(),
        );
    }

    public function test_a_projection_naming_the_event_store_ecotone_has_is_told_only_to_leave_it_out(): void
    {
        $projection = new #[Projection('parcels'), FromStream('parcels', eventStoreReferenceName: EventStore::class)] class () {
        };

        $exception = self::refusalOf(static fn () => EcotoneLite::bootstrapFlowTesting(classesToResolve: [$projection::class], containerOrAvailableServices: [$projection]));

        self::assertStringEndsWith("Write #[FromStream('parcels')].", $exception->getMessage());
    }

    public static function projectionsNamingAnEventStore(): iterable
    {
        yield 'a stream' => [
            new #[Projection('parcels'), FromStream('parcels', eventStoreReferenceName: 'parcel_store')] class () {
            },
            "#[FromStream('parcels', eventStoreReferenceName: 'parcel_store')]", "#[FromStream('parcels')]", 'parcel_store',
        ];
        yield 'a stream with an aggregate type, by position' => [
            new #[Projection('parcels'), FromStream('parcels', 'parcel', 'parcel_store')] class () {
            },
            "#[FromStream('parcels', aggregateType: 'parcel', eventStoreReferenceName: 'parcel_store')]", "#[FromStream('parcels', aggregateType: 'parcel')]", 'parcel_store',
        ];
        yield 'an aggregate' => [
            new #[Projection('parcels'), FromAggregateStream(stdClass::class, 'parcel_store')] class () {
            },
            "#[FromAggregateStream('stdClass', eventStoreReferenceName: 'parcel_store')]", "#[FromAggregateStream('stdClass')]", 'parcel_store',
        ];
        yield 'a tag' => [
            new #[Projection('parcels'), Partitioned, FromTaggedStream('parcel', 'parcel_store')] class () {
            },
            "#[FromTaggedStream('parcel', eventStoreReferenceName: 'parcel_store')]", "#[FromTaggedStream('parcel')]", 'parcel_store',
        ];
        yield 'the name of Ecotone 1.x' => [
            new #[Projection('parcels'), FromStream('parcels', eventStoreReferenceName: 'Ecotone\EventSourcing\EventStore')] class () {
            },
            "#[FromStream('parcels', eventStoreReferenceName: 'Ecotone\EventSourcing\EventStore')]", "#[FromStream('parcels')]", 'Ecotone\EventSourcing\EventStore',
        ];
    }

    public function test_a_configuration_naming_the_event_store_is_refused(): void
    {
        $exception = self::refusalOf(static fn () => EventSourcingConfiguration::create(eventStoreReferenceName: 'parcel_store'));

        self::assertSame(DbalEventSourcingErrorCode::EventStoreNameOnEventSourcingConfiguration->value, $exception->getCode());
        self::assertSame(
            "EventSourcingConfiguration::create(eventStoreReferenceName: 'parcel_store') names the event store, but there is one event store, always injected as " . EventStore::class . ', and every projection reads it. Write EventSourcingConfiguration::createWithDefaults(). '
            . "If your application injects the event store as 'parcel_store', inject " . EventStore::class . " there, or make 'parcel_store' an alias of it in your own container.",
            $exception->getMessage(),
        );
    }

    public function test_a_batch_queued_with_the_name_of_an_event_store_runs(): void
    {
        $projection = new #[Projection('parcels'), Partitioned, FromStream('ecotone_event_stream', 'parcel'), ProjectionBackfill(asyncChannelName: 'backfill')] class () {
            public array $handled = [];

            #[EventHandler('parcel.sent')]
            public function whenSent(array $event): void
            {
                $this->handled[] = $event['parcelId'];
            }
        };
        $queuedByAnEarlierVersion = new class () {
            #[ChannelInterceptor('backfill', changeHeaders: true)]
            public function addTheNameOfTheEventStore(): array
            {
                return ['partitionBatch.eventStoreReferenceName' => 'parcel_store'];
            }
        };
        $ecotone = $this->bootstrapFlowTesting(
            classesToResolve: [$projection::class, $queuedByAnEarlierVersion::class],
            containerOrAvailableServices: [$projection, $queuedByAnEarlierVersion, DbalConnectionFactory::class => self::getConnectionFactory()],
            extensionObjects: [SimpleMessageChannelBuilder::createQueueChannel('backfill')],
            enabledModules: [ModulePackageList::DBAL_PACKAGE, ModulePackageList::EVENT_SOURCING_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
        $ecotone->getGateway(EventStore::class)->appendTo('ecotone_event_stream', [Event::createWithType('parcel.sent', ['parcelId' => 'p-1'], ['_aggregate_type' => 'parcel', '_aggregate_id' => 'p-1', '_aggregate_version' => 1])]);

        $ecotone->runConsoleCommand('ecotone:projection:backfill', ['name' => 'parcels']);
        $ecotone->run('backfill', ExecutionPollingMetadata::createWithTestingSetup());

        self::assertSame(['p-1'], $projection->handled);
    }

    private static function refusalOf(callable $operation): ConfigurationException
    {
        try {
            $operation();
        } catch (ConfigurationException $exception) {
            return $exception;
        }

        self::fail('The name of an event store was accepted');
    }
}
