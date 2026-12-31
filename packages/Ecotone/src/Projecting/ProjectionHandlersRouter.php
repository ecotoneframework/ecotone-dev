<?php

/*
 * licence Apache-2.0
 */
declare(strict_types=1);

namespace Ecotone\Projecting;

use function count;

use Ecotone\Api\Messaging\Message;
use Ecotone\Api\Messaging\MessageBuilder;
use Ecotone\Api\Messaging\PollableChannel;
use Ecotone\Messaging\Handler\MessageProcessor;
use Ecotone\Messaging\Handler\Router\RouteResolver;
use Ecotone\Messaging\Handler\Router\RouteSelector;

final class ProjectionHandlersRouter implements MessageProcessor
{
    public function __construct(
        private RouteSelector $routeSelector,
        private RouteResolver $routeResolver,
        private MessageBuilder $messageBuilder,
    ) {
    }

    public function process(Message $message): ?Message
    {
        $routes = $this->routeSelector->route($message);
        if (count($routes) < 2) {
            return $routes === [] ? null : $this->routeResolver->resolve($routes[0])->process($message);
        }

        /** @var PollableChannel $states */
        $states = $message->getHeaders()->getReplyChannel();
        $lastState = null;
        foreach ($routes as $route) {
            $this->routeResolver->resolve($route)->process($message);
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
}
