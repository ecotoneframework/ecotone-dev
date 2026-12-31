<?php

declare(strict_types=1);

namespace Test\Ecotone\EventSourcing\Conformance;

use Ecotone\Api\Attribute\AggregateType;
use Ecotone\Api\Attribute\Apply;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Converter;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\EventSourcingAggregate;
use Ecotone\Api\Attribute\Identifier;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\EventSourcing\Event;
use Ecotone\Api\EventSourcing\Stream;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Api\Modelling\WithAggregateVersioning;
use Ecotone\Api\Projecting\FromAggregateStream;
use Ecotone\Api\Projecting\FromStream;
use Ecotone\Api\Projecting\Partitioned;
use Ecotone\Api\Projecting\Projection;
use Ecotone\Test\LicenceTesting;
use PHPUnit\Framework\Attributes\DataProvider;
use Test\Ecotone\EventSourcing\EventSourcingMessagingTestCase;

/**
 * licence Apache-2.0
 * @internal
 */
final class ProjectionHandlerTypeConformanceTest extends EventSourcingMessagingTestCase
{
    private const FIRST_EVENT_TIMESTAMP = 1_700_000_000;

    private int $aggregateVersion = 0;

    /**
     * @var string[]
     */
    private array $sqliteFiles = [];

    protected function tearDown(): void
    {
        array_map(unlink(...), array_filter($this->sqliteFiles, is_file(...)));
        parent::tearDown();
    }

    public static function storages(): iterable
    {
        yield 'in-memory' => ['in-memory'];
        yield 'dbal' => ['dbal'];
        yield 'sqlite' => ['sqlite'];
    }

    public static function storagesWithEachConverter(): iterable
    {
        foreach (self::storages() as $name => [$storage]) {
            yield "{$name} with converters of the application" => [$storage, false];
            yield "{$name} with JMS" => [$storage, true];
        }
    }

    #[DataProvider('storagesWithEachConverter')]
    public function test_a_handler_typed_object_receives_the_class_of_the_stored_event(string $storage, bool $withJms): void
    {
        $global = new #[Projection('parcels'), FromStream('parcels')] class () {
            public array $handled = [];

            #[EventHandler]
            public function when(object $event): void
            {
                $this->handled[] = $event;
            }
        };
        $partitioned = new #[Projection('parcels_by_id'), FromAggregateStream(Parcel::class), Partitioned] class () {
            public array $handled = [];

