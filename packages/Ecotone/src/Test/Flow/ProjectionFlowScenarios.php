<?php

declare(strict_types=1);

namespace Ecotone\Test\Flow;

use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\Polling;
use Ecotone\Api\EventSourcing\DynamicConsistencyBoundaryConfiguration;
use Ecotone\Api\EventSourcing\EmitToStream;
use Ecotone\Api\EventSourcing\Event;
use Ecotone\Api\EventSourcing\EventStreamEmitter;
use Ecotone\Api\EventSourcing\StreamConfiguration;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Api\Projecting\FromStream;
use Ecotone\Api\Projecting\FromTaggedStream;
use Ecotone\Api\Projecting\Partitioned;
use Ecotone\Api\Projecting\Projection;
use Ecotone\Api\Projecting\ProjectionBackfill;
use Ecotone\Api\Projecting\ProjectionRebuild;
use Ecotone\Api\Tracing\SpanAttribute;
use Ecotone\Api\Tracing\SpanKind;
use Ecotone\Lite\Test\Configuration\EventStoreKeptInMemory;
use Ecotone\Projecting\ProjectionOperationEndpoint;
use Ecotone\Test\Flow\Fixture\FlowCourseDefined;

/**
 * licence Apache-2.0
 */
final class ProjectionFlowScenarios
{
    /**
     * @return list<FlowScenario>
     */
    public static function all(): array
    {
        return [
            self::eventDrivenProjection(),
            self::asynchronousProjection(),
            self::pollingProjectionReadingItsStream(),
            self::projectionHandlingOneEventInTwoHandlers(),
            self::partitionedProjectionTriggeredForOnePartition(),
            self::projectionOperation('projection triggered', ProjectionOperationEndpoint::TRIGGER, fn (FlowTestSupport $ecotone) => $ecotone->triggerProjection('orders')),
            self::projectionOperation('projection reset replays its stream', ProjectionOperationEndpoint::RESET, fn (FlowTestSupport $ecotone) => $ecotone->resetProjection('orders')),
            self::projectionOperation('projection backfilled from the console', ProjectionOperationEndpoint::BACKFILL, fn (FlowTestSupport $ecotone) => $ecotone->runConsoleCommand('ecotone:projection:backfill', ['name' => 'orders'])),
            self::projectionOperation('projection rebuilt from the console', ProjectionOperationEndpoint::REBUILD, fn (FlowTestSupport $ecotone) => $ecotone->runConsoleCommand('ecotone:projection:rebuild', ['name' => 'orders'])),
            self::projectionBackfilledAsynchronously(),
            self::projectionRebuiltAsynchronously(),
            self::tagPartitionedProjectionBackfilledAsynchronouslyInTwoBatches(),
            ...(class_exists(StreamConfiguration::class) ? [self::emittedTagsOnAnotherConnection(StreamConfiguration::create('published_courses')->withConnection('catalogue'))] : []),
            self::projectionInitializedAndDeleted(),
        ];
    }

    private static function projectionOperation(string $name, string $operation, callable $action): FlowScenario
    {
        $projection = new #[Projection('orders'), FromStream('orders_stream')] class () {
            #[EventHandler('order.placed')]
            public function whenPlaced(array $event): void
            {
            }
        };

