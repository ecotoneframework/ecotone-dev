<?php

/*
 * licence Apache-2.0
 */
declare(strict_types=1);

namespace Ecotone\Projecting\Config;

use Ecotone\AnnotationFinder\AnnotatedDefinition;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\ErrorCode\ProjectingErrorCode;
use Ecotone\Api\Messaging\MessageBuilder;
use Ecotone\EventSourcing\Mapping\EventMapper;
use Ecotone\Messaging\Config\ConfigurationException;
use Ecotone\Messaging\Config\Container\Definition;
use Ecotone\Messaging\Config\Container\MessagingContainerBuilder;
use Ecotone\Messaging\Config\Container\Reference;
use Ecotone\Messaging\Config\LicenceDecider;
use Ecotone\Messaging\Config\PriorityBasedOnType;
use Ecotone\Messaging\Conversion\ConversionService;
use Ecotone\Messaging\Gateway\MessagingEntrypointService;
use Ecotone\Messaging\Handler\ChannelResolver;
use Ecotone\Messaging\Handler\InterfaceToCall;
use Ecotone\Messaging\Handler\InterfaceToCallRegistry;
use Ecotone\Messaging\Handler\Router\RouteToChannelResolver;
use Ecotone\Messaging\Handler\Type;
use Ecotone\Modelling\Config\Routing\BusRoutingKeyResolver;
use Ecotone\Modelling\Config\Routing\BusRoutingMapBuilder;
use Ecotone\Modelling\MessageHandling\MetadataPropagator\MessageHeadersPropagatorInterceptor;
use Ecotone\Projecting\EcotoneProjectorExecutor;
use Ecotone\Projecting\EnterpriseProjectionNameHeader;
use Ecotone\Projecting\OpenCoreProjectionNameHeader;
use Ecotone\Projecting\ProjectingHeaders;
use Ecotone\Projecting\ProjectionHandlersRouter;
use Ecotone\Projecting\ProjectionHandlersSelector;
use Ecotone\Projecting\ProjectionNameHeader;
use Ecotone\Projecting\ProjectionOperationEndpoint;

class EcotoneProjectionExecutorBuilder implements ProjectionExecutorBuilder
{
    private const DEFAULT_EVENT_LOADING_BATCH_SIZE = 1_000;
    private const DEFAULT_BACKFILL_PARTITION_BATCH_SIZE = 100;
    private const DEFAULT_REBUILD_PARTITION_BATCH_SIZE = 100;

    /**
     * @param AnnotatedDefinition[] $projectionEventHandlers
     */
    public function __construct(
        private string  $projectionName,
        private ?string $partitionHeader = null,
        private bool    $automaticInitialization = true,
        private bool    $isLive = true,
        private array   $namedEvents = [],
        private ?string $initChannel = null,
        private ?string $deleteChannel = null,
        private ?string $flushChannel = null,
        private array   $projectionEventHandlers = [],
        private ?string $asyncChannelName = null,
        private ?int    $eventLoadingBatchSize = null,
        private ?int    $backfillPartitionBatchSize = null,
        private ?string $backfillAsyncChannelName = null,
        private bool    $partitioned = false,
        private ?string $resetChannel = null,
        private ?int    $rebuildPartitionBatchSize = null,
        private ?string $rebuildAsyncChannelName = null,
        private bool    $hasRebuild = false,
        private bool    $hasDeployment = false,
        private bool    $polling = false,
        private ?string $partitionTag = null,
        private ?string $backfillBatchCompletionChannelName = null,
        private ?string $rebuildBatchCompletionChannelName = null,
    ) {
        if ($this->partitionHeader && ! $this->automaticInitialization) {
            throw new ConfigurationException("Cannot set partition header for projection {$this->projectionName} with automatic initialization disabled", ProjectingErrorCode::PartitionHeaderWithoutAutomaticInitialization);
        }
    }

    public function projectionName(): string
    {
        return $this->projectionName;
    }

    public function isPartitioned(): bool
    {
        return $this->partitioned || $this->partitionHeader !== null;
    }

    public function partitionHeader(): ?string
    {
        return $this->partitionHeader;
    }

    public function partitionTag(): ?string
    {
        return $this->partitionTag;
    }

    public function asyncChannelName(): ?string
    {
        return $this->asyncChannelName;
    }

    public function addEventHandler(AnnotatedDefinition $eventHandler): void
    {
        $this->projectionEventHandlers[] = $eventHandler;
    }

    public function setInitChannel(?string $initChannel): void
    {
        $this->initChannel = $initChannel;
    }

    public function setDeleteChannel(?string $deleteChannel): void
    {
        $this->deleteChannel = $deleteChannel;
    }

    public function setFlushChannel(string $inputChannel): void
    {
        $this->flushChannel = $inputChannel;
    }

    public function setResetChannel(string $inputChannel): void
    {
        $this->resetChannel = $inputChannel;
    }

    private ?Asynchronous $asyncAttribute = null;

    public function setAsyncChannel(string $asynchronousChannelName): void
    {
        $this->asyncChannelName = $asynchronousChannelName;
    }

    public function setAsyncAttribute(Asynchronous $asyncAttribute): void
    {
        $this->asyncAttribute = $asyncAttribute;
        $this->asyncChannelName = $asyncAttribute->getChannelName()[0];
    }

    public function getAsyncAttribute(): ?Asynchronous
    {
        return $this->asyncAttribute;
    }

    public function isPolling(): bool
    {
        return $this->polling;
    }

    public function automaticInitialization(): bool
    {
        return $this->automaticInitialization;
    }

    public function eventLoadingBatchSize(): int
    {
        return $this->eventLoadingBatchSize ?? self::DEFAULT_EVENT_LOADING_BATCH_SIZE;
    }

