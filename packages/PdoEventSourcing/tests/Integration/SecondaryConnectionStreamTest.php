<?php

declare(strict_types=1);

namespace Test\Ecotone\EventSourcing\Integration;

use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\EventSourcing\EventStore;
use Ecotone\Api\EventSourcing\StreamConfiguration;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Test\Ecotone\EventSourcing\EventSourcingMessagingTestCase;
use Test\Ecotone\EventSourcing\Fixture\SecondaryConnectionStream\CancelSecondaryOrder;
use Test\Ecotone\EventSourcing\Fixture\SecondaryConnectionStream\PlaceSecondaryOrder;
use Test\Ecotone\EventSourcing\Fixture\SecondaryConnectionStream\SecondaryOrder;
use Test\Ecotone\EventSourcing\Fixture\SecondaryConnectionStream\SecondaryOrderConverter;

/**
 * @internal
 */
/**
 * licence Apache-2.0
 * @internal
 */
final class SecondaryConnectionStreamTest extends EventSourcingMessagingTestCase
{
    public function test_aggregate_stream_lives_on_its_configured_connection(): void
    {
        $ecotone = $this->bootstrapFlowTesting(
            classesToResolve: [SecondaryOrder::class, SecondaryOrderConverter::class],
            containerOrAvailableServices: [
                new SecondaryOrderConverter(),
                DbalConnectionFactory::class => $this->connectionForTenantA(),
                SecondaryOrder::CONNECTION_REFERENCE => $this->connectionForTenantB(),
            ],
            extensionObjects: [StreamConfiguration::create(SecondaryOrder::STREAM)->withConnection(SecondaryOrder::CONNECTION_REFERENCE)],
            enabledModules: [ModulePackageList::DBAL_PACKAGE, ModulePackageList::EVENT_SOURCING_PACKAGE],
            pathToRootCatalog: __DIR__ . '/../../',
            environment: 'prod',
        );

        $ecotone->sendCommandWithRouting('secondaryOrder.place', new PlaceSecondaryOrder('order-1'));

        foreach ([[$this->connectionForTenantA(), 0], [$this->connectionForTenantB(), 1]] as [$connection, $expected]) {
            $reader = $this->bootstrapFlowTesting(
                containerOrAvailableServices: [new SecondaryOrderConverter(), DbalConnectionFactory::class => $connection],
                extensionObjects: [StreamConfiguration::create(SecondaryOrder::STREAM)],
                enabledModules: [ModulePackageList::DBAL_PACKAGE, ModulePackageList::EVENT_SOURCING_PACKAGE],
            );
            self::assertCount($expected, $reader->getGateway(EventStore::class)->load(SecondaryOrder::STREAM, deserialize: false));
        }

        $ecotone->sendCommandWithRouting('secondaryOrder.cancel', new CancelSecondaryOrder('order-1'), metadata: ['aggregate.id' => 'order-1']);

        self::assertSame('cancelled', $ecotone->sendQueryWithRouting('secondaryOrder.getStatus', metadata: ['aggregate.id' => 'order-1']));
    }
}
