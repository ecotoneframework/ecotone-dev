<?php

/*
 * licence Apache-2.0
 */
declare(strict_types=1);

namespace Ecotone\Projecting\Config;

use Ecotone\AnnotationFinder\AnnotationFinder;
use Ecotone\Api\Attribute\Apply;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\EventSourcingAggregate;
use Ecotone\Api\Attribute\ModuleAnnotation;
use Ecotone\Api\Attribute\NamedEvent;
use Ecotone\Api\ErrorCode\ProjectingErrorCode;
use Ecotone\Api\EventSourcing\EventStore;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Api\Projecting\EventStreamingChannelAdapter;
use Ecotone\Api\Projecting\FromAggregateStream;
use Ecotone\Api\Projecting\FromStream;
use Ecotone\Api\Projecting\FromTaggedStream;
use Ecotone\Api\Projecting\Projection;
use Ecotone\Api\Projecting\Streaming;
use Ecotone\EventSourcing\Tagging\TagConnections;
use Ecotone\Messaging\Config\Annotation\AnnotationModule;
use Ecotone\Messaging\Config\Configuration;
use Ecotone\Messaging\Config\ConfigurationException;
use Ecotone\Messaging\Config\Container\Definition;
use Ecotone\Messaging\Config\Container\Reference;
use Ecotone\Messaging\Config\ModuleReferenceSearchService;
use Ecotone\Messaging\Handler\InterfaceToCallRegistry;
use Ecotone\Messaging\Handler\Type;
use Ecotone\Modelling\AggregateFlow\SaveAggregate\AggregateResolver\AggregateDefinitionResolver;
use Ecotone\Modelling\Config\Routing\BusRoutingMapBuilder;
use Ecotone\Projecting\StreamFilter;
use Ecotone\Projecting\StreamFilterRegistry;
use Ecotone\Projecting\StreamSourceReference;
use Ecotone\Projecting\TaggedStream\TaggedStreamProjectionGuard;
use Ecotone\Projecting\TaggedStream\TagStreamSource;

#[ModuleAnnotation]
final class StreamFilterRegistryModule implements AnnotationModule
{
    /** @param array<string, StreamFilter[]> $streamFilters */
    public function __construct(private array $streamFilters)
    {
    }

    public static function create(AnnotationFinder $annotationRegistrationService, InterfaceToCallRegistry $interfaceToCallRegistry): static
    {
        return new self(self::collectStreamFilters($annotationRegistrationService, $interfaceToCallRegistry));
    }

    /**
     * @return array<string, StreamFilter[]> Map of projection name to stream filters
     */
    public static function collectStreamFilters(AnnotationFinder $annotationFinder, ?InterfaceToCallRegistry $interfaceToCallRegistry = null): array
    {
        $namedEvents = self::namedEventsOf($annotationFinder);
        $eventClassesByName = array_flip($namedEvents);
        $projectionEventNames = $interfaceToCallRegistry !== null
            ? self::collectProjectionEventNames($annotationFinder, $interfaceToCallRegistry, $namedEvents)
            : [];

        $streamFilters = [];

        foreach ($annotationFinder->findAnnotatedClasses(Projection::class) as $classname) {
            $projectionAttribute = $annotationFinder->getAttributeForClass($classname, Projection::class);
            $projectionName = $projectionAttribute->name;
            $eventNames = $projectionEventNames[$projectionName] ?? [];

            foreach ($annotationFinder->getAnnotationsForClass($classname, FromStream::class) as $streamAttribute) {
                self::assertIsNotAggregateClass($annotationFinder, $streamAttribute->stream, $projectionName, $classname);
                $streamFilters[$projectionName][] = new StreamFilter(
                    $streamAttribute->stream,
                    $streamAttribute->aggregateType,
                    $eventNames,
                );
            }

            foreach ($annotationFinder->getAnnotationsForClass($classname, FromAggregateStream::class) as $aggregateStreamAttribute) {
                $streamFilters[$projectionName][] = self::resolveFromAggregateStream($annotationFinder, $aggregateStreamAttribute, $projectionName, $eventNames);
            }

            foreach ($annotationFinder->getAnnotationsForClass($classname, FromTaggedStream::class) as $taggedStreamAttribute) {
                $streamFilters[$projectionName][] = new StreamFilter(
                    streamName: '',
                    aggregateType: null,
                    eventNames: array_values(array_unique(array_map(static fn (string $eventName): string => $eventClassesByName[$eventName] ?? $eventName, $eventNames))),
                    tag: $taggedStreamAttribute->tag,
                    connection: $taggedStreamAttribute->connection,
                );
            }

            $isStreamingProjection = $annotationFinder->findAttributeForClass($classname, Streaming::class) !== null;
            if (! $isStreamingProjection && (! isset($streamFilters[$projectionName]) || $streamFilters[$projectionName] === [])) {
                throw ConfigurationException::create(
                    "Projection '{$projectionName}' must have at least one #[FromStream], #[FromAggregateStream] or #[FromTaggedStream] attribute defined on class {$classname}.",
                    ProjectingErrorCode::ProjectionWithoutStreamSource
                );
            }
        }

        return $streamFilters;
    }