        return new FlowScenario($name, [$projection::class], [$projection], [], [
            FlowStage::when(function (FlowTestSupport $ecotone) use ($action): void {
                $ecotone->withEventStream('orders_stream', [Event::createWithType('order.placed', ['orderId' => '1'])]);
                $action($ecotone);
            })
                ->expect(
                    ExpectedSpan::named($operation . ' orders')->asRoot()->ofKind(SpanKind::Server)->withAttributes([SpanAttribute::PROJECTION_NAME => 'orders', SpanAttribute::PROJECTION_OPERATION => $operation])->containing(
                        self::projectionHandled($operation),
                    ),
                )
                ->withNoOtherSpans(),
        ]);
    }

    private static function projectionBackfilledAsynchronously(): FlowScenario
    {
        $projection = new #[Projection('orders'), FromStream('orders_stream'), ProjectionBackfill(asyncChannelName: 'backfill')] class () {
            #[EventHandler('order.placed')]
            public function whenPlaced(array $event): void
            {
            }
        };

        return self::projectionReplayedAsynchronously('projection backfilled asynchronously', ProjectionOperationEndpoint::BACKFILL, $projection);
    }

    private static function projectionRebuiltAsynchronously(): FlowScenario
    {
        $projection = new #[Projection('orders'), FromStream('orders_stream'), ProjectionRebuild(asyncChannelName: 'rebuild')] class () {
            #[EventHandler('order.placed')]
            public function whenPlaced(array $event): void
            {
            }
        };

        return self::projectionReplayedAsynchronously('projection rebuilt asynchronously', ProjectionOperationEndpoint::REBUILD, $projection);
    }

    private static function tagPartitionedProjectionBackfilledAsynchronouslyInTwoBatches(): FlowScenario
    {
        $projection = new #[Projection('course_seats'), FromTaggedStream('course', connection: 'event store'), Partitioned, ProjectionBackfill(backfillPartitionBatchSize: 1, asyncChannelName: 'backfill')] class () {
            #[EventHandler(endpointId: 'course_seats.defined')]
            public function whenDefined(FlowCourseDefined $event): void
            {
            }
        };

        return new FlowScenario(
            name: 'tag-partitioned projection backfilled asynchronously in two batches',
            classesToResolve: [$projection::class, FlowCourseDefined::class],
            services: [$projection],
            extensionObjects: [SimpleMessageChannelBuilder::createQueueChannel('backfill'), DynamicConsistencyBoundaryConfiguration::createWithDefaults()],
            stages: [
                FlowStage::when(function (FlowTestSupport $ecotone): void {
                    $ecotone->withEvents([new FlowCourseDefined('course-1', 5), new FlowCourseDefined('course-2', 5)]);
                    $ecotone->runConsoleCommand('ecotone:projection:backfill', ['name' => 'course_seats']);
                })->leavingWorkPending()
                    ->expect(
                        ExpectedSpan::named('backfill course_seats')->asRoot()->ofKind(SpanKind::Server)->containing(
                            ExpectedSpan::named('send backfill')->ofKind(SpanKind::Producer),
                            ExpectedSpan::named('send backfill')->ofKind(SpanKind::Producer),
                        ),
                    )
                    ->expectNoSpanNamed('process class@anonymous::whenDefined')
                    ->withNoOtherSpans(),
                self::processTwoTagBatches(),
            ],
        );
    }

    private static function processTwoTagBatches(): FlowStage
    {
        $batchHandledAndReported = fn (): array => [
            ExpectedSpan::named('process partition batch course_seats')->ofKind(SpanKind::Internal)->withAttributes([SpanAttribute::PROJECTION_NAME => 'course_seats'])->containing(
                ExpectedSpan::named('process class@anonymous::whenDefined'),
            ),
            ExpectedSpan::named('send backfill')->ofKind(SpanKind::Producer)->containing(
                ExpectedSpan::named('receive backfill')->ofKind(SpanKind::Consumer),
            ),
        ];

        return FlowStage::when(fn (FlowTestSupport $ecotone) => $ecotone->run('backfill', ExecutionPollingMetadata::createWithFinishWhenNoMessages()))
            ->expect(
                ExpectedSpan::named('receive backfill')->ofKind(SpanKind::Consumer)->containing(...$batchHandledAndReported()),
                ExpectedSpan::named('receive backfill')->ofKind(SpanKind::Consumer)->containing(...$batchHandledAndReported()),
            )
            ->withNoOtherSpans();
    }

    private static function emittedTagsOnAnotherConnection(StreamConfiguration $stream): FlowScenario
    {
        $publisher = new #[Projection('publish_courses'), FromStream('ecotone_event_stream'), EmitToStream('published_courses')] class () {
            #[EventHandler(endpointId: 'publisher.defined')]
            public function publish(Fixture\FlowStudentEnrolled $event, EventStreamEmitter $emitter): void
            {
                $courses = [new FlowCourseDefined($event->courseId, 10), new FlowCourseDefined('course-2', 20)];
                $emitter->emit($courses);
            }
        };
        $liveDelivery = fn () => ExpectedSpan::named('route course_seats')->containing(
            ExpectedSpan::named('process course_seats')->containing(ExpectedSpan::named('process class@anonymous::whenDefined')),
        );
        $reader = new #[Projection('course_seats'), FromTaggedStream('course', connection: 'catalogue'), Partitioned, ProjectionBackfill(backfillPartitionBatchSize: 1, asyncChannelName: 'backfill')] class () {
            #[EventHandler(endpointId: 'course_seats.defined')]
            public function whenDefined(FlowCourseDefined $event): void
            {
            }
        };

        return new FlowScenario(
            name: 'emitted tags backfilled on a named connection',
            classesToResolve: [$publisher::class, $reader::class, Fixture\FlowStudentEnrolled::class, FlowCourseDefined::class],
            services: [$publisher, $reader],
            extensionObjects: [$stream, new EventStoreKeptInMemory(), SimpleMessageChannelBuilder::createQueueChannel('backfill'), DynamicConsistencyBoundaryConfiguration::createWithDefaults()],
            stages: [
                FlowStage::when(function (FlowTestSupport $ecotone): void {
                    $ecotone->withEvents([new FlowCourseDefined('course-1', 5), new Fixture\FlowStudentEnrolled('course-1', 'alice')]);
                    $ecotone->triggerProjection('publish_courses');
                })->expect(ExpectedSpan::named('trigger publish_courses')->containing(ExpectedSpan::named('process class@anonymous::publish')->containing(
                    $liveDelivery(),
                    $liveDelivery(),
                ))),
                FlowStage::when(function (FlowTestSupport $ecotone): void {
                    $ecotone->deleteProjection('course_seats');
                    $ecotone->initializeProjection('course_seats');
                    $ecotone->runConsoleCommand('ecotone:projection:backfill', ['name' => 'course_seats']);
                })->leavingWorkPending()
                    ->expect(ExpectedSpan::named('delete course_seats'), ExpectedSpan::named('initialize course_seats'))
                    ->expect(ExpectedSpan::named('backfill course_seats')->asRoot()->ofKind(SpanKind::Server)->containing(
                        ExpectedSpan::named('send backfill')->ofKind(SpanKind::Producer),
                        ExpectedSpan::named('send backfill')->ofKind(SpanKind::Producer),
                    ))->withNoOtherSpans(),
                self::processTwoTagBatches(),
            ],
            enabledModules: [ModulePackageList::DBAL_PACKAGE, ModulePackageList::EVENT_SOURCING_PACKAGE],
        );
    }

    private static function projectionReplayedAsynchronously(string $name, string $operation, object $projection): FlowScenario
    {
        return new FlowScenario($name, [$projection::class], [$projection], [SimpleMessageChannelBuilder::createQueueChannel($operation)], [
            FlowStage::when(function (FlowTestSupport $ecotone) use ($operation): void {
                $ecotone->withEventStream('orders_stream', [Event::createWithType('order.placed', ['orderId' => '1'])]);
                $ecotone->runConsoleCommand('ecotone:projection:' . $operation, ['name' => 'orders']);
            })->leavingWorkPending()
                ->expect(
                    ExpectedSpan::named($operation . ' orders')->asRoot()->ofKind(SpanKind::Server)->containing(
                        ExpectedSpan::named('send ' . $operation)->ofKind(SpanKind::Producer),
                    ),
                )
                ->expectNoSpanNamed('process class@anonymous::whenPlaced')
                ->withNoOtherSpans(),
            FlowStage::when(fn (FlowTestSupport $ecotone) => $ecotone->run($operation, ExecutionPollingMetadata::createWithFinishWhenNoMessages()))
                ->expect(
                    ExpectedSpan::named('receive ' . $operation)->ofKind(SpanKind::Consumer)->containing(
                        self::projectionHandled($operation),
                        ExpectedSpan::named('send ' . $operation)->ofKind(SpanKind::Producer)->containing(
                            ExpectedSpan::named('receive ' . $operation)->ofKind(SpanKind::Consumer),
                        ),
                    ),
                )
                ->withNoOtherSpans(),
        ]);
    }

    private static function projectionHandled(string $operation): ExpectedSpan
    {
        $handled = ExpectedSpan::named('process class@anonymous::whenPlaced');
        if (! in_array($operation, [ProjectionOperationEndpoint::BACKFILL, ProjectionOperationEndpoint::REBUILD], true)) {
            return $handled;
        }

        return ExpectedSpan::named('process partition batch orders')->ofKind(SpanKind::Internal)->withAttributes([SpanAttribute::PROJECTION_NAME => 'orders'])->containing($handled);
    }

    private static function projectionInitializedAndDeleted(): FlowScenario
    {
        $projection = new #[Projection('orders'), FromStream('orders_stream')] class () {
            #[EventHandler('order.placed')]
            public function whenPlaced(array $event): void
            {
            }
        };

        return new FlowScenario('projection initialized, then deleted', [$projection::class], [$projection], [], [
            FlowStage::when(fn (FlowTestSupport $ecotone) => $ecotone->initializeProjection('orders'))
                ->expect(ExpectedSpan::named('initialize orders')->asRoot()->ofKind(SpanKind::Server)->withAttributes([SpanAttribute::PROJECTION_OPERATION => ProjectionOperationEndpoint::INITIALIZE]))
                ->withNoOtherSpans(),
            FlowStage::when(fn (FlowTestSupport $ecotone) => $ecotone->deleteProjection('orders'))
                ->expect(ExpectedSpan::named('delete orders')->asRoot()->ofKind(SpanKind::Server)->withAttributes([SpanAttribute::PROJECTION_OPERATION => ProjectionOperationEndpoint::DELETE]))
                ->withNoOtherSpans(),
        ]);
    }

    private static function eventDrivenProjection(): FlowScenario
    {
        $projection = new #[Projection('orders'), FromStream('orders_stream')] class () {
            #[EventHandler('order.placed')]
            public function whenPlaced(array $event): void
            {
            }
        };

        return new FlowScenario('event-driven projection', [$projection::class], [$projection], [], [
            FlowStage::when(function (FlowTestSupport $ecotone, array $metadata): void {
                $ecotone->withEventStream('orders_stream', [Event::createWithType('order.placed', ['orderId' => '1'])]);
                $ecotone->publishEventWithRouting('order.placed', [], metadata: $metadata);
            })
                ->expect(
                    ExpectedSpan::named('send event')->withAttributes([SpanAttribute::MESSAGING_DESTINATION_NAME => 'order.placed'])->containing(
                        ExpectedSpan::named('route orders')->ofKind(SpanKind::Producer)->withAttributes([SpanAttribute::PROJECTION_NAME => 'orders'])->containing(
                            ExpectedSpan::named('process orders')->ofKind(SpanKind::Consumer)->withAttributes([SpanAttribute::PROJECTION_NAME => 'orders']),
                        ),
                    ),
                ),
        ]);
    }

    private static function asynchronousProjection(): FlowScenario
    {
        $projection = new #[Projection('orders'), FromStream('orders_stream'), Asynchronous('projections')] class () {
            #[EventHandler('order.placed')]
            public function whenPlaced(array $event): void
            {
            }
        };

        return new FlowScenario('asynchronous projection', [$projection::class], [$projection], [SimpleMessageChannelBuilder::createQueueChannel('projections')], [
            FlowStage::when(function (FlowTestSupport $ecotone, array $metadata): void {
                $ecotone->withEventStream('orders_stream', [Event::createWithType('order.placed', ['orderId' => '1'])]);
                $ecotone->publishEventWithRouting('order.placed', [], metadata: $metadata);
            })->leavingWorkPending()
                ->expect(
                    ExpectedSpan::named('send event')->containing(
                        ExpectedSpan::named('route orders')->ofKind(SpanKind::Producer)->containing(
                            ExpectedSpan::named('send projections')->ofKind(SpanKind::Producer),
                        ),
                    ),
                )
                ->expectNoSpanNamed('process orders'),
            FlowStage::when(fn (FlowTestSupport $ecotone) => $ecotone->run('projections', ExecutionPollingMetadata::createWithFinishWhenNoMessages()))
                ->expect(
                    ExpectedSpan::named('receive projections')->ofKind(SpanKind::Consumer)->containing(
                        ExpectedSpan::named('process orders')->ofKind(SpanKind::Consumer)->withAttributes([SpanAttribute::PROJECTION_NAME => 'orders']),
                    ),
                ),
        ]);
    }

    private static function pollingProjectionReadingItsStream(): FlowScenario
    {
        $projection = new #[Projection('order_board'), Polling('order_board_poller'), FromStream('board_stream')] class () {
            #[EventHandler('order.placed', endpointId: 'order_board.placed')]
            public function whenPlaced(array $event): void
            {
            }
        };

        return new FlowScenario('polling projection reading its stream', [$projection::class], [$projection], [], [
            FlowStage::when(function (FlowTestSupport $ecotone): void {
                $ecotone->withEventStream('board_stream', [Event::createWithType('order.placed', ['orderId' => '1'])]);
                $ecotone->run('order_board_poller', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
            })
                ->expect(
                    ExpectedSpan::named('poll order_board_poller')->asRoot()->ofKind(SpanKind::Consumer)->containing(
                        ExpectedSpan::named('process order_board')->ofKind(SpanKind::Consumer)->withAttributes([SpanAttribute::PROJECTION_NAME => 'order_board'])->containing(
                            ExpectedSpan::named('process class@anonymous::whenPlaced')->withAttributes([SpanAttribute::ENDPOINT_ID => 'order_board.placed']),
                        ),
                    ),
                )
                ->withNoOtherSpans(),
        ]);
    }

    private static function projectionHandlingOneEventInTwoHandlers(): FlowScenario
    {
        $projection = new #[Projection('course_board'), Polling('course_board_poller'), FromStream('courses_stream')] class () {
            #[EventHandler(endpointId: 'course_board.any')]
            public function whenAnything(object $event): void
            {
            }

            #[EventHandler(endpointId: 'course_board.defined')]
            public function whenDefined(FlowCourseDefined $event): void
            {
            }
        };

        return new FlowScenario(name: 'projection handling one event in two handlers', classesToResolve: [$projection::class], services: [$projection], extensionObjects: [], stages: [
            FlowStage::when(function (FlowTestSupport $ecotone): void {
                $ecotone->withEventStream('courses_stream', [Event::create(new FlowCourseDefined(courseId: '1', capacity: 10))]);
                $ecotone->run('course_board_poller', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
            })
                ->expect(
                    ExpectedSpan::named('poll course_board_poller')->asRoot()->ofKind(SpanKind::Consumer)->containing(
                        ExpectedSpan::named('process course_board')->ofKind(SpanKind::Consumer)->withAttributes([SpanAttribute::PROJECTION_NAME => 'course_board'])->containing(
                            ExpectedSpan::named('process class@anonymous::whenDefined')->withAttributes([SpanAttribute::ENDPOINT_ID => 'course_board.defined']),
                            ExpectedSpan::named('process class@anonymous::whenAnything')->withAttributes([SpanAttribute::ENDPOINT_ID => 'course_board.any']),
                        ),
                    ),
                )
                ->withNoOtherSpans(),
        ]);
    }

    private static function partitionedProjectionTriggeredForOnePartition(): FlowScenario
    {
        $projection = new #[Projection('tenant_orders'), FromStream('tenant_stream'), Partitioned('tenantId')] class () {
            #[EventHandler('order.placed', endpointId: 'tenant_orders.placed')]
            public function whenPlaced(array $event): void
            {
            }
        };

        return new FlowScenario('partitioned projection triggered for one partition', [$projection::class], [$projection], [], [
            FlowStage::when(function (FlowTestSupport $ecotone, array $metadata): void {
                $ecotone->withEventStream('tenant_stream', [
                    Event::createWithType('order.placed', [], [MessageHeaders::EVENT_AGGREGATE_ID => 'order-1', 'tenantId' => 'tenant-1']),
                ]);
                $ecotone->publishEventWithRouting('order.placed', [], metadata: [...$metadata, MessageHeaders::EVENT_AGGREGATE_ID => 'order-1', 'tenantId' => 'tenant-1']);
            })
                ->expect(
                    ExpectedSpan::named('send event')->containing(
                        ExpectedSpan::named('route tenant_orders')->ofKind(SpanKind::Producer)->containing(
                            ExpectedSpan::named('process tenant_orders')->ofKind(SpanKind::Consumer)->containing(
                                ExpectedSpan::named('process class@anonymous::whenPlaced')->withAttributes([SpanAttribute::ENDPOINT_ID => 'tenant_orders.placed']),
                            ),
                        ),
                    ),
                )
                ->withNoOtherSpans(),
        ]);
    }
}
