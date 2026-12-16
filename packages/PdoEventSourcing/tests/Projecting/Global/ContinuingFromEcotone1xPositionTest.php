<?php

declare(strict_types=1);

namespace Test\Ecotone\EventSourcing\Projecting\Global;

use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\EventSourcing\Event;
use Ecotone\Api\EventSourcing\EventStore;
use Ecotone\Api\EventSourcing\Stream;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Projecting\FromAggregateStream;
use Ecotone\Api\Projecting\FromStream;
use Ecotone\Api\Projecting\Projection;
use Test\Ecotone\EventSourcing\Fixture\LegacyStream\LegacyOrder;
use Test\Ecotone\EventSourcing\Fixture\LegacyStream\LegacyOrderConverter;
use Test\Ecotone\EventSourcing\Fixture\LegacyStream\LegacyOrderPlaced;
use Test\Ecotone\EventSourcing\Fixture\LegacyStream\PlaceLegacyOrder;
use Test\Ecotone\EventSourcing\Projecting\ProjectingTestCase;

/**
 * licence Apache-2.0
 * @internal
 */
final class ContinuingFromEcotone1xPositionTest extends ProjectingTestCase
{
    public function test_a_projection_of_an_aggregate_stream_continues_from_the_position_stored_by_ecotone_1x(): void
    {
        $projection = new #[Projection('placed_orders'), FromAggregateStream(LegacyOrder::class)] class () {
            public array $orderIds = [];

            #[EventHandler]
            public function whenPlaced(LegacyOrderPlaced $event): void
            {
                $this->orderIds[] = $event->orderId;
            }

            #[QueryHandler('placedOrders.ids')]
            public function orderIds(): array
            {
                return $this->orderIds;
            }
        };
        $writer = $this->bootstrap([LegacyOrder::class], []);
        $writer->sendCommandWithRouting('legacyOrder.place', new PlaceLegacyOrder('order-1'));
        $writer->sendCommandWithRouting('legacyOrder.place', new PlaceLegacyOrder('order-2'));
        $ecotone = $this->bootstrap([LegacyOrder::class, $projection::class], [$projection]);
        $this->storePositionAsEcotone1xDid('placed_orders', LegacyOrder::LEGACY_STREAM_NAME . '=2:;');

        $ecotone->sendCommandWithRouting('legacyOrder.place', new PlaceLegacyOrder('order-3'));
        $ecotone->sendCommandWithRouting('legacyOrder.place', new PlaceLegacyOrder('order-4'));

        self::assertSame(['order-3', 'order-4'], $ecotone->sendQueryWithRouting('placedOrders.ids'));
    }

    public function test_a_projection_of_several_streams_continues_from_every_position_stored_by_ecotone_1x(): void
    {
        $projection = new #[Projection('both_streams'), FromStream('legacy_stream_a'), FromStream('legacy_stream_b')] class () {
            public array $sequences = [];

            #[EventHandler('sequence.recorded')]
            public function record(array $event): void
            {
                $this->sequences[] = $event['sequence'];
            }

            #[QueryHandler('bothStreams.sequences')]
            public function sequences(): array
            {
                return $this->sequences;
            }
        };
        $writer = $this->bootstrap([LegacyStreamA::class, LegacyStreamB::class], []);
        $this->record($writer, 'legacy_stream_a', [1, 2]);
        $this->record($writer, 'legacy_stream_b', [3]);
        $ecotone = $this->bootstrap([LegacyStreamA::class, LegacyStreamB::class, $projection::class], [$projection]);
        $this->storePositionAsEcotone1xDid('both_streams', 'legacy_stream_a=2:;legacy_stream_b=1:;');

        $this->record($ecotone, 'legacy_stream_a', [4]);
        $this->record($ecotone, 'legacy_stream_b', [5]);
        $ecotone->triggerProjection('both_streams');

        self::assertSame([4, 5], $ecotone->sendQueryWithRouting('bothStreams.sequences'));
    }

    public function test_a_table_read_under_two_stream_names_continues_from_the_position_stored_under_either(): void
    {
        $projection = new #[Projection('aliased_stream'), FromStream('_6f916c07dfaec35a9384ac2635a56e898de30595'), FromStream('legacy_stream_a')] class () {
            public array $sequences = [];

            #[EventHandler('sequence.recorded')]
            public function record(array $event): void
            {
                $this->sequences[] = $event['sequence'];
            }

            #[QueryHandler('aliasedStream.sequences')]
            public function sequences(): array
            {
                return $this->sequences;
            }
        };
        $writer = $this->bootstrap([LegacyStreamA::class, LegacyStreamATable::class], []);
        $this->record($writer, 'legacy_stream_a', [1, 2]);
        $ecotone = $this->bootstrap([LegacyStreamA::class, LegacyStreamATable::class, $projection::class], [$projection]);
        $this->storePositionAsEcotone1xDid('aliased_stream', 'legacy_stream_a=2:;');

        $this->record($ecotone, 'legacy_stream_a', [3]);
        $ecotone->triggerProjection('aliased_stream');
        $this->record($ecotone, '_6f916c07dfaec35a9384ac2635a56e898de30595', [4]);
        $ecotone->triggerProjection('aliased_stream');

        self::assertSame([3, 4], $ecotone->sendQueryWithRouting('aliasedStream.sequences'));
    }

    private function record(FlowTestSupport $ecotone, string $streamName, array $sequences): void
    {
        foreach ($sequences as $sequence) {
            $ecotone->getGateway(EventStore::class)->appendTo($streamName, [Event::createWithType('sequence.recorded', ['sequence' => $sequence], [
                'timestamp' => 1_700_000_000 + $sequence,
                '_aggregate_type' => 'sequence',
                '_aggregate_id' => (string) $sequence,
                '_aggregate_version' => 1,
            ])]);
        }
    }

    private function storePositionAsEcotone1xDid(string $projectionName, string $position): void
    {
        self::getConnection()->executeStatement('DELETE FROM ecotone_projection_state WHERE projection_name = ?', [$projectionName]);
        self::getConnection()->executeStatement(
            'INSERT INTO ecotone_projection_state (projection_name, partition_key, last_position, user_state, metadata) VALUES (?, ?, ?, ?, ?)',
            [$projectionName, '', $position, 'null', json_encode(['initialization_status' => 'initialized'])],
        );
    }

    private function bootstrap(array $classes, array $services): FlowTestSupport
    {
        return $this->bootstrapFlowTesting(
            classesToResolve: $classes,
            containerOrAvailableServices: [...$services, new LegacyOrderConverter(), self::getConnectionFactory()],
            enabledModules: [ModulePackageList::DBAL_PACKAGE, ModulePackageList::EVENT_SOURCING_PACKAGE],
        );
    }
}

/**
 * licence Apache-2.0
 * @internal
 */
#[Stream(legacyStreamName: 'legacy_stream_a')]
final class LegacyStreamA
{
}

/**
 * licence Apache-2.0
 * @internal
 */
#[Stream(legacyStreamName: 'legacy_stream_b')]
final class LegacyStreamB
{
}

/**
 * licence Apache-2.0
 * @internal
 */
#[Stream('_6f916c07dfaec35a9384ac2635a56e898de30595')]
final class LegacyStreamATable
{
}
