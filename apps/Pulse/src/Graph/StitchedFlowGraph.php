<?php

declare(strict_types=1);

namespace App\Graph;

use Ecotone\Api\Messaging\Flow\FlowEdge;
use Ecotone\Api\Messaging\Flow\FlowEdgeKind;
use Ecotone\Api\Messaging\Flow\FlowNode;
use Ecotone\Api\Messaging\Flow\FlowNodeKind;

final class StitchedFlowGraph
{
    /**
     * @param list<ServiceFlow> $flows
     * @param list<string> $shownServices
     * @return array<string, array{title: string, service: string, node?: string, class?: string, current?: true}>
     */
    public static function nodeDetails(array $flows, array $shownServices, ?FlowFocus $focus = null, GraphLayers $layers = new GraphLayers()): array
    {
        $details = [];
        $distributed = DistributedMessages::of(flows: $flows, shownServices: $shownServices, layers: $layers, focus: $focus);
        foreach (self::shownOf($flows, $shownServices) as $serviceIndex => $flow) {
            $details[sprintf('s%d', $serviceIndex)] = ['title' => $flow->name, 'service' => $flow->name];
            $merged = self::mergedIntoHandlers(flow: $flow, focus: $focus);
            $messageOf = array_flip($merged);
            foreach (self::boxesOf(flow: $flow, focus: $focus, group: sprintf('s%d', $serviceIndex), layers: $layers) as $class => $box) {
                $details[$box['id']] = ['title' => sprintf('Follow everything %s takes and causes', $box['title']), 'service' => $flow->name, 'class' => $class];
            }
            foreach ($flow->graph->nodes() as $nodeIndex => $node) {
                if ($focus?->includes($flow->name, $node->id) === false || isset($merged[$node->id])) {
                    continue;
                }
                $current = $focus?->isOn($flow->name, $node->id) === true || $focus?->isOn($flow->name, $messageOf[$node->id] ?? null) === true || array_any($distributed->receivedMessagesOf($flow->name, $node->id), static fn (string $messageId): bool => $focus?->isOn($flow->name, $messageId) === true);
                $hover = $distributed->hoverOf($flow, $node);
                $details[sprintf('s%dn%d', $serviceIndex, $nodeIndex)] = ['title' => $hover === null ? $node->label : $hover . ': ' . $node->label, 'service' => $flow->name, 'node' => $node->id, ...($current ? ['current' => true] : [])];
            }
        }

        return $details;
    }

    /**
     * @param list<ServiceFlow> $flows
     * @return array<string, array{title: string, service: string}>
     */
    public static function overviewDetails(array $flows): array
    {
        $details = [];
        foreach ($flows as $index => $flow) {
            $details[sprintf('s%d', $index)] = ['title' => sprintf('%s: %d nodes', $flow->name, count($flow->graph->nodes())), 'service' => $flow->name];
        }

        return $details;
    }

    /**
     * @param list<ServiceFlow> $flows
     */
    public static function overview(array $flows, ?TraceHighlight $highlight = null): Diagram
    {
        $indexes = array_flip(array_map(fn (ServiceFlow $flow) => $flow->name, $flows));
        $nodes = [];
        foreach ($flows as $index => $flow) {
            $nodes[] = new DiagramNode(id: sprintf('s%d', $index), group: null, kind: 'service', label: ShortLabel::of($flow->name), note: sprintf('%d nodes', count($flow->graph->nodes())), state: $highlight?->stateOfService($flow->name));
        }
        $counts = [];
        $traversed = [];
        foreach (DistributedLinks::between($flows) as $link) {
            $key = sprintf('s%d|%s|s%d', $indexes[$link->fromService], $link->kind, $indexes[$link->toService]);
            $counts[$key] = ($counts[$key] ?? 0) + 1;
            $traversed[$key] = ($traversed[$key] ?? false) || ($highlight?->traverses($link) ?? false);
        }
        $edges = [];
        foreach ($counts as $key => $count) {
            [$from, $kind, $to] = explode('|', $key);
            $edges[] = new DiagramEdge($from, $to, $kind === 'reply' ? DiagramEdge::DASHED : DiagramEdge::THICK, sprintf('%d %s', $count, $kind === 'reply' ? ($count === 1 ? 'reply' : 'replies') : $kind . ($count === 1 ? '' : 's')), $traversed[$key]);
        }

        return new Diagram([], $nodes, $edges);
    }

