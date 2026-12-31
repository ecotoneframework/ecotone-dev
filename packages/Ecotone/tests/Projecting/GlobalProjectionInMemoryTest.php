<?php

declare(strict_types=1);

namespace Test\Ecotone\Projecting;

use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\Polling;
use Ecotone\Api\Attribute\Reference;
use Ecotone\Api\EventSourcing\Event;
use Ecotone\Api\EventSourcing\EventStore;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Api\Projecting\FromStream;
use Ecotone\Api\Projecting\Projection;
use Ecotone\Api\Projecting\ProjectionExecution;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * licence Apache-2.0
 * @internal
 */
final class GlobalProjectionInMemoryTest extends TestCase
{
    public function test_events_appended_alternately_to_two_streams_are_each_handled_once_in_time_order(): void
    {
        $projection = new #[Projection('two_streams'), ProjectionExecution(eventLoadingBatchSize: 2), FromStream('orders'), FromStream('payments')] class () {
            public array $sequences = [];

            #[EventHandler('sequence.recorded')]
            public function when(array $event): void
            {
                $this->sequences[] = $event['sequence'];
            }
        };
        $ecotone = $this->bootstrap($projection);

        $this->append(ecotone: $ecotone, streamName: 'orders', sequences: [1, 4]);
        $this->append(ecotone: $ecotone, streamName: 'payments', sequences: [2, 3, 5]);
        $ecotone->triggerProjection('two_streams');
        $this->append(ecotone: $ecotone, streamName: 'orders', sequences: [6]);
        $ecotone->triggerProjection('two_streams');
        $this->append(ecotone: $ecotone, streamName: 'payments', sequences: [7]);
        $ecotone->triggerProjection('two_streams');

        self::assertSame([1, 2, 3, 4, 5, 6, 7], $projection->sequences);
    }

    public function test_an_event_of_a_stream_the_projection_does_not_declare_is_not_received(): void
    {
        $projection = new #[Projection('one_stream'), FromStream('orders')] class () {
            public array $sequences = [];

            #[EventHandler('sequence.recorded')]
            public function when(array $event): void
            {
                $this->sequences[] = $event['sequence'];
            }
        };
        $ecotone = $this->bootstrap($projection);

        $this->append(ecotone: $ecotone, streamName: 'payments', sequences: [1]);
        $this->append(ecotone: $ecotone, streamName: 'orders', sequences: [2]);
        $ecotone->triggerProjection('one_stream');

        self::assertSame([2], $projection->sequences);
    }

    public function test_a_projection_storing_an_event_it_handles_in_a_stream_it_does_not_declare_handles_it_once(): void
    {
        $projection = new #[Projection('copying'), Polling('copying_runner'), FromStream('orders')] class () {
            public array $sequences = [];

            #[EventHandler('sequence.recorded')]
            public function when(array $event, #[Reference] EventStore $eventStore): void
            {
                $this->sequences[] = $event['sequence'];
                if (count($this->sequences) > 3) {
                    throw new RuntimeException('The copied event keeps coming back to the projection that copied it');
                }

                $eventStore->appendTo('copies', [Event::createWithType('sequence.recorded', $event)]);
            }
        };
        $ecotone = $this->bootstrap($projection);

        $this->append(ecotone: $ecotone, streamName: 'orders', sequences: [1]);
        $ecotone->triggerProjection('copying');

        self::assertSame([1], $projection->sequences);
        self::assertCount(1, $ecotone->getEventStreamEvents('copies'));
    }

    private function append(FlowTestSupport $ecotone, string $streamName, array $sequences): void
    {
        $ecotone->withEventStream($streamName, array_map(
            static fn (int $sequence): Event => Event::createWithType(eventType: 'sequence.recorded', event: ['sequence' => $sequence], metadata: [MessageHeaders::TIMESTAMP => 1_700_000_000 + $sequence]),
            $sequences,
        ));
    }

    private function bootstrap(object $projection): FlowTestSupport
    {
        return EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$projection::class],
            containerOrAvailableServices: [$projection],
            enabledModules: [],
        );
    }
}
