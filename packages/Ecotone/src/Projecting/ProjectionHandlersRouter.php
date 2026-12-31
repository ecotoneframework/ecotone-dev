<?php

/*
 * licence Apache-2.0
 */
declare(strict_types=1);

namespace Ecotone\Projecting;

use function class_exists;
use function count;

use Ecotone\Api\ExtensionObject\MediaType;
use Ecotone\Api\Messaging\Message;
use Ecotone\Api\Messaging\MessageBuilder;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\EventSourcing\Mapping\EventMapper;
use Ecotone\Messaging\Conversion\ConversionService;
use Ecotone\Messaging\Handler\Router\RouteResolver;
use Ecotone\Messaging\Handler\Router\RouteSelector;
use Ecotone\Messaging\Handler\Type;
use Ecotone\Tracing\Execution\RouterWithRecordedRoutes;

use function is_a;
use function is_array;

final class ProjectionHandlersRouter implements RouterWithRecordedRoutes
{
    /**
     * @param array<string, ?Type> $eventTypes
     */
    public function __construct(
        private RouteSelector $routeSelector,
        private RouteResolver $routeResolver,
        private MessageBuilder $messageBuilder,
        private ConversionService $conversionService,
        private EventMapper $eventMapper,
        private array $eventTypes,
    ) {
    }

    public function process(Message $message): ?Message
    {
        $routes = $this->routeSelector->route($message);
        if (count($routes) < 2) {
            return $routes === [] ? null : $this->routeResolver->resolve($routes[0])->process($this->withEventFor(route: $routes[0], message: $message));
        }

        $states = $message->getHeaders()->getReplyChannel();
        $lastState = null;
        foreach ($routes as $route) {
            $this->routeResolver->resolve($route)->process($this->withEventFor(route: $route, message: $message));
            $state = $states->receive();
            if ($state?->getPayload() !== null) {
                $lastState = $state;
                $message = $this->messageBuilder->fromMessage($message)->setHeader(ProjectingHeaders::PROJECTION_STATE, $state->getPayload())->build();
            }
        }
        if ($lastState !== null) {
            $states->send($lastState);
        }

        return null;
    }

    private function withEventFor(string $route, Message $message): Message
    {
        $eventClass = is_array($message->getPayload()) && ! $message->getHeaders()->containsKey(MessageHeaders::TYPE_ID)
            ? $this->classToBuildFor(eventType: $this->eventTypes[$route], message: $message)
            : null;
        if ($eventClass === null || ! $this->conversionService->canConvert(sourceType: Type::array(), sourceMediaType: MediaType::createApplicationXPHP(), targetType: $eventClass, targetMediaType: MediaType::createApplicationXPHP())) {
            return $message;
        }

        return $this->messageBuilder->fromMessage($message)
            ->setPayload($this->conversionService->convert($message->getPayload(), Type::array(), MediaType::createApplicationXPHP(), $eventClass, MediaType::createApplicationXPHP()))
            ->build();
    }

    private function classToBuildFor(?Type $eventType, Message $message): ?Type
    {
        $eventClass = $this->eventMapper->mapNameToEventType($message->getHeaders()->get(ProjectingHeaders::PROJECTION_EVENT_NAME));
        if ($eventType === null || $eventType->toString() === $eventClass || ! class_exists($eventClass)) {
            return null;
        }

        foreach ($eventType->getUnionTypes() as $type) {
            if ($type->isCompoundObjectType() ? ! $eventType->accepts($message->getPayload()) : $type->isClassOrInterface() && is_a(object_or_class: $eventClass, class: $type->toString(), allow_string: true)) {
                return Type::object($eventClass);
            }
        }

        return null;
    }
}