    /**
     * @param list<ServiceFlow> $flows
     * @param list<string> $shownServices
     * @return list<ServiceFlow>
     */
    private static function shownOf(array $flows, array $shownServices): array
    {
        return array_values(array_filter($flows, fn (ServiceFlow $flow) => in_array($flow->name, $shownServices, true)));
    }

    /**
     * @param list<ServiceFlow> $flows
     * @param list<string> $shownServices
     */
    public static function diagram(array $flows, array $shownServices, ?TraceHighlight $highlight = null, ?ServiceScopeFilter $scope = null, ?FlowFocus $focus = null, GraphLayers $layers = new GraphLayers()): Diagram
    {
        $shown = self::shownOf($flows, $shownServices);
        $drawing = new FlowDrawing(highlight: $highlight, scope: $scope, focus: $focus, layers: $layers, distributed: DistributedMessages::of(flows: $flows, shownServices: $shownServices, layers: $layers, focus: $focus));
        foreach ($shown as $serviceIndex => $flow) {
            $drawing->drawService(serviceIndex: $serviceIndex, flow: $flow);
        }
        foreach ($shown as $flow) {
            $drawing->drawArrowsWithin($flow);
            $drawing->drawArrowsPastHiddenChannels($flow);
        }
        $drawing->drawArrowsBetweenServices(DistributedLinks::between($flows));
        foreach ($shown as $flow) {
            $drawing->nameTheServicesMessagesAreSentTo($flow);
        }

        return $drawing->diagram();
    }

    public static function channelsOf(ServiceFlow $flow, string $ownerId): ?string
    {
        $channels = [];
        foreach ([...$flow->graph->edgesFrom($ownerId), ...$flow->graph->edgesTo($ownerId)] as $edge) {
            $other = $flow->graph->node($edge->from === $ownerId ? $edge->to : $edge->from);
            if ($other->kind === FlowNodeKind::CHANNEL) {
                $channels[$other->label] = true;
            }
        }

        return $channels === [] ? null : sprintf('on %s %s', count($channels) === 1 ? 'channel' : 'channels', implode(', ', array_keys($channels)));
    }

    /**
     * @return array<string, array{id: string, kind: string, title: string, owner: ?string}>
     */
    public static function boxesOf(ServiceFlow $flow, ?FlowFocus $focus, string $group, GraphLayers $layers): array
    {
        $handlers = [];
        foreach ($flow->graph->nodes() as $node) {
            $class = $node->attributes['class'] ?? null;
            if (is_string($class) && $node->kind->isHandler() && $focus?->includes($flow->name, $node->id) !== false && ! $layers->hides($flow, $node)) {
                $handlers[$class][] = $node;
            }
        }
        $boxes = [];
        foreach ($handlers as $class => $members) {
            $ownerId = $members[0]->attributes['owner'] ?? null;
            $owner = is_string($ownerId) && $flow->graph->hasNode($ownerId) ? $flow->graph->node($ownerId) : null;
            if ($owner !== null || count($members) > 1) {
                $boxes[$class] = ['id' => sprintf('%sb%d', $group, count($boxes)), 'kind' => $owner === null ? 'class' : $owner->kind->value, 'title' => $owner === null ? ShortLabel::ofClass($class) : ShortLabel::of($owner->label), 'owner' => $owner?->id];
            }
        }

        return $boxes;
    }

    /**
     * @param list<ServiceFlow> $flows
     * @param list<string> $shownServices
     * @return array<string, array<string, ?string>>
     */
    public static function drawnAs(array $flows, GraphLayers $layers, array $shownServices): array
    {
        $drawnAs = [];
        $distributed = DistributedMessages::of(flows: $flows, shownServices: $shownServices, layers: $layers);
        foreach ($flows as $flow) {
            $drawnAs[$flow->name] = self::mergedIntoHandlers(flow: $flow, focus: null);
            foreach ($flow->graph->nodes() as $node) {
                if ($layers->hides($flow, $node) || $distributed->isSentStraightToItsHandler($flow->name, $node->id)) {
                    $drawnAs[$flow->name][$node->id] = null;
                }
            }
            foreach ($drawnAs[$flow->name] as $nodeId => $drawn) {
                if ($drawn !== null && array_key_exists($drawn, $drawnAs[$flow->name]) && $drawnAs[$flow->name][$drawn] === null) {
                    $drawnAs[$flow->name][$nodeId] = null;
                }
            }
        }

        return $drawnAs;
    }

