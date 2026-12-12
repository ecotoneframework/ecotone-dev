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
    public static function nodeDetails(array $flows, array $shownServices, ?FlowFocus $focus = null): array
    {
        $details = [];
        foreach (self::shownOf($flows, $shownServices) as $serviceIndex => $flow) {
            $details[sprintf('s%d', $serviceIndex)] = ['title' => $flow->name, 'service' => $flow->name];
            $merged = self::mergedIntoHandlers($flow, $focus);
            $messageOf = array_flip($merged);
            foreach (self::boxesOf($flow, $focus, sprintf('s%d', $serviceIndex)) as $class => $box) {
                $details[$box['id']] = ['title' => sprintf('Follow everything %s takes and causes', $box['title']), 'service' => $flow->name, 'class' => $class];
            }
            foreach ($flow->graph->nodes() as $nodeIndex => $node) {
                if ($focus?->includes($flow->name, $node->id) === false || isset($merged[$node->id])) {
                    continue;
                }
                $current = $focus?->isOn($flow->name, $node->id) === true || $focus?->isOn($flow->name, $messageOf[$node->id] ?? null) === true;
                $details[sprintf('s%dn%d', $serviceIndex, $nodeIndex)] = ['title' => $node->label, 'service' => $flow->name, 'node' => $node->id, ...($current ? ['current' => true] : [])];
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
    public static function diagram(array $flows, array $shownServices, ?TraceHighlight $highlight = null, ?ServiceScopeFilter $scope = null, ?FlowFocus $focus = null, bool $showChannels = false): Diagram
    {
        $shown = self::shownOf($flows, $shownServices);
        $ids = [];
        $asyncVia = [];
        $groups = [];
        $nodes = [];
        $boxes = [];
        foreach ($shown as $serviceIndex => $flow) {
            $group = sprintf('s%d', $serviceIndex);
            $groups[] = ['id' => $group, 'title' => $flow->name];
            $greyed = $scope?->isGreyed($flow->name) === true;
            foreach ($flow->graph->edgesOfKind(FlowEdgeKind::ASYNCHRONOUS) as $edge) {
                $channel = $flow->graph->node($edge->from);
                if ($channel->kind === FlowNodeKind::CHANNEL && $focus?->includes($flow->name, $edge->to) !== false && ($focus?->includes($flow->name, $channel->id) === false || ! $showChannels)) {
                    $asyncVia[$flow->name][$edge->to] = $channel->label;
                }
            }
            $merged = self::mergedIntoHandlers($flow, $focus);
            $messageOf = array_flip($merged);
            $boxesByClass = self::boxesOf($flow, $focus, $group);
            foreach ($boxesByClass as $class => $box) {
                $boxes[] = ['id' => $box['id'], 'group' => $group, 'kind' => $box['kind'], 'title' => $box['title'], 'note' => $box['owner'] === null ? null : self::channelsOf($flow, $box['owner']), 'focused' => $focus?->isOnClass($flow->name, $class) === true, 'greyed' => $greyed];
            }
            $boxedOwners = array_filter(array_column($boxesByClass, 'owner'));
            foreach ($flow->graph->nodes() as $nodeIndex => $node) {
                if ($focus?->includes($flow->name, $node->id) === false || self::isHidden($flow, $node, $showChannels) || isset($merged[$node->id]) || in_array($node->id, $boxedOwners, true)) {
                    continue;
                }
                $box = $node->kind->isHandler() ? $boxesByClass[$node->attributes['class'] ?? ''] ?? null : null;
                $handlerLabel = $box === null ? ShortLabel::of($node->label) : (string) ($node->attributes['method'] ?? ShortLabel::of($node->label));
                $id = sprintf('s%dn%d', $serviceIndex, $nodeIndex);
                $ids[$flow->name][$node->id] = $id;
                $message = isset($messageOf[$node->id]) ? $flow->graph->node($messageOf[$node->id]) : null;
                if ($message !== null) {
                    $ids[$flow->name][$message->id] = $id;
                }
                $state = $highlight?->stateOf($flow->name, $node->id);
                $nodes[] = new DiagramNode(
                    id: $id,
                    group: $group,
                    kind: self::distributedKindOf($flow, $node) ?? $node->kind->value,
                    label: $message === null ? $handlerLabel : ShortLabel::of($message->label),
                    note: $state === null ? null : $highlight->durationLabelOf($flow->name, $node->id),
                    state: $state,
                    greyed: $greyed,
                    focused: $focus?->isOn($flow->name, $node->id) === true || $focus?->isOn($flow->name, $message?->id) === true,
                    step: $state === null ? null : $highlight->stepOf($flow->name, $node->id),
                    secondary: $message === null ? null : $handlerLabel,
                    async: $message === null ? null : $asyncVia[$flow->name][$node->id] ?? null,
                    box: $box['id'] ?? null,
                    detail: $node->kind === FlowNodeKind::INTERNAL_HANDLER && self::channelsHeardBy($flow, $node) !== [] ? 'listens on ' . implode(', ', self::channelsHeardBy($flow, $node)) : null,
                );
            }
        }
        $edges = [];
        foreach ($shown as $flow) {
            foreach ($flow->graph->edges() as $edge) {
                if (! isset($ids[$flow->name][$edge->from], $ids[$flow->name][$edge->to])) {
                    continue;
                }
                $channel = $edge->kind === FlowEdgeKind::ASYNCHRONOUS ? null : ($asyncVia[$flow->name][$edge->to] ?? null);
                [$arrow, $label] = $channel === null ? self::arrow($edge, $flow->graph->node($edge->to)) : [DiagramEdge::THICK, 'async'];
                $drawn = new DiagramEdge($ids[$flow->name][$edge->from], $ids[$flow->name][$edge->to], $arrow, $label, via: $channel);
                if ($drawn->from === $drawn->to) {
                    continue;
                }
                $edges[$drawn->key()] = ($edges[$drawn->key()] ?? $drawn)->orHighlighted($highlight?->passes($flow->name, $edge->from, $edge->to) ?? false);
            }
            foreach ($showChannels ? [] : $flow->graph->nodesOfKind(FlowNodeKind::CHANNEL) as $channel) {
                if ($focus?->includes($flow->name, $channel->id) === false || isset($ids[$flow->name][$channel->id])) {
                    continue;
                }
                foreach ($flow->graph->edgesTo($channel->id) as $into) {
                    foreach ($flow->graph->edgesFrom($channel->id) as $out) {
                        if (! isset($ids[$flow->name][$into->from], $ids[$flow->name][$out->to]) || $ids[$flow->name][$into->from] === $ids[$flow->name][$out->to]) {
                            continue;
                        }
                        $waits = $out->kind === FlowEdgeKind::ASYNCHRONOUS || ($channel->attributes['pollable'] ?? false) === true;
                        $drawn = new DiagramEdge($ids[$flow->name][$into->from], $ids[$flow->name][$out->to], $waits ? DiagramEdge::THICK : ($into->isInferred() || $out->isInferred() ? DiagramEdge::DASHED : DiagramEdge::SOLID), $waits ? 'async' : '', via: $channel->label);
                        $edges[$drawn->key()] = ($edges[$drawn->key()] ?? $drawn)->orHighlighted($highlight?->passes($flow->name, $into->from, $out->to) ?? false);
                    }
                }
            }
        }
        $byName = [];
        foreach ($shown as $flow) {
            $byName[$flow->name] = $flow;
        }
        $peers = [];
        foreach (DistributedLinks::between($flows) as $link) {
            $entry = $link->kind === 'message' ? 'channel:' . $link->routingKey : null;
            $toNodeId = $entry !== null && isset($ids[$link->toService][$entry]) ? $entry : $link->toNodeId;
            $senders = self::drawnEnds($byName[$link->fromService] ?? null, $ids, $link->fromNodeId, sending: true);
            $receivers = self::drawnEnds($byName[$link->toService] ?? null, $ids, $toNodeId, sending: false);
            foreach ($link->kind === 'reply' ? [] : $senders as $from) {
                $peers[$from]['to ' . $link->toService] = $link->toService;
            }
            foreach ($link->kind === 'reply' ? [] : $receivers as $to) {
                $peers[$to]['from ' . $link->fromService] = $link->fromService;
            }
            foreach ($senders as $from) {
                foreach ($receivers as $to) {
                    $drawn = new DiagramEdge($from, $to, $link->kind === 'reply' ? DiagramEdge::DASHED : DiagramEdge::THICK, $link->label());
                    $edges[$drawn->key()] = ($edges[$drawn->key()] ?? $drawn)->orHighlighted($highlight?->traverses($link) ?? false);
                }
            }
        }
        foreach ($shown as $flow) {
            foreach ($flow->graph->edgesOfKind(FlowEdgeKind::SENDS_TO) as $edge) {
                $target = $edge->attributes['targetService'] ?? null;
                if (is_string($target) && isset($ids[$flow->name][$edge->from]) && $flow->graph->node($edge->to)->kind === FlowNodeKind::DISTRIBUTED_BUS) {
                    $peers[$ids[$flow->name][$edge->from]]['to ' . $target] = $target;
                }
            }
        }
        $nodes = array_map(static fn (DiagramNode $node): DiagramNode => isset($peers[$node->id]) ? $node->withPeers(array_map(static fn (string $label, string $service): array => ['label' => $label, 'service' => $service, 'href' => null], array_keys($peers[$node->id]), array_values($peers[$node->id]))) : $node, $nodes);

        return new Diagram($groups, $nodes, array_values($edges), $boxes);
    }

    /**
     * @param array<string, array<string, string>> $ids
     * @return list<string>
     */
    private static function drawnEnds(?ServiceFlow $flow, array $ids, string $nodeId, bool $sending): array
    {
        if ($flow === null) {
            return [];
        }
        if (isset($ids[$flow->name][$nodeId])) {
            return [$ids[$flow->name][$nodeId]];
        }
        if (! $flow->graph->hasNode($nodeId) || $flow->graph->node($nodeId)->kind !== FlowNodeKind::CHANNEL) {
            return [];
        }
        $ends = [];
        foreach ($sending ? $flow->graph->edgesTo($nodeId) : $flow->graph->edgesFrom($nodeId) as $edge) {
            $other = $sending ? $edge->from : $edge->to;
            if (isset($ids[$flow->name][$other])) {
                $ends[$ids[$flow->name][$other]] = true;
            }
        }

        return array_map('strval', array_keys($ends));
    }

    private static function channelsOf(ServiceFlow $flow, string $ownerId): ?string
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
    private static function boxesOf(ServiceFlow $flow, ?FlowFocus $focus, string $group): array
    {
        $handlers = [];
        foreach ($flow->graph->nodes() as $node) {
            $class = $node->attributes['class'] ?? null;
            if (is_string($class) && $node->kind->isHandler() && $focus?->includes($flow->name, $node->id) !== false) {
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
     * @return array<string, array<string, ?string>>
     */
    public static function drawnAs(array $flows, bool $showChannels): array
    {
        $drawnAs = [];
        foreach ($flows as $flow) {
            $drawnAs[$flow->name] = self::mergedIntoHandlers($flow, null);
            foreach ($flow->graph->nodes() as $node) {
                if (self::isHidden($flow, $node, $showChannels)) {
                    $drawnAs[$flow->name][$node->id] = null;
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

    public static function isHidden(ServiceFlow $flow, FlowNode $node, bool $showChannels): bool
    {
        return ! $showChannels && self::isPlumbing($node) && self::distributedKindOf($flow, $node) === null;
    }

    private static function distributedKindOf(ServiceFlow $flow, FlowNode $node): ?string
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
    private static function mergedIntoHandlers(ServiceFlow $flow, ?FlowFocus $focus): array
    {
        $merged = [];
        foreach ($flow->graph->nodesOfKind(FlowNodeKind::COMMAND, FlowNodeKind::QUERY) as $message) {
            $routes = $flow->graph->edgesOfKind(FlowEdgeKind::ROUTED_TO, from: $message->id);
            if (count($routes) !== 1 || $focus?->includes($flow->name, $routes[0]->to) === false) {
                continue;
            }
            $handler = $flow->graph->node($routes[0]->to);
            if (in_array($handler->kind, [FlowNodeKind::COMMAND_HANDLER, FlowNodeKind::QUERY_HANDLER], true)
                && count($flow->graph->edgesOfKind(FlowEdgeKind::ROUTED_TO, to: $handler->id)) === 1
                && $flow->graph->edgesOfKind(FlowEdgeKind::DISTRIBUTES, to: $message->id) === []) {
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
