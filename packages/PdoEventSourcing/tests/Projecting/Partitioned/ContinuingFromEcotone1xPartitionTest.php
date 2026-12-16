<?php

declare(strict_types=1);

namespace Test\Ecotone\EventSourcing\Projecting\Partitioned;

use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Projecting\FromAggregateStream;
use Ecotone\Api\Projecting\Partitioned;
use Ecotone\Api\Projecting\Projection;
use Ecotone\Test\LicenceTesting;
use Test\Ecotone\EventSourcing\Fixture\LegacyStream\CancelLegacyOrder;
use Test\Ecotone\EventSourcing\Fixture\LegacyStream\LegacyOrder;
use Test\Ecotone\EventSourcing\Fixture\LegacyStream\LegacyOrderCancelled;
use Test\Ecotone\EventSourcing\Fixture\LegacyStream\LegacyOrderConverter;
use Test\Ecotone\EventSourcing\Fixture\LegacyStream\LegacyOrderPlaced;
use Test\Ecotone\EventSourcing\Fixture\LegacyStream\PlaceLegacyOrder;
use Test\Ecotone\EventSourcing\Projecting\ProjectingTestCase;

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
 *
 * @internal
 */
final class ContinuingFromEcotone1xPartitionTest extends ProjectingTestCase
{
    public function test_a_partition_continues_from_the_position_stored_by_ecotone_1x(): void
    {
        $projection = new #[Projection('order_history'), Partitioned, FromAggregateStream(LegacyOrder::class)] class () {
            public array $history = [];

            #[EventHandler]
            public function whenPlaced(LegacyOrderPlaced $event): void
            {
                $this->history[] = 'placed ' . $event->orderId;
            }

            #[EventHandler]
            public function whenCancelled(LegacyOrderCancelled $event): void
            {
                $this->history[] = 'cancelled ' . $event->orderId;
            }

            #[QueryHandler('orderHistory.all')]
            public function history(): array
            {
                return $this->history;
            }
        };
        $this->bootstrap([LegacyOrder::class], [])->sendCommandWithRouting('legacyOrder.place', new PlaceLegacyOrder('order-1'));
        $ecotone = $this->bootstrap([LegacyOrder::class, $projection::class], [$projection]);
        $this->storePartitionAsEcotone1xDid(
            'order_history',
            'Test\Ecotone\EventSourcing\Fixture\LegacyStream\LegacyOrder:Test\Ecotone\EventSourcing\Fixture\LegacyStream\LegacyOrder:order-1',
            '1',
        );

        $ecotone->sendCommandWithRouting('legacyOrder.cancel', new CancelLegacyOrder('order-1'));
        $ecotone->sendCommandWithRouting('legacyOrder.place', new PlaceLegacyOrder('order-2'));

        self::assertSame(['cancelled order-1', 'placed order-2'], $ecotone->sendQueryWithRouting('orderHistory.all'));
    }

    private function storePartitionAsEcotone1xDid(string $projectionName, string $partitionKey, string $position): void
    {
        self::getConnection()->executeStatement(
            'INSERT INTO ecotone_projection_state (projection_name, partition_key, last_position, user_state, metadata) VALUES (?, ?, ?, ?, ?)',
            [$projectionName, $partitionKey, $position, 'null', json_encode(['initialization_status' => 'initialized'])],
        );
    }

    private function bootstrap(array $classes, array $services): FlowTestSupport
    {
        return $this->bootstrapFlowTesting(
            classesToResolve: $classes,
            containerOrAvailableServices: [...$services, new LegacyOrderConverter(), self::getConnectionFactory()],
            enabledModules: [ModulePackageList::DBAL_PACKAGE, ModulePackageList::EVENT_SOURCING_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }
}
