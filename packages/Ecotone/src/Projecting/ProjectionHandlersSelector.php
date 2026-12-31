<?php

/*
 * licence Apache-2.0
 */
declare(strict_types=1);

namespace Ecotone\Projecting;

use function array_column;
use function array_filter;
use function array_search;
use function class_exists;
use function class_parents;
use function count;

use Ecotone\Api\ErrorCode\HandlerErrorCode;
use Ecotone\Api\Messaging\Message;
use Ecotone\Messaging\Handler\Router\RouteSelector;
use Ecotone\Messaging\Support\InvalidArgumentException;
use Ecotone\Modelling\Config\Routing\BusRoutingKeyResolver;
use Ecotone\Modelling\Config\Routing\BusRoutingMap;

use function in_array;
use function is_a;
use function str_contains;
use function usort;

final class ProjectionHandlersSelector implements RouteSelector
{
    private const EVENT_ITSELF = 0;
    private const CONCRETE_PARENT = 1;
    private const INTERFACE_OR_ABSTRACT_CLASS = 2;
    private const EVERY_EVENT = 3;

    /**
     * @param array<string, array{handler: string, routes: string[], priority: int, position: int}> $handlersByChannel
     * @param class-string[] $interfacesAndAbstractClasses
     * @param array<class-string, string> $namedEvents
     */
    public function __construct(
        private BusRoutingMap $eventHandlersRouting,
        private BusRoutingKeyResolver $routingKeyResolver,
        private array $handlersByChannel,
        private array $interfacesAndAbstractClasses,
        private array $namedEvents,
    ) {
    }

    public function route(Message $message): array
    {
        $eventName = $this->routingKeyResolver->resolve($message);
        $channels = $this->eventHandlersRouting->get($eventName);

        return count($channels) < 2 ? $channels : $this->fromTheMostExactHandler($channels, $eventName);
    }

    public function __toString(): string
    {
        return 'bus routing';
    }

    /**
     * @param string[] $channels
     * @return string[]
     */
    private function fromTheMostExactHandler(array $channels, string $eventName): array
    {
        $eventClass = class_exists($eventName) ? $eventName : (array_search(needle: $eventName, haystack: $this->namedEvents, strict: true) ?: null);
        $fits = [];
        foreach ($channels as $channel) {
            $fits[] = ['channel' => $channel, ...$this->closestFit(routes: $this->handlersByChannel[$channel]['routes'], eventName: $eventName, eventClass: $eventClass)];
        }

        $this->assertEachHandlerFitsInItsOwnWay($fits, $eventName);
        usort($fits, fn (array $first, array $second): int => $this->orderOf($first) <=> $this->orderOf($second));

        return array_column($fits, 'channel');
    }

    /**
     * @param array{channel: string, rank: int, distance: int, route: string} $fit
     * @return int[]
     */
    private function orderOf(array $fit): array
    {
        $handler = $this->handlersByChannel[$fit['channel']];

        return [$fit['rank'], $fit['distance'], -$handler['priority'], $handler['position']];
    }

    /**
     * @param string[] $routes
     * @return array{rank: int, distance: int, route: string}
     */
    private function closestFit(array $routes, string $eventName, ?string $eventClass): array
    {
        $fits = [];
        foreach ($routes as $route) {
            $fits[] = match (true) {
                $route === $eventClass, $route === $eventName, $eventClass !== null && $route === ($this->namedEvents[$eventClass] ?? null) => ['rank' => self::EVENT_ITSELF, 'distance' => 0, 'route' => $route],
                $route === 'object', str_contains($route, '*') => ['rank' => self::EVERY_EVENT, 'distance' => 0, 'route' => $route],
                $eventClass === null, ! is_a(object_or_class: $eventClass, class: $route, allow_string: true) => null,
                in_array(needle: $route, haystack: $this->interfacesAndAbstractClasses, strict: true) => ['rank' => self::INTERFACE_OR_ABSTRACT_CLASS, 'distance' => 0, 'route' => $route],
                default => ['rank' => self::CONCRETE_PARENT, 'distance' => count(class_parents($eventClass)) - count(class_parents($route)), 'route' => $route],
            };
        }
        $fits = array_filter($fits);
        usort($fits, static fn (array $first, array $second): int => [$first['rank'], $first['distance']] <=> [$second['rank'], $second['distance']]);

        return $fits[0];
    }

    /**
     * @param array<array{channel: string, rank: int, distance: int, route: string}> $fits
     */
    private function assertEachHandlerFitsInItsOwnWay(array $fits, string $eventName): void
    {
        $handlersByWayOfFitting = [];
        foreach ($fits as $fit) {
            $handlersByWayOfFitting[$fit['rank'] === self::EVENT_ITSELF ? $eventName : $fit['route']][] = $this->handlersByChannel[$fit['channel']]['handler'];
        }

        foreach ($handlersByWayOfFitting as $type => $handlers) {
            if (count($handlers) > 1) {
                throw InvalidArgumentException::create("Expected only one endpoint to route, but got more: the projection handles event {$eventName} as {$type} in " . implode(' and ', $handlers) . '. Join these handlers into one, or remove one of them.', HandlerErrorCode::RouterMultipleEndpointsResolved);
            }
        }
    }
}