    /**
     * @param array<class-string, string> $namedEvents
     * @return string[]
     */
    private static function storedNamesOf(string $eventType, array $namedEvents): array
    {
        $classesCarryingTheName = array_keys(array: $namedEvents, filter_value: $eventType, strict: true);

        return [$namedEvents[$eventType] ?? $eventType, $eventType, ...$classesCarryingTheName];
    }

    /**
     * @return array<class-string, string>
     */
    private static function namedEventsOf(AnnotationFinder $annotationFinder): array
    {
        $namedEvents = [];
        foreach ($annotationFinder->findAnnotatedClasses(NamedEvent::class) as $className) {
            $namedEvents[$className] = $annotationFinder->getAttributeForClass($className, NamedEvent::class)->getName();
        }

        return $namedEvents;
    }

    /**
     * @param array<class-string, string> $namedEvents
     * @return array<string, array<string>> Map of projection name to event names (empty array means no filtering)
     */
    public static function collectProjectionEventNames(
        AnnotationFinder $annotationFinder,
        InterfaceToCallRegistry $interfaceToCallRegistry,
        array $namedEvents,
    ): array {
        $projectionEventNames = [];
        $disabledFiltering = [];
        $routingMapBuilder = new BusRoutingMapBuilder();
        $knownClasses = self::classesKnownToApplication($annotationFinder, $interfaceToCallRegistry);

        foreach ($annotationFinder->findCombined(Projection::class, EventHandler::class) as $projectionEventHandler) {
            /** @var Projection $projectionAttribute */
            $projectionAttribute = $projectionEventHandler->getAnnotationForClass();
            $projectionName = $projectionAttribute->name;

            if (! isset($projectionEventNames[$projectionName])) {
                $projectionEventNames[$projectionName] = [];
            }

            $routes = $routingMapBuilder->getRoutesFromAnnotatedFinding($projectionEventHandler, $interfaceToCallRegistry);
            self::assertNamesNoWildcard($routes, $projectionName);

            if (isset($disabledFiltering[$projectionName])) {
                continue;
            }

            foreach ($routes as $route) {
                if ($route === '*' || $route === 'object' || self::isInterfaceOrAbstractClass($route, $interfaceToCallRegistry)) {
                    $projectionEventNames[$projectionName] = [];
                    $disabledFiltering[$projectionName] = true;
                    break;
                }

                $subclasses = array_filter($knownClasses, static fn (string $className): bool => is_subclass_of($className, $route));
                foreach ([$route, ...$subclasses] as $eventType) {
                    array_push($projectionEventNames[$projectionName], ...self::storedNamesOf($eventType, $namedEvents));
                }
            }
        }

        foreach ($projectionEventNames as $projectionName => $eventNames) {
            if (! isset($disabledFiltering[$projectionName]) && $eventNames !== []) {
                $projectionEventNames[$projectionName] = array_values(array_unique($eventNames));
            }
        }

        return $projectionEventNames;
    }

    /**
     * @param string[] $routes
     */
    private static function assertNamesNoWildcard(array $routes, string $projectionName): void
    {
        foreach ($routes as $route) {
            if ($route !== '*' && str_contains($route, '*')) {
                throw ConfigurationException::create(
                    "Projection {$projectionName} uses glob pattern '{$route}' which is not allowed. "
                    . 'Type the handler on a union of the events (OrderPlaced|OrderShipped), on an interface or a parent class the events share, or on object to receive every event of the streams the projection declares.',
                    ProjectingErrorCode::GlobPatternInEventHandlerRoute
                );
            }
        }
    }

    /**
     * @return class-string[]
     */
    private static function classesKnownToApplication(AnnotationFinder $annotationFinder, InterfaceToCallRegistry $interfaceToCallRegistry): array
    {
        $handledTypes = [];
        foreach ([...$annotationFinder->findAnnotatedMethods(Apply::class), ...$annotationFinder->findAnnotatedMethods(EventHandler::class)] as $method) {
            $interfaceToCall = $interfaceToCallRegistry->getFor($method->getClassName(), $method->getMethodName());
            if ($interfaceToCall->hasNoParameters()) {
                continue;
            }
            foreach ($interfaceToCall->getFirstParameter()->getTypeDescriptor()->getUnionTypes() as $type) {
                $handledTypes[] = $type->toString();
            }
        }

        return array_filter(array_unique([...$annotationFinder->findAnnotatedClasses('*'), ...$handledTypes]), class_exists(...));
    }

    public static function isInterfaceOrAbstractClass(string $route, InterfaceToCallRegistry $interfaceToCallRegistry): bool
    {
        return interface_exists($route) || (class_exists($route) && $interfaceToCallRegistry->getClassDefinitionFor(Type::object($route))->isAbstract());
    }

