<?php

declare(strict_types=1);

namespace Test\Ecotone\EventSourcing\Conformance;

use Ecotone\Api\Attribute\AggregateType;
use Ecotone\Api\Attribute\Apply;
use Ecotone\Api\Attribute\Converter;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\EventSourcingAggregate;
use Ecotone\Api\Attribute\Identifier;
use Ecotone\Api\Attribute\NamedEvent;
use Ecotone\Api\Attribute\Polling;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\EventSourcing\Event;
use Ecotone\Api\EventSourcing\EventStore;
use Ecotone\Api\EventSourcing\EventStreamEmitter;
use Ecotone\Api\EventSourcing\Stream;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Api\Projecting\FromAggregateStream;
use Ecotone\Api\Projecting\FromStream;
use Ecotone\Api\Projecting\Projection;
use Ecotone\Api\Projecting\ProjectionDelete;
use Ecotone\Api\Projecting\ProjectionExecution;
use Ecotone\Api\Projecting\ProjectionFlush;
use Ecotone\Api\Projecting\ProjectionState;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Test\Ecotone\EventSourcing\EventSourcingMessagingTestCase;

/**
 * licence Apache-2.0
 * @internal
 */
final class GlobalProjectionConformanceTest extends EventSourcingMessagingTestCase
{
    private const FIRST_EVENT_TIMESTAMP = 1_700_000_000;

    public static function storages(): iterable
    {
        yield 'in-memory' => ['in-memory'];
        yield 'dbal' => ['dbal'];
    }

    #[DataProvider('storages')]
    public function test_events_appended_alternately_to_two_streams_are_each_handled_once(string $storage): void
    {
        $projection = $this->projectionOfTwoStreams();
        $ecotone = $this->bootstrap($storage, $projection);

        $this->append(ecotone: $ecotone, streamName: 'conformance_orders', sequences: [1]);
        $ecotone->triggerProjection('two_streams');
        $this->append(ecotone: $ecotone, streamName: 'conformance_payments', sequences: [2]);
        $ecotone->triggerProjection('two_streams');
        $this->append(ecotone: $ecotone, streamName: 'conformance_orders', sequences: [3]);
        $ecotone->triggerProjection('two_streams');
        $this->append(ecotone: $ecotone, streamName: 'conformance_payments', sequences: [4]);
        $ecotone->triggerProjection('two_streams');

        self::assertSame([1, 2, 3, 4], $projection->sequences);
    }

    #[DataProvider('storages')]
    public function test_events_of_two_streams_are_handled_in_the_order_of_their_timestamps(string $storage): void
    {
        $projection = $this->projectionOfTwoStreams();
        $ecotone = $this->bootstrap($storage, $projection);

        $this->append(ecotone: $ecotone, streamName: 'conformance_orders', sequences: [1, 4, 5]);
        $this->append(ecotone: $ecotone, streamName: 'conformance_payments', sequences: [2, 3, 6]);
        $ecotone->triggerProjection('two_streams');

        self::assertSame([1, 2, 3, 4, 5, 6], $projection->sequences);
    }

    #[DataProvider('storages')]
    public function test_events_with_equal_timestamps_are_handled_in_the_order_the_streams_are_declared(string $storage): void
    {
        $projection = $this->projectionOfTwoStreams();
        $ecotone = $this->bootstrap($storage, $projection);

        $this->append(ecotone: $ecotone, streamName: 'conformance_payments', sequences: [3, 4], timestamp: 10);
        $this->append(ecotone: $ecotone, streamName: 'conformance_orders', sequences: [1, 2], timestamp: 10);
        $ecotone->triggerProjection('two_streams');

        self::assertSame([1, 2, 3, 4], $projection->sequences);
    }

    #[DataProvider('storages')]
    public function test_a_stream_keeps_its_own_order_when_its_timestamps_decrease(string $storage): void
    {
        $projection = $this->projectionOfTwoStreams();
        $ecotone = $this->bootstrap($storage, $projection);

        $this->append(ecotone: $ecotone, streamName: 'conformance_orders', sequences: [10, 1]);
        $this->append(ecotone: $ecotone, streamName: 'conformance_payments', sequences: [5, 20]);
        $ecotone->triggerProjection('two_streams');

        self::assertSame([5, 10, 1, 20], $projection->sequences);
    }