    /**
     * @return list<string>
     */
    public static function channelsHeardBy(ServiceFlow $flow, FlowNode $handler): array
    {
        $channels = [];
        foreach ($flow->graph->edgesOfKind(FlowEdgeKind::INPUT, to: $handler->id) as $edge) {
            $channel = $flow->graph->node($edge->from);
            if ($channel->kind === FlowNodeKind::CHANNEL) {
                $channels[] = $channel->label;
            }
        }

        return $channels;
    }

    public static function isPlumbing(FlowNode $node): bool
    {
        return in_array($node->kind, [FlowNodeKind::CHANNEL, FlowNodeKind::DISTRIBUTED_BUS], true);
    }

    public static function distributedKindOf(ServiceFlow $flow, FlowNode $node): ?string
    {
        $kind = match ($node->kind) {
            FlowNodeKind::COMMAND => 'distributedCommand',
            FlowNodeKind::EVENT => 'distributedEvent',
            FlowNodeKind::CHANNEL => 'distributedMessage',
            default => null,
        };
        if ($kind === null) {
            return null;
        }
        foreach ($flow->graph->edgesOfKind(FlowEdgeKind::DISTRIBUTES, to: $node->id) as $edge) {
            if ($flow->graph->node($edge->from)->kind === FlowNodeKind::DISTRIBUTED_BUS) {
                return $kind;
            }
        }

        return null;
    }

    /**
     * @return array<string, string>
     */
    public static function mergedIntoHandlers(ServiceFlow $flow, ?FlowFocus $focus): array
    {
        $merged = [];
        $received = DistributedMessages::receivedOnlyOf($flow);
        foreach ($flow->graph->nodesOfKind(FlowNodeKind::COMMAND, FlowNodeKind::QUERY, FlowNodeKind::EVENT) as $message) {
            $routes = $flow->graph->edgesOfKind(FlowEdgeKind::ROUTED_TO, from: $message->id);
            if (count($routes) !== 1 || $focus?->includes($flow->name, $routes[0]->to) === false || ($message->kind === FlowNodeKind::EVENT && ! isset($received[$message->id]))) {
                continue;
            }
            $handler = $flow->graph->node($routes[0]->to);
            if (in_array($handler->kind, $message->kind === FlowNodeKind::EVENT ? [FlowNodeKind::EVENT_HANDLER] : [FlowNodeKind::COMMAND_HANDLER, FlowNodeKind::QUERY_HANDLER], true)
                && count($flow->graph->edgesOfKind(FlowEdgeKind::ROUTED_TO, to: $handler->id)) === 1
                && (isset($received[$message->id]) || $flow->graph->edgesOfKind(FlowEdgeKind::DISTRIBUTES, to: $message->id) === [])) {
                $merged[$message->id] = $handler->id;
            }
        }

        return $merged;
    }

    /**
     * @return array{string, string}
     */
    public static function arrow(FlowEdge $edge, ?FlowNode $target = null): array
    {
        $label = match ($edge->kind) {
            FlowEdgeKind::EMITS => $target !== null && $target->kind !== FlowNodeKind::EVENT ? 'sends' : 'emits',
            FlowEdgeKind::ASYNCHRONOUS => 'async',
            FlowEdgeKind::SENDS_TO => match (true) {
                $edge->isInferred() => isset($edge->attributes['targetService']) ? 'sends to ' . $edge->attributes['targetService'] : 'sends',
                ($edge->attributes['via'] ?? null) === 'replyRoutingKey' => 'replies',
                default => 'to ' . ($edge->attributes['targetService'] ?? ''),
            },
            FlowEdgeKind::PROJECTS_INTO => 'projects into',
            FlowEdgeKind::ROUTED_TO, FlowEdgeKind::INPUT => '',
            default => $edge->kind->value,
        };

        return [$edge->kind === FlowEdgeKind::ASYNCHRONOUS ? DiagramEdge::THICK : ($edge->isInferred() ? DiagramEdge::DASHED : DiagramEdge::SOLID), $label];
    }
}