    private static function assertIsNotAggregateClass(AnnotationFinder $annotationFinder, string $streamName, string $projectionName, string $projectionClassName): void
    {
        if (! class_exists($streamName)) {
            return;
        }

        if ($annotationFinder->findAttributeForClass($streamName, EventSourcingAggregate::class) === null) {
            return;
        }

        throw ConfigurationException::create(
            "Projection '{$projectionName}' on {$projectionClassName} uses #[FromStream({$streamName}::class)] pointing to an Event Sourcing Aggregate. "
            . "Use #[FromAggregateStream({$streamName}::class)] instead, so events are filtered by aggregate type.",
            ProjectingErrorCode::FromStreamPointingToAggregate
        );
    }

    public static function resolveFromAggregateStream(
        AnnotationFinder $annotationFinder,
        FromAggregateStream $attribute,
        string $projectionName,
        array $eventNames = []
    ): StreamFilter {
        $aggregateClass = $attribute->aggregateClass;

        $eventSourcingAggregateAttribute = $annotationFinder->findAttributeForClass($aggregateClass, EventSourcingAggregate::class);
        if ($eventSourcingAggregateAttribute === null) {
            throw ConfigurationException::create("Class {$aggregateClass} referenced in #[FromAggregateStream] for projection {$projectionName} must be an EventSourcingAggregate.", ProjectingErrorCode::FromAggregateStreamNotAnAggregate);
        }

        $streamName = AggregateDefinitionResolver::resolveStreamNameFromFinder($annotationFinder, $aggregateClass);
        $aggregateType = AggregateDefinitionResolver::resolveAggregateTypeFromFinder($annotationFinder, $aggregateClass);

        return new StreamFilter(streamName: $streamName, aggregateType: $aggregateType, eventNames: $eventNames);
    }

    public function prepare(Configuration $messagingConfiguration, array $extensionObjects, ModuleReferenceSearchService $moduleReferenceSearchService, InterfaceToCallRegistry $interfaceToCallRegistry): void
    {
        TaggedStreamProjectionGuard::assertEveryNamedConnectionHasAStream($this->streamFilters, TagConnections::resolveFrom($extensionObjects));

        $filtersDefinition = [];
        foreach ($this->streamFilters as $projectionName => $filters) {
            $filtersDefinition[$projectionName] = [];
            foreach ($filters as $filter) {
                $filtersDefinition[$projectionName][] = new Definition(StreamFilter::class, [
                    $filter->streamName,
                    $filter->aggregateType,
                    $filter->eventNames,
                    $filter->tag,
                    $filter->connection,
                ]);
            }
        }

        foreach ($extensionObjects as $extensionObject) {
            if ($extensionObject instanceof EventStreamingChannelAdapter) {
                $projectionName = $extensionObject->getProjectionName();
                $filtersDefinition[$projectionName] = [
                    new Definition(StreamFilter::class, [
                        $extensionObject->fromStream,
                        $extensionObject->aggregateType,
                        $extensionObject->eventNames,
                    ]),
                ];
            }
        }

        $messagingConfiguration->registerServiceDefinition(
            StreamFilterRegistry::class,
            new Definition(StreamFilterRegistry::class, [$filtersDefinition])
        );

        $tagPartitionedProjectionNames = self::tagPartitionedProjectionNamesOf($this->streamFilters);
        if ($tagPartitionedProjectionNames !== []) {
            $messagingConfiguration->registerServiceDefinition(
                TagStreamSource::class,
                new Definition(TagStreamSource::class, [
                    new Reference(EventStore::class),
                    new Reference(StreamFilterRegistry::class),
                    $tagPartitionedProjectionNames,
                ])
            );
        }
    }

    /**
     * @return string[]
     */
    public static function tagPartitionedProjectionNames(AnnotationFinder $annotationFinder): array
    {
        return self::tagPartitionedProjectionNamesOf(self::collectStreamFilters($annotationFinder));
    }

    /**
     * @param array<string, StreamFilter[]> $streamFilters
     * @return string[]
     */
    private static function tagPartitionedProjectionNamesOf(array $streamFilters): array
    {
        $names = [];
        foreach ($streamFilters as $projectionName => $filters) {
            foreach ($filters as $filter) {
                if ($filter->tag !== null) {
                    $names[] = $projectionName;
                    break;
                }
            }
        }

        return $names;
    }

    public function getModuleExtensions(ServiceConfiguration $serviceConfiguration, array $serviceExtensions, ?InterfaceToCallRegistry $interfaceToCallRegistry = null): array
    {
        return self::tagPartitionedProjectionNamesOf($this->streamFilters) === [] ? [] : [new StreamSourceReference(TagStreamSource::class)];
    }

    public function getModulePackageName(): string
    {
        return ModulePackageList::CORE_PACKAGE;
    }
}
