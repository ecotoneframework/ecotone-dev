<?php

declare(strict_types=1);

namespace App\Graph;

use Ecotone\Api\Messaging\Flow\FlowEdgeKind;
use Ecotone\Api\Messaging\Flow\FlowNode;
use Ecotone\Api\Messaging\Flow\FlowNodeKind;

final readonly class DistributedMessages
{
    /**
     * @param array<string, array<string, list<string>>> $receivedBy service => received message => its handlers
     * @param array<string, array<string, list<string>>> $receivedOf service => handler => the received messages it takes
     * @param array<string, array<string, true>> $sentStraight service => sent command that is not drawn
     * @param array<string, array<string, true>> $reached service => received message a drawn service sends
     * @param array<string, array<string, list<string>>> $senders service => received message => services sending it
     * @param array<string, array<string, string>> $sent service => sent message => distributedCommand|distributedEvent
     */
    private function __construct(
        private array $receivedBy,
        private array $receivedOf,
        private array $sentStraight,
        private array $reached,
        private array $senders,
        private array $sent,
    ) {
    }

    /**
     * @param list<ServiceFlow> $flows
     * @param list<string> $shownServices
     */
    public static function of(array $flows, array $shownServices, GraphLayers $layers, ?FlowFocus $focus = null): self
    {
        $receivedBy = [];
        $receivedOf = [];
        $sent = [];
        foreach ($flows as $flow) {
            $receivedBy[$flow->name] = self::receivedOnlyOf($flow);
            foreach ($receivedBy[$flow->name] as $messageId => $handlers) {
                foreach ($handlers as $handlerId) {
                    $receivedOf[$flow->name][$handlerId][] = $messageId;
                }
            }
            foreach ($flow->sentCommands() as $command) {
                $sent[$flow->name][$command['node']->id] = 'distributedCommand';
            }
            foreach ($flow->publishedEvents() as $event) {
                $sent[$flow->name][$event['node']->id] = 'distributedEvent';
            }
        }
        $byName = [];
        foreach ($flows as $flow) {
            $byName[$flow->name] = $flow;
        }
        $sentStraight = [];
        $reached = [];
        $senders = [];
        foreach (DistributedLinks::between($flows) as $link) {
            if (! in_array($link->kind, ['command', 'event'], true) || ! isset($receivedBy[$link->toService][$link->toNodeId])) {
                continue;
            }
            $senders[$link->toService][$link->toNodeId][$link->fromService] = $link->fromService;
            if (! in_array($link->fromService, $shownServices, true) || ! in_array($link->toService, $shownServices, true)) {
                continue;
            }
            $handlersDrawn = array_filter($receivedBy[$link->toService][$link->toNodeId], static fn (string $handlerId): bool => $focus?->includes($link->toService, $handlerId) !== false);
            if ($handlersDrawn === [] || $focus?->includes($link->fromService, $link->fromNodeId) === false) {
                continue;
            }
            $reached[$link->toService][$link->toNodeId] = true;
            if ($link->kind === 'command' && ! $layers->channels && $byName[$link->fromService]->graph->edgesOfKind(FlowEdgeKind::ROUTED_TO, from: $link->fromNodeId) === []) {
                $sentStraight[$link->fromService][$link->fromNodeId] = true;
            }
        }

        return new self(
            receivedBy: $receivedBy,
            receivedOf: $receivedOf,
            sentStraight: $sentStraight,
            reached: $reached,
            senders: array_map(static fn (array $messages): array => array_map(array_values(...), $messages), $senders),
            sent: $sent,
        );
    }

    /**
     * @return array<string, list<string>>
     */
    public static function receivedOnlyOf(ServiceFlow $flow): array
    {
        $received = [];
        foreach ($flow->graph->nodesOfKind(FlowNodeKind::COMMAND, FlowNodeKind::EVENT) as $message) {
            $into = $flow->graph->edgesTo($message->id);
            $fromTheBusOnly = $into !== [] && array_all($into, static fn ($edge): bool => $edge->kind === FlowEdgeKind::DISTRIBUTES && $flow->graph->node($edge->from)->kind === FlowNodeKind::DISTRIBUTED_BUS);
            $handlers = array_map(static fn ($edge): string => $edge->to, $flow->graph->edgesOfKind(FlowEdgeKind::ROUTED_TO, from: $message->id));
            if ($fromTheBusOnly && $handlers !== []) {
                $received[$message->id] = array_values($handlers);
            }
        }

        return $received;
    }

    /**
     * @return list<string>|null
     */
    public function handlersStandingFor(string $service, string $nodeId): ?array
    {
        return $this->receivedBy[$service][$nodeId] ?? null;
    }

    /**
     * @return list<string>
     */
    public function receivedMessagesOf(string $service, string $handlerId): array
    {
        return $this->receivedOf[$service][$handlerId] ?? [];
    }

    public function isSentStraightToItsHandler(string $service, string $nodeId): bool
    {
        return isset($this->sentStraight[$service][$nodeId]);
    }

    public function isDrawnThroughAnotherNode(string $service, string $nodeId): bool
    {
        return isset($this->receivedBy[$service][$nodeId]) || isset($this->sentStraight[$service][$nodeId]);
    }

    public function isReachedByADrawnSender(string $service, string $messageId): bool
    {
        return isset($this->reached[$service][$messageId]);
    }

    /**
     * @return list<string>
     */
    public function sendersOf(string $service, string $messageId): array
    {
        return $this->senders[$service][$messageId] ?? [];
    }

    public function kindOf(ServiceFlow $flow, FlowNode $node): ?string
    {
        if ($node->kind->isHandler()) {
            return match (true) {
                $this->receivedMessagesOf($flow->name, $node->id) === [] && ! self::takesADistributedMessage($flow, $node) => null,
                $node->kind === FlowNodeKind::COMMAND_HANDLER => 'distributedCommandHandler',
                $node->kind === FlowNodeKind::EVENT_HANDLER => 'distributedEventHandler',
                default => null,
            };
        }

        return StitchedFlowGraph::distributedKindOf(flow: $flow, node: $node) ?? $this->sent[$flow->name][$node->id] ?? null;
    }

    public function hoverOf(ServiceFlow $flow, FlowNode $handler): ?string
    {
        $parts = [];
        foreach ($this->receivedMessagesOf($flow->name, $handler->id) as $messageId) {
            $message = $flow->graph->node($messageId);
            $senders = $this->sendersOf($flow->name, $messageId);
            $verb = $message->kind === FlowNodeKind::EVENT ? 'published' : 'sent';
            $parts[] = sprintf('%s, %s', ShortLabel::of($message->label), $senders === [] ? sprintf('which no service is seen to have %s', $verb) : sprintf('%s by %s', $verb, implode(' and ', $senders)));
        }

        return $parts === [] ? null : 'Handles ' . implode('; ', $parts);
    }

    private static function takesADistributedMessage(ServiceFlow $flow, FlowNode $handler): bool
    {
        foreach ($flow->graph->edgesOfKind(FlowEdgeKind::ROUTED_TO, to: $handler->id) as $route) {
            if (StitchedFlowGraph::distributedKindOf(flow: $flow, node: $flow->graph->node($route->from)) !== null) {
                return true;
            }
        }

        return false;
    }
}