    public function backfillPartitionBatchSize(): int
    {
        return $this->backfillPartitionBatchSize ?? self::DEFAULT_BACKFILL_PARTITION_BATCH_SIZE;
    }

    public function backfillAsyncChannelName(): ?string
    {
        return $this->backfillAsyncChannelName;
    }

    public function backfillBatchCompletionChannelName(): ?string
    {
        return ProjectionOperationEndpoint::batchCompletionChannelOf($this->backfillBatchCompletionChannelName, $this->backfillAsyncChannelName);
    }

    public function rebuildPartitionBatchSize(): int
    {
        return $this->rebuildPartitionBatchSize ?? self::DEFAULT_REBUILD_PARTITION_BATCH_SIZE;
    }

    public function rebuildAsyncChannelName(): ?string
    {
        return $this->rebuildAsyncChannelName;
    }

    public function rebuildBatchCompletionChannelName(): ?string
    {
        return ProjectionOperationEndpoint::batchCompletionChannelOf($this->rebuildBatchCompletionChannelName, $this->rebuildAsyncChannelName);
    }

    public function isOpenSourceEligible(): bool
    {
        return ! $this->isPartitioned()
            && $this->backfillAsyncChannelName === null
            && ! $this->hasRebuild
            && ! $this->hasDeployment;
    }

    public function compile(MessagingContainerBuilder $builder): Definition|Reference
    {
        $routerMap = new BusRoutingMapBuilder();
        $handlersByChannel = $this->routeEventHandlers($routerMap, $builder->getInterfaceToCallRegistry());
        $eventHandlersRouting = $routerMap->compile();

        return new Definition(EcotoneProjectorExecutor::class, [
            new Reference(MessagingEntrypointService::class),
            new Reference(MessageHeadersPropagatorInterceptor::class),
            $this->projectionName,
            $this->buildExecutionRouter(eventHandlersRouting: $eventHandlersRouting, handlersByChannel: $handlersByChannel, interfaceToCallRegistry: $builder->getInterfaceToCallRegistry()),
            $eventHandlersRouting,
            LicenceDecider::prepareDefinition(ProjectionNameHeader::class, OpenCoreProjectionNameHeader::class, EnterpriseProjectionNameHeader::class),
            new Reference(MessageBuilder::class),
            $this->initChannel,
            $this->deleteChannel,
            $this->flushChannel,
            $this->isLive,
            $this->resetChannel,
            $this->partitionTag !== null,
        ]);
    }

    /**
     * @return array<string, array{handler: string, routes: string[], priority: int, position: int}>
     */
    private function routeEventHandlers(BusRoutingMapBuilder $routerMap, InterfaceToCallRegistry $interfaceToCallRegistry): array
    {
        $handlersByChannel = [];
        foreach (array_values($this->projectionEventHandlers) as $position => $eventHandler) {
            $handlersByChannel[$routerMap->addRoutesFromAnnotatedFinding($eventHandler, $interfaceToCallRegistry)] = [
                'handler' => $eventHandler->getClassName() . '::' . $eventHandler->getMethodName(),
                'routes' => $routerMap->getRoutesFromAnnotatedFinding($eventHandler, $interfaceToCallRegistry),
                'priority' => PriorityBasedOnType::fromAnnotatedFinding($eventHandler)->getNumber(),
                'position' => $position,
            ];
        }
        foreach ($this->namedEvents as $className => $eventName) {
            $routerMap->addObjectAlias($className, $eventName);
        }

        return $handlersByChannel;
    }

    /**
     * @param array<string, array{handler: string, routes: string[], priority: int, position: int}> $handlersByChannel
     */
    private function buildExecutionRouter(Definition $eventHandlersRouting, array $handlersByChannel, InterfaceToCallRegistry $interfaceToCallRegistry): Definition
    {
        $routes = array_merge(...array_values(array_column($handlersByChannel, 'routes')));

        return new Definition(ProjectionHandlersRouter::class, [
            new Definition(ProjectionHandlersSelector::class, [
                $eventHandlersRouting,
                new Definition(BusRoutingKeyResolver::class, [ProjectingHeaders::PROJECTION_EVENT_NAME]),
                $handlersByChannel,
                array_values(array_filter($routes, static fn (string $route): bool => StreamFilterRegistryModule::isInterfaceOrAbstractClass($route, $interfaceToCallRegistry))),
                $this->namedEvents,
            ]),
            new Definition(RouteToChannelResolver::class, [new Reference(ChannelResolver::class)]),
            new Reference(MessageBuilder::class),
            new Reference(ConversionService::REFERENCE_NAME),
            new Reference(EventMapper::class),
            array_map(static fn (array $handler): array => self::builtTypesOf($interfaceToCallRegistry->getFor(...explode('::', $handler['handler']))), $handlersByChannel),
        ]);
    }

    /**
     * @return array{builtTypes: string[], classLeftAsStored: ?string}
     */
    private static function builtTypesOf(InterfaceToCall $handler): array
    {
        if ($handler->hasNoParameters()) {
            return ['builtTypes' => [], 'classLeftAsStored' => null];
        }

        $parameterType = $handler->getFirstParameter()->getTypeDescriptor();
        $builtTypes = array_filter($parameterType->getUnionTypes(), static fn (Type $type): bool => $type->isClassOrInterface() || ($type->isCompoundObjectType() && ! $parameterType->accepts([])));

        return [
            'builtTypes' => array_values(array_map(static fn (Type $type): string => $type->toString(), $builtTypes)),
            'classLeftAsStored' => $parameterType->isUnionType() || ! $parameterType->isClassOrInterface() ? null : $parameterType->toString(),
        ];
    }
}
