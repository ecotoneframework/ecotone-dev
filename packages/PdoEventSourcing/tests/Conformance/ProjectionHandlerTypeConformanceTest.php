<?php

declare(strict_types=1);

namespace Test\Ecotone\EventSourcing\Conformance;

use Doctrine\DBAL\Connection;
use Ecotone\Api\Attribute\AggregateType;
use Ecotone\Api\Attribute\Apply;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\Before;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Converter;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\EventSourcingAggregate;
use Ecotone\Api\Attribute\Identifier;
use Ecotone\Api\Attribute\NamedEvent;
use Ecotone\Api\Attribute\Payload;
use Ecotone\Api\Attribute\Polling;
use Ecotone\Api\Attribute\Priority;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\Attribute\Reference;
use Ecotone\Api\Dbal\Attribute\CurrentConnection;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\ErrorCode\HandlerErrorCode;
use Ecotone\Api\ErrorCode\ProjectingErrorCode;
use Ecotone\Api\EventSourcing\ErrorCode\DbalEventSourcingErrorCode;
use Ecotone\Api\EventSourcing\Event;
use Ecotone\Api\EventSourcing\EventStore;
use Ecotone\Api\EventSourcing\EventStreamEmitter;
use Ecotone\Api\EventSourcing\Stream;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\Gateway\CommandBus;
use Ecotone\Api\Gateway\EventBus;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Api\Modelling\WithAggregateVersioning;
use Ecotone\Api\Projecting\FromAggregateStream;
use Ecotone\Api\Projecting\FromStream;
use Ecotone\Api\Projecting\Partitioned;
use Ecotone\Api\Projecting\Projection;
use Ecotone\Api\Projecting\ProjectionDelete;
use Ecotone\Api\Projecting\ProjectionExecution;
use Ecotone\Api\Projecting\ProjectionFlush;
use Ecotone\Api\Projecting\ProjectionInitialization;
use Ecotone\Api\Projecting\ProjectionReset;
use Ecotone\Api\Projecting\ProjectionState;
use Ecotone\Api\Projecting\StreamSource as ApplicationStreamSource;
use Ecotone\Projecting\StreamPage;
use Ecotone\Projecting\StreamSource;
use Ecotone\Test\LicenceTesting;
use Exception;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Test\Ecotone\EventSourcing\EventSourcingMessagingTestCase;
use TypeError;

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

    #[DataProvider('storages')]
    public function test_a_handler_typed_object_receives_the_class_of_the_stored_event(string $storage): void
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

        $this->append($ecotone, new ParcelWeighed('parcel-1', 5), new ParcelMoved('parcel-1', 'Oslo'));
        $ecotone->triggerProjection(['parcels', 'parcels_by_id']);

        self::assertEquals([new ParcelWeighed('parcel-1', 5), new ParcelMoved('parcel-1', 'Oslo')], $global->handled);
        self::assertEquals($global->handled, $partitioned->handled);
    }

    #[DataProvider('storages')]
    public function test_a_handler_of_a_nullable_event_receives_that_event(string $storage): void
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
        $ecotone = $this->bootstrap(storage: $storage, projections: [$global, $partitioned]);

        $this->append($ecotone, new ParcelWeighed('parcel-1', 5), new ParcelMoved('parcel-1', 'Oslo'));
        $ecotone->triggerProjection(['parcels', 'parcels_by_id']);

        self::assertEquals([new ParcelWeighed('parcel-1', 5)], $global->handled);
        self::assertEquals($global->handled, $partitioned->handled);
    }

    #[DataProvider('storages')]
    public function test_a_handler_of_a_union_of_events_receives_each_of_them_and_no_other(string $storage): void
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
        $ecotone = $this->bootstrap(storage: $storage, projections: [$global, $partitioned]);

        $this->append($ecotone, new ParcelWeighed('parcel-1', 5), new ParcelInsured('parcel-1'), new ParcelMoved('parcel-1', 'Oslo'));
        $ecotone->triggerProjection(['parcels', 'parcels_by_id']);

        self::assertEquals([new ParcelWeighed('parcel-1', 5), new ParcelMoved('parcel-1', 'Oslo')], $global->handled);
        self::assertEquals($global->handled, $partitioned->handled);
    }

    #[DataProvider('storages')]
    public function test_a_handler_of_an_event_or_an_array_receives_the_event(string $storage): void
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
        $ecotone = $this->bootstrap(storage: $storage, projections: [$global, $partitioned]);

        $this->append($ecotone, new ParcelWeighed('parcel-1', 5));
        $ecotone->triggerProjection(['parcels', 'parcels_by_id']);

        self::assertEquals([new ParcelWeighed('parcel-1', 5)], $global->handled);
        self::assertEquals($global->handled, $partitioned->handled);
    }

    #[DataProvider('storages')]
    public function test_a_message_a_projection_handler_sends_is_not_converted_to_the_event_the_projection_handles(string $storage): void
    {
        $receiver = new class () {
            public array $received = [];

            #[CommandHandler('parcel.notify')]
            public function notify(object $command): void
            {
                $this->received[] = $command;
            }

            #[Asynchronous('commands'), CommandHandler('parcel.notifyLater', endpointId: 'parcel.notifyLater.endpoint')]
            public function notifyLater(object $command): void
            {
                $this->received[] = $command;
            }

            #[EventHandler('parcel.noted')]
            public function noted(object $event): void
            {
                $this->received[] = $event;
            }

            #[Asynchronous('events'), EventHandler('parcel.notedLater', endpointId: 'parcel.notedLater.endpoint')]
            public function notedLater(object $event): void
            {
                $this->received[] = $event;
            }
        };
        $projection = new #[Projection('parcels'), FromStream('parcels')] class () {
            public array $refusals = [];

            #[EventHandler]
            public function when(ParcelWeighed $event, #[Reference] CommandBus $commandBus, #[Reference] EventBus $eventBus): void
            {
                $payload = ['parcelId' => $event->parcelId, 'kilograms' => $event->kilograms];
                foreach ([
                    static fn () => $commandBus->sendWithRouting('parcel.notify', $payload),
                    static fn () => $eventBus->publishWithRouting('parcel.noted', $payload),
                ] as $send) {
                    try {
                        $send();
                    } catch (Exception $exception) {
                        $this->refusals[] = $exception->getCode();
                    }
                }
                $commandBus->sendWithRouting('parcel.notifyLater', $payload);
                $eventBus->publishWithRouting('parcel.notedLater', $payload);
            }
        };
        $ecotone = $this->bootstrap(storage: $storage, projections: [$projection, $receiver], extensionObjects: [SimpleMessageChannelBuilder::createQueueChannel('commands'), SimpleMessageChannelBuilder::createQueueChannel('events')]);
        $this->append($ecotone, new ParcelWeighed('parcel-1', 5));
        $ecotone->triggerProjection('parcels');

        foreach (['commands', 'events'] as $channel) {
            try {
                $ecotone->run($channel, ExecutionPollingMetadata::createWithTestingSetup(stopOnError: true));
                self::fail();
            } catch (TypeError) {
            }
        }

        self::assertSame([HandlerErrorCode::MethodParameterNotResolved->value, HandlerErrorCode::MethodParameterNotResolved->value], $projection->refusals);
        self::assertSame([], $receiver->received);
    }

    #[DataProvider('storages')]
    public function test_a_global_projection_handler_of_a_named_array_receives_a_stored_field_the_event_class_no_longer_has(string $storage): void
    {
        $projection = new #[Projection('parcels'), FromStream('parcels')] class () {
            public array $handled = [];

            #[EventHandler(ParcelWeighed::class)]
            public function when(array $event): void
            {
                $this->handled[] = $event;
            }
        };
        $ecotone = $this->bootstrap(storage: $storage, projections: [$projection]);
        $stored = ['parcelId' => 'parcel-1', 'kilograms' => 5, 'removedField' => 'kept'];

        $this->append($ecotone, Event::createWithType(ParcelWeighed::class, $stored));
        $ecotone->triggerProjection('parcels');

        self::assertSame([$stored], $projection->handled);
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
        $ecotone = $this->bootstrap(storage: $storage, projections: [$projection]);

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
        $ecotone = $this->bootstrap(storage: $storage, projections: [$projection]);

        $this->expectExceptionMessage(MessageHeaders::EVENT_AGGREGATE_ID);

        $ecotone->publishEvent(new ParcelWeighed('parcel-1', 5), [MessageHeaders::EVENT_STREAM_NAME => 'parcels', MessageHeaders::EVENT_AGGREGATE_TYPE => 'parcel']);
    }

    #[DataProvider('storages')]
    public function test_a_partitioned_projection_read_by_a_stream_source_of_the_application_runs_for_an_event_of_a_stream_it_does_not_declare(string $storage): void
    {
        $projection = new #[Projection('parcels_by_id'), FromStream('parcels', aggregateType: 'parcel'), Partitioned] class () {
            public array $handled = [];

            #[EventHandler]
            public function when(object $event): void
            {
                $this->handled[] = $event;
            }
        };
        $source = $this->streamSourceOfTheApplication();
        $ecotone = $this->bootstrap(storage: $storage, projections: [$projection, $source]);

        $ecotone->sendCommandWithRouting('courier.hire', ['courierId' => 'courier-1']);

        self::assertSame(['couriers:courier:courier-1'], array_unique($source->partitionKeys));
        self::assertEquals([new ParcelWeighed('read by the application', 7)], $projection->handled);
    }

    #[DataProvider('storages')]
    public function test_a_partitioned_projection_read_by_a_stream_source_of_the_application_runs_for_an_event_whose_aggregate_type_it_does_not_name(string $storage): void
    {
        $projection = new #[Projection('parcels_by_id'), FromStream('parcels', aggregateType: 'archived_parcel'), Partitioned] class () {
            public array $handled = [];

            #[EventHandler]
            public function when(ParcelWeighed $event): void
            {
                $this->handled[] = $event;
            }
        };
        $source = $this->streamSourceOfTheApplication();
        $ecotone = $this->bootstrap(storage: $storage, projections: [$projection, $source]);

        $ecotone->sendCommandWithRouting('parcel.weigh', ['parcelId' => 'parcel-1', 'kilograms' => 5]);

        self::assertSame(['parcels:parcel:parcel-1'], array_unique($source->partitionKeys));
        self::assertEquals([new ParcelWeighed('read by the application', 7)], $projection->handled);
    }

    #[DataProvider('storages')]
    public function test_a_partitioned_projection_read_by_a_stream_source_of_the_application_does_not_run_for_an_event_of_no_partition(string $storage): void
    {
        $projection = new #[Projection('parcels_by_id'), FromStream('parcels', aggregateType: 'parcel'), Partitioned] class () {
            #[EventHandler]
            public function when(object $event): void
            {
            }
        };
        $source = $this->streamSourceOfTheApplication();
        $ecotone = $this->bootstrap(storage: $storage, projections: [$projection, $source]);

        $ecotone->publishEvent(new ParcelInsured('parcel-1'));

        self::assertSame([], $source->partitionKeys);
    }

    #[DataProvider('storages')]
    public function test_a_published_event_naming_a_stream_without_its_aggregate_fails_for_a_projection_read_by_a_stream_source_of_the_application(string $storage): void
    {
        $projection = new #[Projection('parcels_by_id'), FromStream('parcels', aggregateType: 'parcel'), Partitioned] class () {
            #[EventHandler]
            public function when(object $event): void
            {
            }
        };
        $ecotone = $this->bootstrap(storage: $storage, projections: [$projection, $this->streamSourceOfTheApplication()]);

        $this->expectExceptionMessage(MessageHeaders::EVENT_AGGREGATE_ID);

        $ecotone->publishEvent(new ParcelInsured('parcel-1'), [MessageHeaders::EVENT_STREAM_NAME => 'couriers', MessageHeaders::EVENT_AGGREGATE_TYPE => 'courier']);
    }

    #[DataProvider('storages')]
    public function test_an_interceptor_of_a_global_projection_handler_receives_the_object_the_handler_receives(string $storage): void
    {
        $projection = new #[Projection('parcels'), FromStream('parcels')] class () {
            public array $handled = [];

            #[EventHandler]
            public function when(TrackedEvent $event): void
            {
                $this->handled[] = $event;
            }
        };
        $interceptor = new class () {
            public array $intercepted = [];

            #[Before(pointcut: EventHandler::class)]
            public function before(#[Payload] mixed $event): void
            {
                $this->intercepted[] = $event;
            }
        };
        $ecotone = $this->bootstrap(storage: $storage, projections: [$projection, $interceptor]);

        $this->append($ecotone, new ParcelWeighed('parcel-1', 5));
        $ecotone->triggerProjection('parcels');

        self::assertEquals([new ParcelWeighed('parcel-1', 5)], $interceptor->intercepted);
        self::assertEquals($interceptor->intercepted, $projection->handled);
    }

    #[DataProvider('storages')]
    public function test_an_expression_of_a_global_projection_handler_reads_the_object_the_handler_receives(string $storage): void
    {
        $projection = new #[Projection('parcels'), FromStream('parcels')] class () {
            public array $handled = [];

            #[EventHandler]
            public function when(?ParcelWeighed $event, #[Payload(expression: 'payload.kilograms')] int $kilograms): void
            {
                $this->handled[] = $kilograms;
            }
        };
        $ecotone = $this->bootstrap(storage: $storage, projections: [$projection]);

        $this->append($ecotone, new ParcelWeighed('parcel-1', 5));
        $ecotone->triggerProjection('parcels');

        self::assertSame([5], $projection->handled);
    }

    #[DataProvider('databases')]
    public function test_an_expression_of_a_global_projection_handler_typed_exactly_as_its_event_reads_the_stored_array(string $storage): void
    {
        $projection = new #[Projection('parcels'), FromStream('parcels')] class () {
            public array $handled = [];

            #[EventHandler]
            public function when(ParcelWeighed $event, #[Payload(expression: "payload['kilograms']")] int $kilograms): void
            {
                $this->handled[] = [$event, $kilograms];
            }
        };
        $ecotone = $this->bootstrap(storage: $storage, projections: [$projection]);

        $this->append($ecotone, new ParcelWeighed('parcel-1', 5));
        $ecotone->triggerProjection('parcels');

        self::assertEquals([[new ParcelWeighed('parcel-1', 5), 5]], $projection->handled);
    }

    #[DataProvider('storages')]
    public function test_a_name_with_a_wildcard_is_refused_before_a_handler_typed_object(string $storage): void
    {
        $projection = new #[Projection('parcels'), FromStream('parcels')] class () {
            #[EventHandler('parcel.*')]
            public function named(array $event): void
            {
            }

            #[EventHandler]
            public function every(object $event): void
            {
            }
        };

        $this->expectExceptionCode(ProjectingErrorCode::GlobPatternInEventHandlerRoute->value);
        $this->expectExceptionMessage(
            "Projection parcels uses glob pattern 'parcel.*' which is not allowed. "
            . 'Type the handler on a union of the events (OrderPlaced|OrderShipped), on an interface or a parent class the events share, or on object to receive every event of the streams the projection declares.'
        );

        $this->bootstrap(storage: $storage, projections: [$projection]);
    }

    #[DataProvider('storages')]
    public function test_a_name_with_a_wildcard_is_refused_after_a_handler_typed_object(string $storage): void
    {
        $projection = new #[Projection('parcels'), FromStream('parcels')] class () {
            #[EventHandler]
            public function every(object $event): void
            {
            }

            #[EventHandler('parcel.*')]
            public function named(array $event): void
            {
            }
        };

        $this->expectExceptionCode(ProjectingErrorCode::GlobPatternInEventHandlerRoute->value);
        $this->expectExceptionMessage(
            "Projection parcels uses glob pattern 'parcel.*' which is not allowed. "
            . 'Type the handler on a union of the events (OrderPlaced|OrderShipped), on an interface or a parent class the events share, or on object to receive every event of the streams the projection declares.'
        );

        $this->bootstrap(storage: $storage, projections: [$projection]);
    }

    #[DataProvider('storages')]
    public function test_every_handler_that_fits_an_event_is_called_once_from_the_most_exact_one_with_the_state_of_the_one_before(string $storage): void
    {
        $global = new #[Projection('parcels'), FromStream('parcels'), ProjectionExecution(eventLoadingBatchSize: 1)] class () {
            public array $flushed = [];
            public int $calledWithoutState = 0;

            #[EventHandler]
            public function any(object $event, #[ProjectionState] array $state = []): array
            {
                return [...$state, 'object'];
            }

            #[EventHandler]
            public function tracked(TrackedEvent $event, #[ProjectionState] array $state = []): array
            {
                return [...$state, 'interface'];
            }

            #[EventHandler, Priority(5)]
            public function ofParcel(ParcelEvent $event): void
            {
                $this->calledWithoutState++;
            }

            #[EventHandler]
            public function moved(ParcelMoved $event, #[ProjectionState] array $state = []): array
            {
                return [...$state, 'parent'];
            }

            #[EventHandler]
            public function returned(ParcelReturned|InsuredEvent $event, #[ProjectionState] array $state = []): array
            {
                return [...$state, 'event itself'];
            }

            #[ProjectionFlush]
            public function flush(#[ProjectionState] array $state = []): void
            {
                $this->flushed[] = $state;
            }

            #[ProjectionReset]
            public function reset(): void
            {
                $this->flushed = [];
                $this->calledWithoutState = 0;
            }
        };
        $partitioned = new #[Projection('parcels_by_id'), FromAggregateStream(Parcel::class), Partitioned, ProjectionExecution(eventLoadingBatchSize: 1)] class () {
            public array $flushed = [];
            public int $calledWithoutState = 0;

            #[EventHandler]
            public function any(object $event, #[ProjectionState] array $state = []): array
            {
                return [...$state, 'object'];
            }

            #[EventHandler]
            public function tracked(TrackedEvent $event, #[ProjectionState] array $state = []): array
            {
                return [...$state, 'interface'];
            }

            #[EventHandler, Priority(5)]
            public function ofParcel(ParcelEvent $event): void
            {
                $this->calledWithoutState++;
            }

            #[EventHandler]
            public function moved(ParcelMoved $event, #[ProjectionState] array $state = []): array
            {
                return [...$state, 'parent'];
            }

            #[EventHandler]
            public function returned(ParcelReturned|InsuredEvent $event, #[ProjectionState] array $state = []): array
            {
                return [...$state, 'event itself'];
            }

            #[ProjectionFlush]
            public function flush(#[ProjectionState] array $state = []): void
            {
                $this->flushed[] = $state;
            }

            #[ProjectionReset]
            public function reset(): void
            {
                $this->flushed = [];
                $this->calledWithoutState = 0;
            }
        };
        $ecotone = $this->bootstrap(storage: $storage, projections: [$global, $partitioned]);
        $afterFirstEvent = ['event itself', 'parent', 'interface', 'object'];
        $afterSecondEvent = [...$afterFirstEvent, ...$afterFirstEvent];

        $this->append($ecotone, new ParcelReturned('parcel-1', 'Oslo'), new ParcelReturned('parcel-1', 'Oslo'));
        $ecotone->triggerProjection(['parcels', 'parcels_by_id']);

        self::assertSame([$afterFirstEvent, $afterSecondEvent], $global->flushed);
        self::assertSame($global->flushed, $partitioned->flushed);
        self::assertSame([2, 2], [$global->calledWithoutState, $partitioned->calledWithoutState]);

        $ecotone->runConsoleCommand('ecotone:projection:rebuild', ['name' => 'parcels']);
        $ecotone->runConsoleCommand('ecotone:projection:rebuild', ['name' => 'parcels_by_id']);

        self::assertSame([$afterFirstEvent, $afterSecondEvent], $global->flushed);
        self::assertSame($global->flushed, $partitioned->flushed);
        self::assertSame([2, 2], [$global->calledWithoutState, $partitioned->calledWithoutState]);
    }

    #[DataProvider('storages')]
    public function test_handlers_as_exact_as_each_other_are_called_by_priority_and_then_as_declared(string $storage): void
    {
        $projection = new #[Projection('parcels'), FromStream('parcels')] class () {
            public array $called = [];

            #[EventHandler]
            public function any(object $event): void
            {
                $this->called[] = 'object';
            }

            #[EventHandler]
            public function tracked(TrackedEvent $event): void
            {
                $this->called[] = 'declared first';
            }

            #[EventHandler]
            public function insured(InsuredEvent $event): void
            {
                $this->called[] = 'declared second';
            }

            #[EventHandler, Priority(5)]
            public function ofParcel(ParcelEvent $event): void
            {
                $this->called[] = 'with priority';
            }
        };
        $ecotone = $this->bootstrap(storage: $storage, projections: [$projection]);

        $this->append($ecotone, new ParcelReturned('parcel-1', 'Oslo'));
        $ecotone->triggerProjection('parcels');

        self::assertSame(['with priority', 'declared first', 'declared second', 'object'], $projection->called);
    }

    #[DataProvider('storages')]
    public function test_events_emitted_by_several_handlers_of_one_event_keep_the_order_of_the_handlers(string $storage): void
    {
        $projection = new #[Projection('parcels'), Polling('parcels_runner'), FromStream('parcels')] class () {
            #[EventHandler]
            public function any(object $event, #[Reference] EventStreamEmitter $emitter): void
            {
                $emitter->linkTo('couriers', [Event::createWithType('from.object', [])]);
            }

            #[EventHandler]
            public function returned(ParcelReturned $event, #[Reference] EventStreamEmitter $emitter): void
            {
                $emitter->linkTo('couriers', [Event::createWithType('from.event', [])]);
            }
        };
        $ecotone = $this->bootstrap(storage: $storage, projections: [$projection]);

        $this->append($ecotone, new ParcelReturned('parcel-1', 'Oslo'), new ParcelReturned('parcel-1', 'Oslo'));
        $ecotone->triggerProjection('parcels');

        self::assertSame(['from.event', 'from.object', 'from.event', 'from.object'], array_map(static fn (Event $event): string => $event->eventName, [...$ecotone->getGateway(EventStore::class)->load('couriers')]));
    }

    public static function databases(): iterable
    {
        yield 'dbal' => ['dbal'];
        yield 'sqlite' => ['sqlite'];
    }

    #[DataProvider('databases')]
    public function test_what_the_first_handler_wrote_is_rolled_back_when_the_second_fails(string $storage): void
    {
        $projection = new #[Projection('parcels'), FromStream('parcels')] class () {
            public bool $fails = true;

            #[EventHandler]
            public function any(object $event): void
            {
                if ($this->fails) {
                    throw new RuntimeException('second handler failed');
                }
            }

            #[EventHandler]
            public function returned(ParcelReturned $event, #[CurrentConnection] Connection $connection): void
            {
                $connection->insert('returned_parcels', ['parcel_id' => $event->parcelId]);
            }

            #[QueryHandler('parcels.returned')]
            public function all(#[CurrentConnection] Connection $connection): array
            {
                return $connection->fetchFirstColumn('SELECT parcel_id FROM returned_parcels');
            }

            #[ProjectionInitialization]
            public function init(#[CurrentConnection] Connection $connection): void
            {
                $connection->executeStatement('DROP TABLE IF EXISTS returned_parcels');
                $connection->executeStatement('CREATE TABLE returned_parcels (parcel_id VARCHAR(36))');
            }
        };
        $ecotone = $this->bootstrap(storage: $storage, projections: [$projection]);
        $ecotone->initializeProjection('parcels');
        $this->append($ecotone, new ParcelReturned('parcel-1', 'Oslo'));

        try {
            $ecotone->triggerProjection('parcels');
            self::fail();
        } catch (RuntimeException $exception) {
            self::assertSame('second handler failed', $exception->getMessage());
        }
        self::assertSame([], $ecotone->sendQueryWithRouting('parcels.returned'));

        $projection->fails = false;
        $ecotone->triggerProjection('parcels');

        self::assertSame(['parcel-1'], $ecotone->sendQueryWithRouting('parcels.returned'));
    }

    #[DataProvider('storages')]
    public function test_two_handlers_of_the_event_itself_are_refused_with_both_named(string $storage): void
    {
        $projection = new #[Projection('parcels'), FromStream('parcels')] class () {
            #[EventHandler]
            public function byClass(ParcelReturned $event): void
            {
            }

            #[EventHandler(ParcelReturned::NAME)]
            public function byName(array $event): void
            {
            }
        };
        $ecotone = $this->bootstrap(storage: $storage, projections: [$projection]);
        $this->append($ecotone, new ParcelReturned('parcel-1', 'Oslo'));

        $this->expectExceptionCode(HandlerErrorCode::RouterMultipleEndpointsResolved->value);
        $this->expectExceptionMessage('::byClass and ' . $projection::class . '::byName. Join these handlers into one, or remove one of them.');

        $ecotone->triggerProjection('parcels');
    }

    #[DataProvider('storages')]
    public function test_two_handlers_of_the_same_type_are_refused_with_both_named(string $storage): void
    {
        $projection = new #[Projection('parcels'), FromStream('parcels'), Polling('parcels_runner')] class () {
            #[EventHandler]
            public function first(TrackedEvent $event): void
            {
            }

            #[EventHandler]
            public function second(TrackedEvent $event): void
            {
            }
        };
        $ecotone = $this->bootstrap(storage: $storage, projections: [$projection]);
        $this->append($ecotone, new ParcelWeighed('parcel-1', 5));

        $this->expectExceptionCode(HandlerErrorCode::RouterMultipleEndpointsResolved->value);
        $this->expectExceptionMessage('the projection handles event ' . ParcelWeighed::class . ' as ' . TrackedEvent::class . ' in ' . $projection::class . '::first and ' . $projection::class . '::second. Join these handlers into one, or remove one of them.');

        $ecotone->triggerProjection('parcels');
    }

    #[DataProvider('storages')]
    public function test_a_handler_typed_on_an_interface_receives_each_event_of_it(string $storage): void
    {
        $global = new #[Projection('parcels'), FromStream('parcels'), ProjectionExecution(eventLoadingBatchSize: 1)] class () {
            public array $handled = [];

            #[EventHandler]
            public function when(TrackedEvent $event): void
            {
                $this->handled[] = $event;
            }

            #[ProjectionReset]
            public function reset(): void
            {
                $this->handled = [];
            }
        };
        $partitioned = new #[Projection('parcels_by_id'), FromAggregateStream(Parcel::class), Partitioned, ProjectionExecution(eventLoadingBatchSize: 1)] class () {
            public array $handled = [];

            #[EventHandler]
            public function when(TrackedEvent $event): void
            {
                $this->handled[] = $event;
            }

            #[ProjectionReset]
            public function reset(): void
            {
                $this->handled = [];
            }
        };
        $ecotone = $this->bootstrap(storage: $storage, projections: [$global, $partitioned]);
        $expected = [new ParcelWeighed('parcel-1', 5), new ParcelWeighed('parcel-1', 6)];

        $this->append($ecotone, new ParcelInsured('parcel-1'), new ParcelWeighed('parcel-1', 5), new ParcelMoved('parcel-1', 'Oslo'), new ParcelWeighed('parcel-1', 6));
        $ecotone->triggerProjection(['parcels', 'parcels_by_id']);
        self::assertEquals([$expected, $expected], [$global->handled, $partitioned->handled]);

        $ecotone->triggerProjection(['parcels', 'parcels_by_id']);
        self::assertEquals([$expected, $expected], [$global->handled, $partitioned->handled]);

        $ecotone->runConsoleCommand('ecotone:projection:rebuild', ['name' => 'parcels']);
        $ecotone->runConsoleCommand('ecotone:projection:rebuild', ['name' => 'parcels_by_id']);
        self::assertEquals([$expected, $expected], [$global->handled, $partitioned->handled]);
    }

    #[DataProvider('storages')]
    public function test_a_handler_typed_on_an_abstract_class_receives_each_event_extending_it(string $storage): void
    {
        $global = new #[Projection('parcels'), FromStream('parcels'), ProjectionExecution(eventLoadingBatchSize: 1)] class () {
            public array $handled = [];

            #[EventHandler]
            public function when(StoredParcelEvent $event): void
            {
                $this->handled[] = $event;
            }

            #[ProjectionReset]
            public function reset(): void
            {
                $this->handled = [];
            }
        };
        $partitioned = new #[Projection('parcels_by_id'), FromAggregateStream(Parcel::class), Partitioned, ProjectionExecution(eventLoadingBatchSize: 1)] class () {
            public array $handled = [];

            #[EventHandler]
            public function when(StoredParcelEvent $event): void
            {
                $this->handled[] = $event;
            }

            #[ProjectionReset]
            public function reset(): void
            {
                $this->handled = [];
            }
        };
        $ecotone = $this->bootstrap(storage: $storage, projections: [$global, $partitioned]);
        $expected = [new ParcelInsured('parcel-1')];

        $this->append($ecotone, new ParcelWeighed('parcel-1', 5), new ParcelInsured('parcel-1'), new ParcelMoved('parcel-1', 'Oslo'));
        $ecotone->triggerProjection(['parcels', 'parcels_by_id']);
        self::assertEquals([$expected, $expected], [$global->handled, $partitioned->handled]);

        $ecotone->triggerProjection(['parcels', 'parcels_by_id']);
        self::assertEquals([$expected, $expected], [$global->handled, $partitioned->handled]);

        $ecotone->runConsoleCommand('ecotone:projection:rebuild', ['name' => 'parcels']);
        $ecotone->runConsoleCommand('ecotone:projection:rebuild', ['name' => 'parcels_by_id']);
        self::assertEquals([$expected, $expected], [$global->handled, $partitioned->handled]);
    }

    #[DataProvider('storages')]
    public function test_a_handler_of_a_union_with_an_interface_receives_each_event_of_both(string $storage): void
    {
        $global = new #[Projection('parcels'), FromStream('parcels'), ProjectionExecution(eventLoadingBatchSize: 1)] class () {
            public array $handled = [];

            #[EventHandler]
            public function when(TrackedEvent|ParcelMoved $event): void
            {
                $this->handled[] = $event;
            }

            #[ProjectionReset]
            public function reset(): void
            {
                $this->handled = [];
            }
        };
        $partitioned = new #[Projection('parcels_by_id'), FromAggregateStream(Parcel::class), Partitioned, ProjectionExecution(eventLoadingBatchSize: 1)] class () {
            public array $handled = [];

            #[EventHandler]
            public function when(TrackedEvent|ParcelMoved $event): void
            {
                $this->handled[] = $event;
            }

            #[ProjectionReset]
            public function reset(): void
            {
                $this->handled = [];
            }
        };
        $ecotone = $this->bootstrap(storage: $storage, projections: [$global, $partitioned]);
        $expected = [new ParcelWeighed('parcel-1', 5), new ParcelMoved('parcel-1', 'Oslo')];

        $this->append($ecotone, new ParcelWeighed('parcel-1', 5), new ParcelInsured('parcel-1'), new ParcelMoved('parcel-1', 'Oslo'));
        $ecotone->triggerProjection(['parcels', 'parcels_by_id']);
        self::assertEquals([$expected, $expected], [$global->handled, $partitioned->handled]);

        $ecotone->triggerProjection(['parcels', 'parcels_by_id']);
        self::assertEquals([$expected, $expected], [$global->handled, $partitioned->handled]);

        $ecotone->runConsoleCommand('ecotone:projection:rebuild', ['name' => 'parcels']);
        $ecotone->runConsoleCommand('ecotone:projection:rebuild', ['name' => 'parcels_by_id']);
        self::assertEquals([$expected, $expected], [$global->handled, $partitioned->handled]);
    }

    #[DataProvider('storages')]
    public function test_a_handler_typed_on_an_interface_leaves_the_other_handlers_what_fits_them(string $storage): void
    {
        $global = new #[Projection('parcels'), FromStream('parcels'), ProjectionExecution(eventLoadingBatchSize: 1)] class () {
            public array $handled = [];

            #[EventHandler]
            public function tracked(TrackedEvent $event): void
            {
                $this->handled[] = ['tracked' => $event];
            }

            #[EventHandler]
            public function moved(ParcelMoved $event): void
            {
                $this->handled[] = ['moved' => $event];
            }

            #[EventHandler('parcel.painted')]
            public function named(array $event): void
            {
                $this->handled[] = ['named' => $event['colour']];
            }

            #[ProjectionReset]
            public function reset(): void
            {
                $this->handled = [];
            }
        };
        $partitioned = new #[Projection('parcels_by_id'), FromAggregateStream(Parcel::class), Partitioned, ProjectionExecution(eventLoadingBatchSize: 1)] class () {
            public array $handled = [];

            #[EventHandler]
            public function tracked(TrackedEvent $event): void
            {
                $this->handled[] = ['tracked' => $event];
            }

            #[EventHandler]
            public function moved(ParcelMoved $event): void
            {
                $this->handled[] = ['moved' => $event];
            }

            #[EventHandler('parcel.painted')]
            public function named(array $event): void
            {
                $this->handled[] = ['named' => $event['colour']];
            }

            #[ProjectionReset]
            public function reset(): void
            {
                $this->handled = [];
            }
        };
        $ecotone = $this->bootstrap(storage: $storage, projections: [$global, $partitioned]);
        $expected = [['tracked' => new ParcelWeighed('parcel-1', 5)], ['moved' => new ParcelMoved('parcel-1', 'Oslo')], ['named' => 'red']];

        $this->append($ecotone, new ParcelInsured('parcel-1'), new ParcelWeighed('parcel-1', 5), new ParcelMoved('parcel-1', 'Oslo'), Event::createWithType('parcel.painted', ['colour' => 'red']));
        $ecotone->triggerProjection(['parcels', 'parcels_by_id']);
        self::assertEquals([$expected, $expected], [$global->handled, $partitioned->handled]);

        $ecotone->triggerProjection(['parcels', 'parcels_by_id']);
        self::assertEquals([$expected, $expected], [$global->handled, $partitioned->handled]);

        $ecotone->runConsoleCommand('ecotone:projection:rebuild', ['name' => 'parcels']);
        $ecotone->runConsoleCommand('ecotone:projection:rebuild', ['name' => 'parcels_by_id']);
        self::assertEquals([$expected, $expected], [$global->handled, $partitioned->handled]);
    }

    #[DataProvider('storages')]
    public function test_an_event_no_handler_takes_is_skipped_and_the_projection_moves_on(string $storage): void
    {
        $global = new #[Projection('parcels'), FromStream('parcels'), ProjectionExecution(eventLoadingBatchSize: 1)] class () {
            public array $handled = [];

            #[EventHandler]
            public function when(TrackedEvent $event): void
            {
                $this->handled[] = $event;
            }

            #[ProjectionReset]
            public function reset(): void
            {
                $this->handled = [];
            }
        };
        $partitioned = new #[Projection('parcels_by_id'), FromAggregateStream(Parcel::class), Partitioned, ProjectionExecution(eventLoadingBatchSize: 1)] class () {
            public array $handled = [];

            #[EventHandler]
            public function when(TrackedEvent $event): void
            {
                $this->handled[] = $event;
            }

            #[ProjectionReset]
            public function reset(): void
            {
                $this->handled = [];
            }
        };
        $ecotone = $this->bootstrap(storage: $storage, projections: [$global, $partitioned]);
        $expected = [new ParcelWeighed('parcel-1', 5)];

        $this->append($ecotone, Event::createWithType('parcel.unknown', ['parcelId' => 'parcel-1']), Event::createWithType('App\Removed\ParcelPainted', ['parcelId' => 'parcel-1']), Event::createWithType(ParcelInsured::class, ['stored' => 'before the class changed']), new ParcelWeighed('parcel-1', 5));
        $ecotone->triggerProjection(['parcels', 'parcels_by_id']);
        self::assertEquals([$expected, $expected], [$global->handled, $partitioned->handled]);

        $ecotone->triggerProjection(['parcels', 'parcels_by_id']);
        self::assertEquals([$expected, $expected], [$global->handled, $partitioned->handled]);

        $ecotone->runConsoleCommand('ecotone:projection:rebuild', ['name' => 'parcels']);
        $ecotone->runConsoleCommand('ecotone:projection:rebuild', ['name' => 'parcels_by_id']);
        self::assertEquals([$expected, $expected], [$global->handled, $partitioned->handled]);
    }

    #[DataProvider('storages')]
    public function test_only_an_interface_makes_a_projection_read_the_events_it_does_not_handle(string $storage): void
    {
        $handlingInterface = new #[Projection('tracked_parcels'), FromStream('parcels'), ProjectionExecution(eventLoadingBatchSize: 1)] class () {
            public int $batches = 0;

            #[EventHandler]
            public function when(TrackedEvent $event): void
            {
            }

            #[ProjectionFlush]
            public function flush(): void
            {
                $this->batches++;
            }
        };
        $handlingConcreteEvents = new #[Projection('weighed_parcels'), FromStream('parcels'), ProjectionExecution(eventLoadingBatchSize: 1)] class () {
            public int $batches = 0;

            #[EventHandler]
            public function when(ParcelWeighed|ParcelReturned $event): void
            {
            }

            #[EventHandler('parcel.painted')]
            public function whenPainted(array $event): void
            {
            }

            #[ProjectionFlush]
            public function flush(): void
            {
                $this->batches++;
            }
        };
        $ecotone = $this->bootstrap(storage: $storage, projections: [$handlingInterface, $handlingConcreteEvents]);

        $this->append($ecotone, new ParcelInsured('parcel-1'), new ParcelInsured('parcel-1'), new ParcelWeighed('parcel-1', 5));
        $ecotone->triggerProjection(['tracked_parcels', 'weighed_parcels']);

        self::assertSame([3, 1], [$handlingInterface->batches, $handlingConcreteEvents->batches]);
    }

    #[DataProvider('storages')]
    public function test_an_event_driven_projection_typed_on_an_interface_runs_for_a_published_event_of_it(string $storage): void
    {
        $global = new #[Projection('parcels'), FromStream('parcels'), ProjectionExecution(eventLoadingBatchSize: 1)] class () {
            public array $handled = [];

            #[EventHandler]
            public function when(TrackedEvent $event): void
            {
                $this->handled[] = $event;
            }

            #[ProjectionReset]
            public function reset(): void
            {
                $this->handled = [];
            }
        };
        $partitioned = new #[Projection('parcels_by_id'), FromAggregateStream(Parcel::class), Partitioned, ProjectionExecution(eventLoadingBatchSize: 1)] class () {
            public array $handled = [];

            #[EventHandler]
            public function when(TrackedEvent $event): void
            {
                $this->handled[] = $event;
            }

            #[ProjectionReset]
            public function reset(): void
            {
                $this->handled = [];
            }
        };
        $ecotone = $this->bootstrap(storage: $storage, projections: [$global, $partitioned]);

        $ecotone->sendCommandWithRouting('courier.hire', ['courierId' => 'courier-1']);
        $ecotone->sendCommandWithRouting('parcel.weigh', ['parcelId' => 'parcel-1', 'kilograms' => 5]);

        self::assertEquals([new ParcelWeighed('parcel-1', 5)], $global->handled);
        self::assertEquals($global->handled, $partitioned->handled);
    }

    #[DataProvider('storages')]
    public function test_a_polling_projection_typed_on_an_interface_receives_each_event_of_it(string $storage): void
    {
        $projection = new #[Projection('parcels'), Polling('parcels_runner'), FromStream('parcels')] class () {
            public array $handled = [];

            #[EventHandler]
            public function when(TrackedEvent $event): void
            {
                $this->handled[] = $event;
            }
        };
        $ecotone = $this->bootstrap(storage: $storage, projections: [$projection]);

        $this->append($ecotone, new ParcelInsured('parcel-1'), new ParcelWeighed('parcel-1', 5));
        $ecotone->run('parcels_runner', ExecutionPollingMetadata::createWithTestingSetup());

        self::assertEquals([new ParcelWeighed('parcel-1', 5)], $projection->handled);
    }

    public static function waysToReplay(): iterable
    {
        foreach (self::databases() as $name => [$storage]) {
            yield "{$name} reset" => [$storage, 'reset'];
            yield "{$name} rebuild" => [$storage, 'rebuild'];
            yield "{$name} delete and backfill" => [$storage, 'backfill'];
        }
    }

    #[DataProvider('waysToReplay')]
    public function test_events_passed_over_before_a_handler_was_typed_on_an_interface_are_handled_after_a_replay_only(string $storage, string $replay): void
    {
        $connection = $storage === 'sqlite' ? $this->sqliteConnection() : self::getConnectionFactory();
        $before = [
            new #[Projection('parcels'), FromStream('parcels')] class () {
                #[EventHandler]
                public function when(ParcelMoved $event): void
                {
                }
            },
            new #[Projection('parcels_by_id'), FromAggregateStream(Parcel::class), Partitioned] class () {
                #[EventHandler]
                public function when(ParcelMoved $event): void
                {
                }
            },
        ];
        $ecotone = $this->bootstrap(storage: $storage, projections: $before, connection: $connection);
        $this->append($ecotone, new ParcelWeighed('parcel-1', 5), new ParcelMoved('parcel-1', 'Oslo'));
        $ecotone->triggerProjection(['parcels', 'parcels_by_id']);

        $global = new #[Projection('parcels'), FromStream('parcels'), ProjectionExecution(eventLoadingBatchSize: 1)] class () {
            public array $handled = [];

            #[EventHandler]
            public function when(TrackedEvent|ParcelMoved $event): void
            {
                $this->handled[] = $event;
            }

            #[ProjectionReset]
            public function reset(): void
            {
                $this->handled = [];
            }

            #[ProjectionDelete]
            public function delete(): void
            {
                $this->handled = [];
            }
        };
        $partitioned = new #[Projection('parcels_by_id'), FromAggregateStream(Parcel::class), Partitioned, ProjectionExecution(eventLoadingBatchSize: 1)] class () {
            public array $handled = [];

            #[EventHandler]
            public function when(TrackedEvent|ParcelMoved $event): void
            {
                $this->handled[] = $event;
            }

            #[ProjectionReset]
            public function reset(): void
            {
                $this->handled = [];
            }

            #[ProjectionDelete]
            public function delete(): void
            {
                $this->handled = [];
            }
        };
        $ecotone = $this->bootstrap(storage: $storage, projections: [$global, $partitioned], connection: $connection);
        $this->append($ecotone, new ParcelWeighed('parcel-1', 6));
        $ecotone->triggerProjection(['parcels', 'parcels_by_id']);

        self::assertEquals([new ParcelWeighed('parcel-1', 6)], $global->handled);
        self::assertEquals($global->handled, $partitioned->handled);

        foreach (['parcels', 'parcels_by_id'] as $projection) {
            match ($replay) {
                'reset' => $ecotone->resetProjection($projection)->triggerProjection($projection),
                'rebuild' => $ecotone->runConsoleCommand('ecotone:projection:rebuild', ['name' => $projection]),
                'backfill' => $ecotone->deleteProjection($projection)->initializeProjection($projection)->runConsoleCommand('ecotone:projection:backfill', ['name' => $projection]),
            };
        }

        $all = [new ParcelWeighed('parcel-1', 5), new ParcelMoved('parcel-1', 'Oslo'), new ParcelWeighed('parcel-1', 6)];
        self::assertEquals($all, $global->handled);
        self::assertEquals($global->handled, $partitioned->handled);
    }

    #[DataProvider('databases')]
    public function test_an_event_of_no_aggregate_is_refused_in_a_stream_whose_partitioned_projection_is_typed_on_an_interface(string $storage): void
    {
        $projection = new #[Projection('parcels_by_id'), FromAggregateStream(Parcel::class), Partitioned] class () {
            #[EventHandler]
            public function when(TrackedEvent $event): void
            {
            }
        };
        $ecotone = $this->bootstrap(storage: $storage, projections: [$projection]);

        $this->expectExceptionCode(DbalEventSourcingErrorCode::AggregatelessEventInPartitionedStream->value);
        $this->expectExceptionMessage(self::refusalOfAnEventWithoutAnAggregate('parcel.unknown', 'parcels_by_id'));

        $ecotone->withEventStream('parcels', [Event::createWithType('parcel.unknown', ['parcelId' => 'parcel-1'])]);
    }

    #[DataProvider('databases')]
    public function test_an_event_of_no_aggregate_is_refused_in_a_stream_whose_global_projection_of_an_aggregate_is_typed_on_an_interface(string $storage): void
    {
        $projection = new #[Projection('parcels'), FromAggregateStream(Parcel::class)] class () {
            #[EventHandler]
            public function when(TrackedEvent $event): void
            {
            }
        };
        $ecotone = $this->bootstrap(storage: $storage, projections: [$projection]);

        $this->expectExceptionCode(DbalEventSourcingErrorCode::AggregatelessEventInPartitionedStream->value);
        $this->expectExceptionMessage(self::refusalOfAnEventWithoutAnAggregate('parcel.unknown', 'parcels'));

        $ecotone->withEventStream('parcels', [Event::createWithType('parcel.unknown', ['parcelId' => 'parcel-1'])]);
    }

    #[DataProvider('databases')]
    public function test_an_event_of_no_aggregate_extending_the_parent_a_handler_is_typed_on_is_refused_in_a_stream_read_with_an_aggregate_type(string $storage): void
    {
        $projection = new #[Projection('parcels'), FromStream('parcels', aggregateType: 'parcel')] class () {
            #[EventHandler]
            public function when(ParcelMoved $event): void
            {
            }
        };
        $ecotone = $this->bootstrap(storage: $storage, projections: [$projection]);
        $ecotone->withEventStream('parcels', [Event::createWithType('parcel.unknown', ['parcelId' => 'parcel-1'])]);

        $this->expectExceptionCode(DbalEventSourcingErrorCode::AggregatelessEventInPartitionedStream->value);
        $this->expectExceptionMessage(self::refusalOfAnEventWithoutAnAggregate(ParcelReturned::NAME, 'parcels'));

        $ecotone->withEventStream('parcels', [Event::create(new ParcelReturned('parcel-1', 'Oslo'))]);
    }

    #[DataProvider('databases')]
    public function test_an_event_is_taken_with_an_aggregate_or_in_a_stream_of_its_own_beside_a_projection_reading_by_aggregate_type(string $storage): void
    {
        $projection = new #[Projection('parcels'), FromAggregateStream(Parcel::class)] class () {
            public array $handled = [];

            #[EventHandler]
            public function when(TrackedEvent $event): void
            {
                $this->handled[] = $event;
            }
        };
        $ecotone = $this->bootstrap(storage: $storage, projections: [$projection]);

        $this->append($ecotone, new ParcelWeighed('parcel-1', 5));
        $ecotone->withEventStream('couriers', [Event::create(new ParcelWeighed('parcel-2', 6))]);
        $ecotone->triggerProjection('parcels');

        self::assertEquals([new ParcelWeighed('parcel-1', 5)], $projection->handled);
    }

    #[DataProvider('databases')]
    public function test_an_event_without_an_aggregate_is_taken_beside_a_projection_reading_by_aggregate_type_whose_concrete_events_do_not_include_it(string $storage): void
    {
        $projection = new #[Projection('parcels'), FromAggregateStream(Parcel::class)] class () {
            public array $handled = [];

            #[EventHandler]
            public function when(ParcelWeighed $event): void
            {
                $this->handled[] = $event;
            }
        };
        $ecotone = $this->bootstrap(storage: $storage, projections: [$projection]);

        $ecotone->withEventStream('parcels', [Event::create(new ParcelInsured('parcel-1'))]);
        $this->append($ecotone, new ParcelWeighed('parcel-1', 5));
        $ecotone->triggerProjection('parcels');

        self::assertEquals([new ParcelWeighed('parcel-1', 5)], $projection->handled);
    }

    #[DataProvider('databases')]
    public function test_a_global_projection_of_a_stream_without_an_aggregate_type_handles_an_event_without_an_aggregate(string $storage): void
    {
        $projection = new #[Projection('parcels'), FromStream('parcels')] class () {
            public array $handled = [];

            #[EventHandler]
            public function when(TrackedEvent $event): void
            {
                $this->handled[] = $event;
            }
        };
        $ecotone = $this->bootstrap(storage: $storage, projections: [$projection]);

        $ecotone->withEventStream('parcels', [Event::create(new ParcelWeighed('parcel-1', 5))]);
        $ecotone->triggerProjection('parcels');

        self::assertEquals([new ParcelWeighed('parcel-1', 5)], $projection->handled);
    }

    #[DataProvider('storages')]
    public function test_a_handler_typed_on_a_concrete_parent_receives_it_and_each_event_class_the_application_knows_to_extend_it(string $storage): void
    {
        $global = new #[Projection('parcels'), FromStream('parcels'), ProjectionExecution(eventLoadingBatchSize: 1)] class () {
            public array $handled = [];

            #[EventHandler]
            public function when(ParcelMoved $event): void
            {
                $this->handled[] = $event;
            }

            #[ProjectionReset]
            public function reset(): void
            {
                $this->handled = [];
            }
        };
        $partitioned = new #[Projection('parcels_by_id'), FromAggregateStream(Parcel::class), Partitioned, ProjectionExecution(eventLoadingBatchSize: 1)] class () {
            public array $handled = [];

            #[EventHandler]
            public function when(ParcelMoved $event): void
            {
                $this->handled[] = $event;
            }

            #[ProjectionReset]
            public function reset(): void
            {
                $this->handled = [];
            }
        };
        $ecotone = $this->bootstrap(storage: $storage, projections: [$global, $partitioned]);
        $expected = [new ParcelMoved('parcel-1', 'Oslo'), new ParcelReturned('parcel-1', 'Oslo'), new ParcelMovedAbroad('parcel-1', 'Riga')];

        $this->append($ecotone, new ParcelWeighed('parcel-1', 5), new ParcelMoved('parcel-1', 'Oslo'), new ParcelReturned('parcel-1', 'Oslo'), new ParcelMovedAbroad('parcel-1', 'Riga'), new ParcelMovedUnknownToTheApplication('parcel-1', 'Rome'));
        $ecotone->triggerProjection(['parcels', 'parcels_by_id']);
        self::assertEquals([$expected, $expected], [$global->handled, $partitioned->handled]);

        $ecotone->triggerProjection(['parcels', 'parcels_by_id']);
        self::assertEquals([$expected, $expected], [$global->handled, $partitioned->handled]);

        $ecotone->runConsoleCommand('ecotone:projection:rebuild', ['name' => 'parcels']);
        $ecotone->runConsoleCommand('ecotone:projection:rebuild', ['name' => 'parcels_by_id']);
        self::assertEquals([$expected, $expected], [$global->handled, $partitioned->handled]);
    }

    #[DataProvider('storages')]
    public function test_a_handler_typed_on_a_concrete_parent_does_not_make_the_projection_read_other_events(string $storage): void
    {
        $projection = new #[Projection('moved_parcels'), FromStream('parcels'), ProjectionExecution(eventLoadingBatchSize: 1)] class () {
            public int $batches = 0;

            #[EventHandler]
            public function when(ParcelMoved $event): void
            {
            }

            #[ProjectionFlush]
            public function flush(): void
            {
                $this->batches++;
            }
        };
        $ecotone = $this->bootstrap(storage: $storage, projections: [$projection]);

        $this->append($ecotone, new ParcelInsured('parcel-1'), new ParcelInsured('parcel-1'), new ParcelReturned('parcel-1', 'Oslo'));
        $ecotone->triggerProjection('moved_parcels');

        self::assertSame(1, $projection->batches);
    }

    private static function refusalOfAnEventWithoutAnAggregate(string $eventName, string $projectionName): string
    {
        return "Cannot append event {$eventName} without an aggregate to stream 'parcels': "
            . "projection '{$projectionName}' handles this event and reads the stream by aggregate type "
            . '(#[Partitioned], #[FromAggregateStream], or #[FromStream] with an aggregateType), so it would never see it. '
            . 'Record the event with an aggregate, append it to a stream of its own, type the handlers of the projection on concrete events that do not include it, '
            . 'or make the projection a global one with #[FromStream] without an aggregateType, if it has to handle events without an aggregate.';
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
    private function bootstrap(string $storage, array $projections, ?DbalConnectionFactory $connection = null, array $extensionObjects = []): FlowTestSupport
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
            public function fromReturned(ParcelReturned $event): array
            {
                return ['parcelId' => $event->parcelId, 'city' => $event->city];
            }

            #[Converter]
            public function toReturned(array $event): ParcelReturned
            {
                return new ParcelReturned($event['parcelId'], $event['city']);
            }

            #[Converter]
            public function fromMovedAbroad(ParcelMovedAbroad $event): array
            {
                return ['parcelId' => $event->parcelId, 'city' => $event->city];
            }

            #[Converter]
            public function toMovedAbroad(array $event): ParcelMovedAbroad
            {
                return new ParcelMovedAbroad($event['parcelId'], $event['city']);
            }

            #[Converter]
            public function fromMovedUnknown(ParcelMovedUnknownToTheApplication $event): array
            {
                return ['parcelId' => $event->parcelId, 'city' => $event->city];
            }

            #[Converter]
            public function toMovedUnknown(array $event): ParcelMovedUnknownToTheApplication
            {
                return new ParcelMovedUnknownToTheApplication($event['parcelId'], $event['city']);
            }

            #[Converter]
            public function fromHired(CourierHired $event): array
            {
                return ['courierId' => $event->courierId];
            }

            #[Converter]
            public function toHired(array $event): CourierHired
            {
                return new CourierHired($event['courierId']);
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
            classesToResolve: [Parcel::class, Courier::class, ParcelReturned::class],
            containerOrAvailableServices: [
                ...$projections,
                $converter,
                ...($storage === 'in-memory' ? [] : [DbalConnectionFactory::class => $connection ?? ($storage === 'sqlite' ? $this->sqliteConnection() : self::getConnectionFactory())]),
            ],
            extensionObjects: $extensionObjects,
            enabledModules: [
                ModulePackageList::EVENT_SOURCING_PACKAGE,
                ...($storage === 'in-memory' ? [] : [ModulePackageList::DBAL_PACKAGE]),
            ],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }

    private function streamSourceOfTheApplication(): StreamSource
    {
        return new #[ApplicationStreamSource] class () implements StreamSource {
            public array $partitionKeys = [];

            public function canHandle(string $projectionName): bool
            {
                return $projectionName === 'parcels_by_id';
            }

            public function load(string $projectionName, ?string $lastPosition, int $count, ?string $partitionKey = null): StreamPage
            {
                $this->partitionKeys[] = $partitionKey;

                return $lastPosition === 'read'
                    ? new StreamPage([], $lastPosition)
                    : new StreamPage([Event::create(new ParcelWeighed('read by the application', 7))], 'read');
            }
        };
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
final class ParcelWeighed implements TrackedEvent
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
final class ParcelInsured extends StoredParcelEvent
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

    #[Apply]
    public function whenParcelMovedAbroad(ParcelMovedAbroad $event): void
    {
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

/**
 * licence Apache-2.0
 * @internal
 */
interface ParcelEvent
{
}

/**
 * licence Apache-2.0
 * @internal
 */
interface TrackedEvent
{
}

/**
 * licence Apache-2.0
 * @internal
 */
interface InsuredEvent
{
}

/**
 * licence Apache-2.0
 * @internal
 */
#[NamedEvent(ParcelReturned::NAME)]
final class ParcelReturned extends ParcelMoved implements ParcelEvent, TrackedEvent, InsuredEvent
{
    public const NAME = 'parcel.returned';
}

/**
 * licence Apache-2.0
 * @internal
 */
abstract class StoredParcelEvent
{
}

/**
 * licence Apache-2.0
 * @internal
 */
final class ParcelMovedAbroad extends ParcelMoved
{
}

/**
 * licence Apache-2.0
 * @internal
 */
final class ParcelMovedUnknownToTheApplication extends ParcelMoved
{
}
