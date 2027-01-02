<?php

declare(strict_types=1);

namespace Ecotone\EventSourcing\Test\Flow;

use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\EventSourcing\DynamicConsistencyBoundaryConfiguration;
use Ecotone\Api\EventSourcing\EmitToStream;
use Ecotone\Api\EventSourcing\EventStreamEmitter;
use Ecotone\Api\EventSourcing\StreamConfiguration;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Projecting\FromStream;
use Ecotone\Api\Projecting\FromTaggedStream;
use Ecotone\Api\Projecting\Partitioned;
use Ecotone\Api\Projecting\Projection;
use Ecotone\Api\Projecting\ProjectionBackfill;
use Ecotone\Api\Tracing\SpanKind;
use Ecotone\Lite\Test\Configuration\EventStoreKeptInMemory;
use Ecotone\Test\Flow\ExpectedSpan;
use Ecotone\Test\Flow\Fixture\FlowCourseDefined;
use Ecotone\Test\Flow\Fixture\FlowStudentEnrolled;
use Ecotone\Test\Flow\FlowScenario;
use Ecotone\Test\Flow\FlowStage;

/**
 * licence Apache-2.0
 */
final class EmittedTagBackfillScenario
{
    public static function create(FlowStage $processTwoTagBatches): FlowScenario
    {
        $publisher = new #[Projection('publish_courses'), FromStream('ecotone_event_stream'), EmitToStream('published_courses')] class () {
            #[EventHandler(endpointId: 'publisher.defined')]
            public function publish(FlowStudentEnrolled $event, EventStreamEmitter $emitter): void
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
            classesToResolve: [$publisher::class, $reader::class, FlowStudentEnrolled::class, FlowCourseDefined::class],
            services: [$publisher, $reader],
            extensionObjects: [StreamConfiguration::create('published_courses')->withConnection('catalogue'), new EventStoreKeptInMemory(), SimpleMessageChannelBuilder::createQueueChannel('backfill'), DynamicConsistencyBoundaryConfiguration::createWithDefaults()],
            stages: [
                FlowStage::when(function (FlowTestSupport $ecotone): void {
                    $ecotone->withEvents([new FlowCourseDefined('course-1', 5), new FlowStudentEnrolled('course-1', 'alice')]);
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
                $processTwoTagBatches,
            ],
            enabledModules: [ModulePackageList::DBAL_PACKAGE, ModulePackageList::EVENT_SOURCING_PACKAGE],
        );
    }
}
