<?php

declare(strict_types=1);

namespace Test\Ecotone\EventSourcing\Integration\Tagging;

use Ecotone\Api\Attribute\Apply;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Converter;
use Ecotone\Api\Attribute\DecisionModel;
use Ecotone\Api\Attribute\EventTag;
use Ecotone\Api\Dbal\ExtensionObject\DbalConfiguration;
use Ecotone\Api\EventSourcing\DynamicConsistencyBoundaryConfiguration;
use Ecotone\Api\EventSourcing\EventSourcingConfiguration;
use Ecotone\Api\EventSourcing\Stream;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Test\LicenceTesting;
use Test\Ecotone\EventSourcing\EventSourcingMessagingTestCase;

/**
 * licence Apache-2.0
 * @internal
 */
final class StreamDeclaredOnHandlerMethodDbalTest extends EventSourcingMessagingTestCase
{
    public function test_a_stream_declared_only_on_a_handler_method_gets_its_own_table_from_the_database_setup(): void
    {
        $handler = new class () {
            #[Stream('courses_of_handler_method')]
            #[CommandHandler]
            public function define(DefineCourseForStreamOnHandlerMethodTest $command, CourseForStreamOnHandlerMethodTest $course): array
            {
                return [new CourseDefinedForStreamOnHandlerMethodTest($command->courseId)];
            }
        };
        $converter = new class () {
            #[Converter]
            public function from(CourseDefinedForStreamOnHandlerMethodTest $event): array
            {
                return ['courseId' => $event->courseId];
            }

            #[Converter]
            public function to(array $event): CourseDefinedForStreamOnHandlerMethodTest
            {
                return new CourseDefinedForStreamOnHandlerMethodTest($event['courseId']);
            }
        };

        $ecotone = $this->bootstrapFlowTesting(
            classesToResolve: [$handler::class, $converter::class, CourseForStreamOnHandlerMethodTest::class, CourseDefinedForStreamOnHandlerMethodTest::class],
            containerOrAvailableServices: [self::getConnectionFactory(), $handler, $converter],
            extensionObjects: [
                DbalConfiguration::createWithDefaults(),
                EventSourcingConfiguration::createWithDefaults(),
                DynamicConsistencyBoundaryConfiguration::createWithDefaults(),
            ],
            enabledModules: [ModulePackageList::DBAL_PACKAGE, ModulePackageList::EVENT_SOURCING_PACKAGE],
            pathToRootCatalog: __DIR__ . '/../../',
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
        $ecotone->setupDatabaseTables();

        $ecotone->sendCommand(new DefineCourseForStreamOnHandlerMethodTest('course-1'));

        self::assertEquals(
            [new CourseDefinedForStreamOnHandlerMethodTest('course-1')],
            array_map(static fn ($event) => $event->getPayload(), $ecotone->getEventStreamEvents('courses_of_handler_method')),
        );
        self::assertSame([], $ecotone->getEventStreamEvents('ecotone_event_stream'));
    }
}

final readonly class DefineCourseForStreamOnHandlerMethodTest
{
    public function __construct(public string $courseId)
    {
    }
}

final readonly class CourseDefinedForStreamOnHandlerMethodTest
{
    public function __construct(#[EventTag('course')] public string $courseId)
    {
    }
}

#[DecisionModel]
final class CourseForStreamOnHandlerMethodTest
{
    public bool $defined = false;

    #[Apply]
    public function defined(CourseDefinedForStreamOnHandlerMethodTest $event): void
    {
        $this->defined = true;
    }
}