    #[DataProvider('storages')]
    public function test_batches_smaller_than_the_number_of_events_continue_where_the_previous_one_ended(string $storage): void
    {
        $projection = new #[Projection('small_batches'), ProjectionExecution(eventLoadingBatchSize: 2), FromStream('conformance_orders'), FromStream('conformance_payments')] class () {
            public array $batches = [];
            private array $currentBatch = [];

            #[EventHandler('conformance.recorded')]
            public function when(array $event): void
            {
                $this->currentBatch[] = $event['sequence'];
            }

            #[ProjectionFlush]
            public function flush(): void
            {
                $this->batches[] = $this->currentBatch;
                $this->currentBatch = [];
            }
        };
        $ecotone = $this->bootstrap($storage, $projection);

        $this->append(ecotone: $ecotone, streamName: 'conformance_orders', sequences: [1, 4, 5]);
        $this->append(ecotone: $ecotone, streamName: 'conformance_payments', sequences: [2, 3]);
        $ecotone->triggerProjection('small_batches');
        $this->append(ecotone: $ecotone, streamName: 'conformance_orders', sequences: [6]);
        $ecotone->triggerProjection('small_batches');

        self::assertSame([[1, 2], [3, 4], [5], [6]], $projection->batches);
    }

    #[DataProvider('storages')]
    public function test_a_projection_linking_an_event_it_handles_to_a_stream_it_does_not_declare_handles_it_once(string $storage): void
    {
        $projection = new #[Projection('linking'), Polling('linking_runner'), FromStream('conformance_orders')] class () {
            public array $sequences = [];

            #[EventHandler('conformance.recorded')]
            public function when(array $event, EventStreamEmitter $eventStreamEmitter): void
            {
                $this->sequences[] = $event['sequence'];
                if (count($this->sequences) > 3) {
                    throw new RuntimeException('The linked event keeps coming back to the projection that linked it');
                }

                $eventStreamEmitter->linkTo('conformance_linked', [Event::createWithType('conformance.recorded', $event)]);
            }
        };
        $ecotone = $this->bootstrap($storage, $projection);

        $this->append(ecotone: $ecotone, streamName: 'conformance_orders', sequences: [1]);
        $ecotone->triggerProjection('linking');

        self::assertSame([1], $projection->sequences);
        self::assertCount(1, $ecotone->getEventStreamEvents('conformance_linked'));
    }

    #[DataProvider('storages')]
    public function test_a_projection_declaring_the_stream_it_links_to_receives_the_linked_event_once(string $storage): void
    {
        $projection = new #[Projection('linking_to_declared'), Polling('linking_to_declared_runner'), FromStream('conformance_orders'), FromStream('conformance_linked')] class () {
            public array $sequences = [];
            public array $linkedSequences = [];

            #[EventHandler('conformance.recorded')]
            public function when(array $event, EventStreamEmitter $eventStreamEmitter): void
            {
                $this->sequences[] = $event['sequence'];
                $eventStreamEmitter->linkTo('conformance_linked', [Event::createWithType('conformance.linked', $event)]);
            }

            #[EventHandler('conformance.linked')]
            public function whenLinked(array $event): void
            {
                $this->linkedSequences[] = $event['sequence'];
            }
        };
        $ecotone = $this->bootstrap($storage, $projection);

        $this->append(ecotone: $ecotone, streamName: 'conformance_orders', sequences: [1, 2]);
        $ecotone->triggerProjection('linking_to_declared');
        $this->append(ecotone: $ecotone, streamName: 'conformance_orders', sequences: [3]);
        $ecotone->triggerProjection('linking_to_declared');

        self::assertSame([1, 2, 3], $projection->sequences);
        self::assertSame([1, 2, 3], $projection->linkedSequences);
    }

    #[DataProvider('storages')]
    public function test_an_event_of_a_stream_the_projection_does_not_declare_is_not_received(string $storage): void
    {
        $projection = $this->projectionOfTwoStreams();
        $ecotone = $this->bootstrap($storage, $projection);

        $this->append(ecotone: $ecotone, streamName: 'conformance_linked', sequences: [1]);
        $this->append(ecotone: $ecotone, streamName: 'conformance_orders', sequences: [2]);
        $ecotone->triggerProjection('two_streams');

        self::assertSame([2], $projection->sequences);
    }

    #[DataProvider('storages')]
    public function test_events_the_filters_skip_neither_block_nor_repeat_later_events(string $storage): void
    {
        $projection = new #[Projection('invoices'), ProjectionExecution(eventLoadingBatchSize: 1), FromAggregateStream(InvoiceOfSharedConformanceStream::class)] class () {
            public array $sequences = [];

            #[EventHandler('conformance.recorded')]
            public function when(array $event): void
            {
                $this->sequences[] = $event['sequence'];
            }
        };
        $ecotone = $this->bootstrap($storage, $projection);

        $this->append(ecotone: $ecotone, streamName: 'conformance_shared', sequences: range(1, 8), aggregateType: 'conformance_receipt');
        $this->append(ecotone: $ecotone, streamName: 'conformance_shared', sequences: [9], aggregateType: 'conformance_invoice');
        $this->append(ecotone: $ecotone, streamName: 'conformance_shared', sequences: [10], aggregateType: 'conformance_invoice', eventName: 'conformance.not_handled');
        $ecotone->triggerProjection('invoices');
        $this->append(ecotone: $ecotone, streamName: 'conformance_shared', sequences: [11], aggregateType: 'conformance_receipt');
        $ecotone->triggerProjection('invoices');
        $this->append(ecotone: $ecotone, streamName: 'conformance_shared', sequences: [12, 13], aggregateType: 'conformance_invoice');
        $ecotone->triggerProjection('invoices');

        self::assertSame([9, 12, 13], $projection->sequences);
    }

    #[DataProvider('storages')]
    public function test_a_reset_projection_catches_up_to_the_same_result(string $storage): void
    {
        $projection = $this->projectionOfTwoStreams();
        $ecotone = $this->bootstrap($storage, $projection);

        $this->append(ecotone: $ecotone, streamName: 'conformance_orders', sequences: [1]);
        $ecotone->triggerProjection('two_streams');
        $this->append(ecotone: $ecotone, streamName: 'conformance_payments', sequences: [2, 4]);
        $this->append(ecotone: $ecotone, streamName: 'conformance_orders', sequences: [3]);
        $ecotone->triggerProjection('two_streams');
        $beforeReset = $projection->sequences;

        $ecotone->resetProjection('two_streams');

        self::assertSame([1, 2, 3, 4], $beforeReset);
        self::assertSame($beforeReset, $projection->sequences);
    }

    #[DataProvider('storages')]
    public function test_a_named_event_reaches_the_handler_of_its_class(string $storage): void
    {
        $projection = new #[Projection('named_events'), FromStream('conformance_orders')] class () {
            public array $orderIds = [];

            #[EventHandler]
            public function when(OrderPlacedForGlobalProjectionConformance $event): void
            {
                $this->orderIds[] = $event->orderId;
            }
        };
        $ecotone = $this->bootstrap($storage, $projection);

        $ecotone->withEventStream('conformance_orders', [new OrderPlacedForGlobalProjectionConformance('order-1')]);
        $ecotone->triggerProjection('named_events');

        self::assertSame(['order-1'], $projection->orderIds);
    }

    #[DataProvider('storages')]
    public function test_a_polling_projection_of_two_streams_run_by_its_poller_handles_each_event_once_in_time_order(string $storage): void
    {
        $projection = new #[Projection('polled_streams'), Polling('polled_streams_runner'), FromStream('conformance_orders'), FromStream('conformance_payments')] class () {
            public array $sequences = [];

            #[EventHandler('conformance.recorded')]
            public function when(array $event): void
            {
                $this->sequences[] = $event['sequence'];
            }
        };
        $ecotone = $this->bootstrap($storage, $projection);
        $untilCaughtUp = ExecutionPollingMetadata::createWithFinishWhenNoMessages();

        $this->append(ecotone: $ecotone, streamName: 'conformance_orders', sequences: [1, 4]);
        $this->append(ecotone: $ecotone, streamName: 'conformance_payments', sequences: [2, 3]);
        $ecotone->run('polled_streams_runner', $untilCaughtUp);
        $this->append(ecotone: $ecotone, streamName: 'conformance_payments', sequences: [5]);
        $ecotone->run('polled_streams_runner', $untilCaughtUp);
        $this->append(ecotone: $ecotone, streamName: 'conformance_orders', sequences: [6]);
        $ecotone->run('polled_streams_runner', $untilCaughtUp);

        self::assertSame([1, 2, 3, 4, 5, 6], $projection->sequences);
    }

    #[DataProvider('storages')]
    public function test_an_event_driven_projection_of_two_streams_handles_each_event_once_in_time_order(string $storage): void
    {
        $projection = $this->projectionOfTwoStreams();
        $ecotone = $this->bootstrap($storage, $projection);

        $this->append(ecotone: $ecotone, streamName: 'conformance_orders', sequences: [1, 4]);
        $this->append(ecotone: $ecotone, streamName: 'conformance_payments', sequences: [2, 3]);
        $ecotone->publishEventWithRouting('conformance.recorded', ['sequence' => 0]);
        $this->append(ecotone: $ecotone, streamName: 'conformance_payments', sequences: [5]);
        $ecotone->publishEventWithRouting('conformance.recorded', ['sequence' => 0]);
        $this->append(ecotone: $ecotone, streamName: 'conformance_orders', sequences: [6]);
        $ecotone->publishEventWithRouting('conformance.recorded', ['sequence' => 0]);

        self::assertSame([1, 2, 3, 4, 5, 6], $projection->sequences);
    }

    #[DataProvider('storages')]
    public function test_a_projection_whose_handler_fails_part_way_continues_each_stream_from_its_stored_position(string $storage): void
    {
        $projection = new #[Projection('failing_part_way'), ProjectionExecution(eventLoadingBatchSize: 2), FromStream('conformance_orders'), FromStream('conformance_payments')] class () {
            public array $attempted = [];
            public array $projected = [];
            private bool $hasFailed = false;

            #[EventHandler('conformance.recorded')]
            public function when(array $event, #[ProjectionState] array $state = []): array
            {
                $this->attempted[] = $event['sequence'];
                if ($event['sequence'] === 4 && ! $this->hasFailed) {
                    $this->hasFailed = true;
                    throw new RuntimeException('The fourth event fails once');
                }

                return $this->projected = [...$state, $event['sequence']];
            }
        };
        $ecotone = $this->bootstrap($storage, $projection);

        $this->append(ecotone: $ecotone, streamName: 'conformance_orders', sequences: [1, 3]);
        $this->append(ecotone: $ecotone, streamName: 'conformance_payments', sequences: [2, 4]);
        $failure = null;
        try {
            $ecotone->triggerProjection('failing_part_way');
        } catch (RuntimeException $exception) {
            $failure = $exception->getMessage();
        }
        $ecotone->triggerProjection('failing_part_way');
        $this->append(ecotone: $ecotone, streamName: 'conformance_orders', sequences: [5]);
        $ecotone->triggerProjection('failing_part_way');

        self::assertSame('The fourth event fails once', $failure);
        self::assertSame([1, 2, 3, 4, 3, 4, 5], $projection->attempted);
        self::assertSame([1, 2, 3, 4, 5], $projection->projected);
    }

    #[DataProvider('storages')]
    public function test_events_with_equal_timestamps_come_from_the_named_streams_before_the_aggregate_streams(string $storage): void
    {
        $projection = new #[Projection('named_and_aggregate_streams'), FromAggregateStream(InvoiceOfSharedConformanceStream::class), FromStream('conformance_payments'), FromAggregateStream(CreditNoteOfConformanceStream::class), FromStream('conformance_orders')] class () {
            public array $sequences = [];

            #[EventHandler('conformance.recorded')]
            public function when(array $event): void
            {
                $this->sequences[] = $event['sequence'];
            }
        };
        $ecotone = $this->bootstrap($storage, $projection);

        $this->append(ecotone: $ecotone, streamName: 'conformance_credit_notes', sequences: [7, 8], timestamp: 10, aggregateType: 'conformance_credit_note');
        $this->append(ecotone: $ecotone, streamName: 'conformance_shared', sequences: [5, 6], timestamp: 10, aggregateType: 'conformance_invoice');
        $this->append(ecotone: $ecotone, streamName: 'conformance_orders', sequences: [3, 4], timestamp: 10);
        $this->append(ecotone: $ecotone, streamName: 'conformance_payments', sequences: [1, 2], timestamp: 10);
        $ecotone->triggerProjection('named_and_aggregate_streams');

        self::assertSame([1, 2, 3, 4, 5, 6, 7, 8], $projection->sequences);
    }

    private function projectionOfTwoStreams(): object
    {
        return new #[Projection('two_streams'), FromStream('conformance_orders'), FromStream('conformance_payments')] class () {
            public array $sequences = [];

            #[EventHandler('conformance.recorded')]
            public function when(array $event): void
            {
                $this->sequences[] = $event['sequence'];
            }

            #[ProjectionDelete]
            public function delete(): void
            {
                $this->sequences = [];
            }
        };
    }

    private function append(FlowTestSupport $ecotone, string $streamName, array $sequences, ?int $timestamp = null, string $aggregateType = 'conformance', string $eventName = 'conformance.recorded'): void
    {
        $ecotone->getGateway(EventStore::class)->appendTo($streamName, array_map(
            static fn (int $sequence): Event => Event::createWithType(eventType: $eventName, event: ['sequence' => $sequence], metadata: [
                MessageHeaders::TIMESTAMP => self::FIRST_EVENT_TIMESTAMP + ($timestamp ?? $sequence),
                MessageHeaders::EVENT_AGGREGATE_TYPE => $aggregateType,
                MessageHeaders::EVENT_AGGREGATE_ID => "{$streamName}-{$sequence}",
                MessageHeaders::EVENT_AGGREGATE_VERSION => 1,
            ]),
            $sequences,
        ));
    }

    private function bootstrap(string $storage, object $projection): FlowTestSupport
    {
        $streams = [
            new #[Stream('conformance_orders')] class () {},
            new #[Stream('conformance_payments')] class () {},
            new #[Stream('conformance_linked')] class () {},
        ];
        $converter = new class () {
            #[Converter]
            public function fromOrderPlaced(OrderPlacedForGlobalProjectionConformance $event): array
            {
                return ['orderId' => $event->orderId];
            }

            #[Converter]
            public function toOrderPlaced(array $event): OrderPlacedForGlobalProjectionConformance
            {
                return new OrderPlacedForGlobalProjectionConformance($event['orderId']);
            }
        };
        $classesToResolve = [$projection::class, $converter::class, OrderPlacedForGlobalProjectionConformance::class, InvoiceOfSharedConformanceStream::class, CreditNoteOfConformanceStream::class, ...array_map(static fn (object $stream): string => $stream::class, $streams)];

        return $storage === 'in-memory'
            ? $this->bootstrapFlowTesting(
                classesToResolve: $classesToResolve,
                containerOrAvailableServices: [$projection, $converter],
                enabledModules: [ModulePackageList::EVENT_SOURCING_PACKAGE],
            )
            : $this->bootstrapFlowTesting(
                classesToResolve: $classesToResolve,
                containerOrAvailableServices: [$projection, $converter, DbalConnectionFactory::class => self::getConnectionFactory()],
                enabledModules: [ModulePackageList::DBAL_PACKAGE, ModulePackageList::EVENT_SOURCING_PACKAGE],
            );
    }
}

/**
 * licence Apache-2.0
 * @internal
 */
#[EventSourcingAggregate, Stream('conformance_shared'), AggregateType('conformance_invoice')]
final class InvoiceOfSharedConformanceStream
{
    #[Identifier]
    private string $invoiceId;

    #[Apply]
    public function whenRecorded(InvoiceRecordedInSharedConformanceStream $event): void
    {
    }
}

/**
 * licence Apache-2.0
 * @internal
 */
#[EventSourcingAggregate, Stream('conformance_credit_notes'), AggregateType('conformance_credit_note')]
final class CreditNoteOfConformanceStream
{
    #[Identifier]
    private string $creditNoteId;

    #[Apply]
    public function whenRecorded(InvoiceRecordedInSharedConformanceStream $event): void
    {
    }
}

/**
 * licence Apache-2.0
 * @internal
 */
final class InvoiceRecordedInSharedConformanceStream
{
}

/**
 * licence Apache-2.0
 * @internal
 */
#[NamedEvent('conformance.order_placed')]
final class OrderPlacedForGlobalProjectionConformance
{
    public function __construct(public readonly string $orderId)
    {
    }
}
