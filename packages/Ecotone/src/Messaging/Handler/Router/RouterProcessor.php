<?php

namespace Ecotone\Messaging\Handler\Router;

use Ecotone\Api\ErrorCode\HandlerErrorCode;
use Ecotone\Api\Messaging\Message;
use Ecotone\Messaging\Support\InvalidArgumentException;
use Ecotone\Tracing\Execution\RouterWithRecordedRoutes;

/**
 * licence Apache-2.0
 */
class RouterProcessor implements RouterWithRecordedRoutes
{
    public function __construct(
        private RouteSelector $routeSelector,
        private RouteResolver $routeResolver,
        private bool $singleRoute = true,
    ) {
    }

    public function process(Message $message): ?Message
    {
        $routes = $this->routeSelector->route($message);

        if ($this->singleRoute) {
            if (count($routes) === 0) {
                return null;
            } elseif (count($routes) > 1) {
                throw new InvalidArgumentException('Expected only one endpoint to route, but got more. Please verify your Message Handlers for possible duplication.', HandlerErrorCode::RouterMultipleEndpointsResolved);
            }
            $path = $this->routeResolver->resolve($routes[0]);
            return $path->process($message);
        } else {
            foreach ($routes as $route) {
                $path = $this->routeResolver->resolve($route);
                $path->process($message);
            }
            return null;
        }
    }
}
