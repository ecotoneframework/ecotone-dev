<?php

declare(strict_types=1);

namespace Test\Ecotone\EventSourcing\Integration;

use Ecotone\Api\Attribute\Converter;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\NamedEvent;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\EventSourcing\Event;
use Ecotone\Api\EventSourcing\EventStore;
use Ecotone\Api\EventSourcing\Stream;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\Projecting\FromStream;
use Ecotone\Api\Projecting\Projection;
use Test\Ecotone\EventSourcing\Projecting\ProjectingTestCase;

/**
 * licence Apache-2.0
 * @internal
 */
final class EnumStoredThroughConverterByEcotone1xTest extends ProjectingTestCase
{
    public function test_an_event_stored_with_converted_enums_is_read_through_the_same_converter(): void
    {
        $projection = new #[Projection('parcel_statuses'), FromStream('legacy_parcels')] class () {
            private array $statuses = [];

            #[EventHandler]
            public function whenMoved(StoredParcelMoved $event): void
            {
                $this->statuses[] = [$event->status, $event->previousStatuses];
            }

            #[QueryHandler('parcelStatuses.all')]
            public function all(): array
            {
                return $this->statuses;
            }
        };
        $ecotone = $this->bootstrapFlowTesting(
            classesToResolve: [LegacyParcels::class, StoredParcelMoved::class, StoredParcelStatusConverter::class, $projection::class],
            containerOrAvailableServices: [$projection, new StoredParcelStatusConverter(), self::getConnectionFactory()],
            enabledModules: [ModulePackageList::DBAL_PACKAGE, ModulePackageList::EVENT_SOURCING_PACKAGE, ModulePackageList::JMS_CONVERTER_PACKAGE],
        );

        $ecotone->getGateway(EventStore::class)->appendTo('legacy_parcels', [
            Event::createWithType('parcel.moved', ['status' => 'L1', 'previousStatuses' => ['S1', 'L1']], [
                '_aggregate_type' => 'parcel',
                '_aggregate_id' => 'parcel-1',
                '_aggregate_version' => 1,
            ]),
        ]);
        $ecotone->triggerProjection('parcel_statuses');

        self::assertSame(
            [[StoredParcelStatus::Lost, [StoredParcelStatus::Shipped, StoredParcelStatus::Lost]]],
            $ecotone->sendQueryWithRouting('parcelStatuses.all'),
        );
    }
}

/**
 * licence Apache-2.0
 * @internal
 */
#[Stream(legacyStreamName: 'legacy_parcels')]
final class LegacyParcels
{
}

/**
 * licence Apache-2.0
 * @internal
 */
enum StoredParcelStatus: string
{
    case Shipped = 'shipped';
    case Lost = 'lost';
}

/**
 * licence Apache-2.0
 * @internal
 */
#[NamedEvent('parcel.moved')]
final class StoredParcelMoved
{
    /**
     * @param StoredParcelStatus[] $previousStatuses
     */
    public function __construct(public StoredParcelStatus $status, public array $previousStatuses)
    {
    }
}

/**
 * licence Apache-2.0
 * @internal
 */
final class StoredParcelStatusConverter
{
    #[Converter]
    public function from(StoredParcelStatus $status): string
    {
        return $status === StoredParcelStatus::Shipped ? 'S1' : 'L1';
    }

    #[Converter]
    public function to(string $code): StoredParcelStatus
    {
        return $code === 'S1' ? StoredParcelStatus::Shipped : StoredParcelStatus::Lost;
    }
}
