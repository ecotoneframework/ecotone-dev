<?php

/*
 * licence Apache-2.0
 */
declare(strict_types=1);

namespace Ecotone\Projecting;

use function class_exists;
use function count;

use Ecotone\Api\ErrorCode\HandlerErrorCode;
use Ecotone\Api\ExtensionObject\MediaType;
use Ecotone\Api\Messaging\Message;
use Ecotone\Api\Messaging\MessageBuilder;
use Ecotone\EventSourcing\Mapping\EventMapper;
use Ecotone\Messaging\Conversion\ConversionException;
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
     * @param array<string, array{builtTypes: string[], classLeftAsStored: ?string}> $builtTypesByRoute
     */
    public function __construct(
        private RouteSelector $routeSelector,
        private RouteResolver $routeResolver,
        private MessageBuilder $messageBuilder,
        private ConversionService $conversionService,
        private EventMapper $eventMapper,
        private array $builtTypesByRoute,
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
        if (! is_array($message->getPayload())) {
            return $message;
        }

        ['builtTypes' => $builtTypes, 'classLeftAsStored' => $classLeftAsStored] = $this->builtTypesByRoute[$route];
        $eventClass = $this->classToBuildFor(builtTypes: $builtTypes, classLeftAsStored: $classLeftAsStored, message: $message);
        if ($eventClass === null || ! $this->conversionService->canConvert(sourceType: Type::array(), sourceMediaType: MediaType::createApplicationXPHP(), targetType: $eventClass, targetMediaType: MediaType::createApplicationXPHP())) {
            return $message;
        }

        return $this->messageBuilder->fromMessage($message)->setPayload($this->eventBuiltFrom($message, $eventClass))->build();
    }

    private function eventBuiltFrom(Message $message, Type $eventClass): mixed
    {
        try {
            return $this->conversionService->convert($message->getPayload(), Type::array(), MediaType::createApplicationXPHP(), $eventClass, MediaType::createApplicationXPHP());
        } catch (ConversionException $exception) {
            $eventName = $message->getHeaders()->get(ProjectingHeaders::PROJECTION_EVENT_NAME);

            throw ConversionException::createFromPreviousException(
                "Cannot build {$eventClass} from the stored event '{$eventName}': {$exception->getMessage()}. "
                . "Add a #[Converter] method that takes the stored array, in each shape it was stored in, and returns {$eventClass}, "
                . "or type the handler as array and name the event, #[EventHandler('{$eventName}')], to receive what is stored; "
                . "a second parameter #[Header('revision')] int \$revision then tells which #[Revision] of the event that is.",
                code: HandlerErrorCode::PayloadConversionFailed,
                throwable: $exception,
            );
        }
    }

    /**
     * @param string[] $builtTypes
     */
    private function classToBuildFor(array $builtTypes, ?string $classLeftAsStored, Message $message): ?Type
    {
        $eventClass = $this->eventMapper->mapNameToEventType($message->getHeaders()->get(ProjectingHeaders::PROJECTION_EVENT_NAME));
        if ($eventClass === $classLeftAsStored || ! class_exists($eventClass)) {
            return null;
        }

        foreach ($builtTypes as $type) {
            if ($type === 'object' || is_a(object_or_class: $eventClass, class: $type, allow_string: true)) {
                return Type::object($eventClass);
            }
        }

        return null;
    }
}