            #[EventHandler]
            public function when(object $event): void
            {
                $this->handled[] = $event;
            }
        };
        $ecotone = $this->bootstrap(storage: $storage, projections: [$global, $partitioned], withJms: $withJms);

        $this->append($ecotone, new ParcelWeighed('parcel-1', 5), new ParcelMoved('parcel-1', 'Oslo'));
        $ecotone->triggerProjection(['parcels', 'parcels_by_id']);

        self::assertEquals([new ParcelWeighed('parcel-1', 5), new ParcelMoved('parcel-1', 'Oslo')], $global->handled);
        self::assertEquals($global->handled, $partitioned->handled);
    }

    #[DataProvider('storagesWithEachConverter')]
    public function test_a_handler_of_a_nullable_event_receives_that_event(string $storage, bool $withJms): void
    {
        $global = new #[Projection('parcels'), FromStream('parcels')] class () {
            public array $handled = [];

            #[EventHandler]
            public function when(?ParcelWeighed $event): void
            {
                $this->handled[] = $event;
            }
        };
        $partitioned = new #[Projection('parcels_by_id'), FromAggregateStream(Parcel::class), Partitioned] class () {
            public array $handled = [];

            #[EventHandler]
            public function when(?ParcelWeighed $event): void
            {
                $this->handled[] = $event;
            }
        };
        $ecotone = $this->bootstrap(storage: $storage, projections: [$global, $partitioned], withJms: $withJms);

        $this->append($ecotone, new ParcelWeighed('parcel-1', 5), new ParcelMoved('parcel-1', 'Oslo'));
        $ecotone->triggerProjection(['parcels', 'parcels_by_id']);

        self::assertEquals([new ParcelWeighed('parcel-1', 5)], $global->handled);
        self::assertEquals($global->handled, $partitioned->handled);
    }

    #[DataProvider('storagesWithEachConverter')]
    public function test_a_handler_of_a_union_of_events_receives_each_of_them_and_no_other(string $storage, bool $withJms): void
    {
        $global = new #[Projection('parcels'), FromStream('parcels')] class () {
            public array $handled = [];

            #[EventHandler]
            public function when(ParcelWeighed|ParcelMoved $event): void
            {
                $this->handled[] = $event;
            }
        };
        $partitioned = new #[Projection('parcels_by_id'), FromAggregateStream(Parcel::class), Partitioned] class () {
            public array $handled = [];

            #[EventHandler]
            public function when(ParcelWeighed|ParcelMoved $event): void
            {
                $this->handled[] = $event;
            }
        };
        $ecotone = $this->bootstrap(storage: $storage, projections: [$global, $partitioned], withJms: $withJms);

        $this->append($ecotone, new ParcelWeighed('parcel-1', 5), new ParcelInsured('parcel-1'), new ParcelMoved('parcel-1', 'Oslo'));
        $ecotone->triggerProjection(['parcels', 'parcels_by_id']);

        self::assertEquals([new ParcelWeighed('parcel-1', 5), new ParcelMoved('parcel-1', 'Oslo')], $global->handled);
        self::assertEquals($global->handled, $partitioned->handled);
    }

    #[DataProvider('storagesWithEachConverter')]
    public function test_a_handler_of_an_event_or_an_array_receives_the_event(string $storage, bool $withJms): void
    {
        $global = new #[Projection('parcels'), FromStream('parcels')] class () {
            public array $handled = [];

            #[EventHandler(ParcelWeighed::class)]
            public function when(ParcelWeighed|array $event): void
            {
                $this->handled[] = $event;
            }
        };
        $partitioned = new #[Projection('parcels_by_id'), FromAggregateStream(Parcel::class), Partitioned] class () {
            public array $handled = [];

            #[EventHandler(ParcelWeighed::class)]
            public function when(ParcelWeighed|array $event): void
            {
                $this->handled[] = $event;
            }
        };
        $ecotone = $this->bootstrap(storage: $storage, projections: [$global, $partitioned], withJms: $withJms);

        $this->append($ecotone, new ParcelWeighed('parcel-1', 5));
        $ecotone->triggerProjection(['parcels', 'parcels_by_id']);

        self::assertEquals([new ParcelWeighed('parcel-1', 5)], $global->handled);
        self::assertEquals($global->handled, $partitioned->handled);
    }

    #[DataProvider('storages')]
    public function test_a_stored_event_of_a_removed_class_is_skipped_by_a_handler_typed_object(string $storage): void
    {
        $global = new #[Projection('parcels'), FromStream('parcels')] class () {
            public array $handled = [];

            #[EventHandler]
            public function when(object $event): void
            {
                $this->handled[] = $event;
            }
        };
        $partitioned = new #[Projection('parcels_by_id'), FromAggregateStream(Parcel::class), Partitioned] class () {
            public array $handled = [];

            #[EventHandler]
            public function when(object $event): void
            {
                $this->handled[] = $event;
            }
        };
        $ecotone = $this->bootstrap(storage: $storage, projections: [$global, $partitioned]);

        $this->append($ecotone, Event::createWithType('App\Removed\ParcelPainted', ['parcelId' => 'parcel-1']), new ParcelWeighed('parcel-1', 5));
        $ecotone->triggerProjection(['parcels', 'parcels_by_id']);
        $ecotone->triggerProjection(['parcels', 'parcels_by_id']);

        self::assertEquals([new ParcelWeighed('parcel-1', 5)], $global->handled);
        self::assertEquals($global->handled, $partitioned->handled);
    }

    #[DataProvider('storages')]
    public function test_a_partitioned_projection_handling_every_event_does_not_run_for_a_published_event_of_no_partition_of_it(string $storage): void
    {
        $projection = new #[Projection('parcels_by_id'), FromAggregateStream(Parcel::class), Partitioned] class () {
            public array $handled = [];

            #[EventHandler]
            public function when(object $event): void
            {
                $this->handled[] = $event;
            }
        };
        $ecotone = $this->bootstrap(storage: $storage, projections: [$projection], withJms: true);

        $ecotone->sendCommandWithRouting('parcel.weigh', ['parcelId' => 'parcel-1', 'kilograms' => 5]);
        $ecotone->publishEvent(new ParcelInsured('parcel-1'));
        $ecotone->sendCommandWithRouting('courier.hire', ['courierId' => 'courier-1']);

        self::assertEquals([new ParcelWeighed('parcel-1', 5)], $projection->handled);
    }

    #[DataProvider('storages')]
    public function test_a_published_event_naming_a_stream_without_its_aggregate_fails_for_a_partitioned_projection(string $storage): void
    {
        $projection = new #[Projection('parcels_by_id'), FromAggregateStream(Parcel::class), Partitioned] class () {
            #[EventHandler]
            public function when(ParcelWeighed $event): void
            {
            }
        };
        $ecotone = $this->bootstrap(storage: $storage, projections: [$projection], withJms: true);

        $this->expectExceptionMessage(MessageHeaders::EVENT_AGGREGATE_ID);

        $ecotone->publishEvent(new ParcelWeighed('parcel-1', 5), [MessageHeaders::EVENT_STREAM_NAME => 'parcels', MessageHeaders::EVENT_AGGREGATE_TYPE => 'parcel']);
    }

    private function append(FlowTestSupport $ecotone, object ...$events): void
    {
        $ecotone->withEventStream('parcels', array_map(function (object $event): Event {
            $metadata = [
                MessageHeaders::EVENT_AGGREGATE_TYPE => 'parcel',
                MessageHeaders::EVENT_AGGREGATE_ID => 'parcel-1',
                MessageHeaders::EVENT_AGGREGATE_VERSION => ++$this->aggregateVersion,
                MessageHeaders::TIMESTAMP => self::FIRST_EVENT_TIMESTAMP + $this->aggregateVersion,
            ];

            return $event instanceof Event ? $event->withAddedMetadata($metadata) : Event::create($event, $metadata);
        }, $events));
    }

    /**
     * @param object[] $projections
     */
    private function bootstrap(string $storage, array $projections, bool $withJms = false): FlowTestSupport
    {
        $converter = new class () {
            #[Converter]
            public function fromWeighed(ParcelWeighed $event): array
            {
                return ['parcelId' => $event->parcelId, 'kilograms' => $event->kilograms];
            }

            #[Converter]
            public function toWeighed(array $event): ParcelWeighed
            {
                return new ParcelWeighed($event['parcelId'], $event['kilograms']);
            }

            #[Converter]
            public function fromMoved(ParcelMoved $event): array
            {
                return ['parcelId' => $event->parcelId, 'city' => $event->city];
            }

            #[Converter]
            public function toMoved(array $event): ParcelMoved
            {
                return new ParcelMoved($event['parcelId'], $event['city']);
            }

            #[Converter]
            public function fromInsured(ParcelInsured $event): array
            {
                return ['parcelId' => $event->parcelId];
            }

            #[Converter]
            public function toInsured(array $event): ParcelInsured
            {
                return new ParcelInsured($event['parcelId']);
            }
        };

        return $this->bootstrapFlowTesting(
            classesToResolve: [Parcel::class, Courier::class],
            containerOrAvailableServices: [
                ...$projections,
                ...($withJms ? [] : [$converter]),
                ...($storage === 'in-memory' ? [] : [DbalConnectionFactory::class => $storage === 'sqlite' ? $this->sqliteConnection() : self::getConnectionFactory()]),
            ],
            enabledModules: [
                ModulePackageList::EVENT_SOURCING_PACKAGE,
                ...($withJms ? [ModulePackageList::JMS_CONVERTER_PACKAGE] : []),
                ...($storage === 'in-memory' ? [] : [ModulePackageList::DBAL_PACKAGE]),
            ],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }

    private function sqliteConnection(): DbalConnectionFactory
    {
        $this->sqliteFiles[] = $file = sys_get_temp_dir() . '/' . uniqid('ecotone_handler_types_', true) . '.db';

        return new DbalConnectionFactory('sqlite:///' . $file);
    }
}

/**
 * licence Apache-2.0
 * @internal
 */
#[EventSourcingAggregate, Stream('parcels'), AggregateType('parcel')]
final class Parcel
{
    use WithAggregateVersioning;

    #[Identifier]
    private string $parcelId;

    #[CommandHandler('parcel.weigh')]
    public static function weigh(array $payload): array
    {
        return [new ParcelWeighed($payload['parcelId'], $payload['kilograms'])];
    }

    #[Apply]
    public function whenWeighed(ParcelWeighed $event): void
    {
        $this->parcelId = $event->parcelId;
    }
}

/**
 * licence Apache-2.0
 * @internal
 */
final class ParcelWeighed
{
    public function __construct(public readonly string $parcelId, public readonly int $kilograms)
    {
    }
}

/**
 * licence Apache-2.0
 * @internal
 */
class ParcelMoved
{
    public function __construct(public readonly string $parcelId, public readonly string $city)
    {
    }
}

/**
 * licence Apache-2.0
 * @internal
 */
final class ParcelInsured
{
    public function __construct(public readonly string $parcelId)
    {
    }
}

/**
 * licence Apache-2.0
 * @internal
 */
#[EventSourcingAggregate, Stream('couriers'), AggregateType('courier')]
final class Courier
{
    use WithAggregateVersioning;

    #[Identifier]
    private string $courierId;

    #[CommandHandler('courier.hire')]
    public static function hire(array $payload): array
    {
        return [new CourierHired($payload['courierId'])];
    }

    #[Apply]
    public function whenHired(CourierHired $event): void
    {
        $this->courierId = $event->courierId;
    }
}

/**
 * licence Apache-2.0
 * @internal
 */
final class CourierHired
{
    public function __construct(public readonly string $courierId)
    {
    }
}
