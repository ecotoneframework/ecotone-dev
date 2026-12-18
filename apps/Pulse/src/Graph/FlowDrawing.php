<?php

declare(strict_types=1);

namespace App\Graph;

use App\DeadLetter\FailedMessage;
use Ecotone\Api\Messaging\Flow\FlowChange;
use Ecotone\Api\Messaging\Flow\FlowComparison;
use Ecotone\Api\Messaging\Flow\FlowEdge;
use Ecotone\Api\Messaging\Flow\FlowEdgeKind;
use Ecotone\Api\Messaging\Flow\FlowNode;
use Ecotone\Api\Messaging\Flow\FlowNodeKind;

final class FlowDrawing
{
    /** @var array<string, array<string, string>> */
    private array $ids = [];
    /** @var array<string, array<string, string>> */
    private array $asyncVia = [];
    /** @var array<string, array<string, true>> */
    private array $ownersInBoxes = [];
    /** @var list<array{id: string, title: string}> */
    private array $groups = [];
    /** @var list<DiagramNode> */
    private array $nodes = [];
    /** @var list<array{id: string, group: string, kind: string, title: string, note: ?string, focused: bool, greyed: bool, href: ?string, hint: ?string}> */
    private array $boxes = [];
    /** @var array<string, DiagramEdge> */
    private array $edges = [];
    /** @var array<string, array<string, string>> */
    private array $peers = [];
    /** @var array<string, ServiceFlow> */
    private array $flows = [];
    /** @var array<string, array<string, string>> */
    private array $merged = [];

    public function __construct(
        private readonly ?TraceHighlight $highlight,
        private readonly ?ServiceScopeFilter $scope,
        private readonly ?FlowFocus $focus,
        private readonly GraphLayers $layers,
        private readonly DistributedMessages $distributed,
        private readonly ?FlowComparison $comparison = null,
        private readonly ?FailedMessage $failed = null,
    ) {
    }

    public function drawService(int $serviceIndex, ServiceFlow $flow): void
    {
        $group = sprintf('s%d', $serviceIndex);
        $this->flows[$flow->name] = $flow;
        $this->groups[] = ['id' => $group, 'title' => $flow->name];
        $greyed = $this->scope?->isGreyed($flow->name) === true;
        $this->noteChannelsThatAreNotDrawn($flow);
        $this->merged[$flow->name] = StitchedFlowGraph::mergedIntoHandlers(flow: $flow, focus: $this->focus);
        $messageOf = array_flip($this->merged[$flow->name]);
        $boxesByClass = StitchedFlowGraph::boxesOf(flow: $flow, focus: $this->focus, group: $group, layers: $this->layers);
        foreach ($boxesByClass as $class => $box) {
            $this->boxes[] = ['id' => $box['id'], 'group' => $group, 'kind' => $box['kind'], 'title' => $box['title'], 'note' => $box['owner'] === null ? null : StitchedFlowGraph::channelsOf(flow: $flow, ownerId: $box['owner']), 'focused' => $this->focus?->isOnClass($flow->name, $class) === true, 'greyed' => $greyed, 'href' => null, 'hint' => null];
            if ($box['owner'] !== null) {
                $this->ownersInBoxes[$flow->name][$box['owner']] = true;
            }
        }
        foreach ($flow->graph->nodes() as $nodeIndex => $node) {
            if (! $this->isDrawn(flow: $flow, node: $node)) {
                continue;
            }
            $box = $this->boxOf(node: $node, boxesByClass: $boxesByClass);
            $message = isset($messageOf[$node->id]) ? $flow->graph->node($messageOf[$node->id]) : null;
            $id = sprintf('s%dn%d', $serviceIndex, $nodeIndex);
            $this->ids[$flow->name][$node->id] = $id;
            if ($message !== null) {
                $this->ids[$flow->name][$message->id] = $id;
            }
            $handlerLabel = $box === null || ! $node->kind->isHandler() ? ShortLabel::of($node->label) : (string) ($node->attributes['method'] ?? ShortLabel::of($node->label));
            $received = array_map($flow->graph->node(...), $this->distributed->receivedMessagesOf($flow->name, $node->id));
            $named = array_values(array_filter($received, fn (FlowNode $taken): bool => $taken->kind === FlowNodeKind::COMMAND || ! $this->distributed->isReachedByADrawnSender($flow->name, $taken->id)));
            $message = $received === [] ? $message : (count($named) === 1 ? $named[0] : null);
            $state = $this->highlight?->stateOf($flow->name, $node->id);
            $this->nodes[] = new DiagramNode(
                id: $id,
                group: $group,
                kind: DistributedMessages::kindOf($flow, $node) ?? $node->kind->value,
                label: $message === null ? $handlerLabel : ShortLabel::of($message->label),
                note: $state === null ? null : $this->highlight->durationLabelOf($flow->name, $node->id),
                state: $state,
                greyed: $greyed,
                focused: $this->focus?->isOn($flow->name, $node->id) === true || $this->focus?->isOn($flow->name, $messageOf[$node->id] ?? null) === true || array_any($received, fn (FlowNode $taken): bool => $this->focus?->isOn($flow->name, $taken->id) === true),
                step: $state === null ? null : $this->highlight->stepOf($flow->name, $node->id),
                secondary: $message === null ? null : $handlerLabel,
                async: $message === null ? null : $this->asyncVia[$flow->name][$node->id] ?? null,
                box: $box['id'] ?? null,
                change: $this->changeOf($this->comparison?->changeOfNode($node->id), $message === null ? null : $this->comparison?->changeOfNode($message->id), $this->moveOf(flow: $flow, handlerId: $node->id)),
                detail: match (true) {
                    $node->kind === FlowNodeKind::INTERNAL_HANDLER && StitchedFlowGraph::channelsHeardBy($flow, $node) !== [] => 'listens on ' . implode(', ', StitchedFlowGraph::channelsHeardBy($flow, $node)),
                    count($named) > 1 => 'handles ' . implode(', ', array_map(static fn (FlowNode $taken): string => ShortLabel::of($taken->label), $named)),
                    default => null,
                },
                holdsFailedMessage: $this->failed?->isHandledBy($flow->name, $node->id) === true,
            );
        }
    }

    public function drawArrowsWithin(ServiceFlow $flow): void
    {
        foreach ($flow->graph->edges() as $edge) {
            if (! isset($this->ids[$flow->name][$edge->from]) || ! $this->isKept(flow: $flow, edge: $edge)) {
                continue;
            }
            $channel = $edge->kind === FlowEdgeKind::ASYNCHRONOUS ? null : ($this->asyncVia[$flow->name][$edge->to] ?? null);
            [$arrow, $label] = $channel === null ? StitchedFlowGraph::arrow($edge, $flow->graph->node($edge->to)) : [DiagramEdge::THICK, 'async'];
            foreach ($this->drawnInPlaceOf(flow: $flow, nodeId: $edge->to) as $to) {
                $this->draw(
                    edge: new DiagramEdge(from: $this->ids[$flow->name][$edge->from], to: $to, arrow: $arrow, label: $label, change: $this->changeOf($this->comparison?->changeOfEdge($edge), $this->moveOf(flow: $flow, handlerId: $edge->to)), via: $channel),
                    highlighted: $this->highlight?->passes(service: $flow->name, fromNodeId: $edge->from, toNodeId: $edge->to) ?? false,
                );
            }
        }
    }

    public function drawArrowsPastHiddenChannels(ServiceFlow $flow): void
    {
        foreach ($this->layers->channels ? [] : $flow->graph->nodesOfKind(FlowNodeKind::CHANNEL) as $channel) {
            if ($this->focus?->includes($flow->name, $channel->id) === false || isset($this->ids[$flow->name][$channel->id])) {
                continue;
            }
            foreach ($flow->graph->edgesTo($channel->id) as $into) {
                foreach ($flow->graph->edgesFrom($channel->id) as $out) {
                    if (! isset($this->ids[$flow->name][$into->from], $this->ids[$flow->name][$out->to])) {
                        continue;
                    }
                    $waits = $out->kind === FlowEdgeKind::ASYNCHRONOUS || ($channel->attributes['pollable'] ?? false) === true;
                    $this->draw(
                        edge: new DiagramEdge(
                            from: $this->ids[$flow->name][$into->from],
                            to: $this->ids[$flow->name][$out->to],
                            arrow: $waits ? DiagramEdge::THICK : ($into->isInferred() || $out->isInferred() ? DiagramEdge::DASHED : DiagramEdge::SOLID),
                            label: $waits ? 'async' : '',
                            change: $this->changeOf($this->comparison?->changeOfEdge($into), $this->comparison?->changeOfEdge($out), $this->comparison?->changeOfNode($channel->id)),
                            via: $channel->label,
                        ),
                        highlighted: $this->highlight?->passes(service: $flow->name, fromNodeId: $into->from, toNodeId: $out->to) ?? false,
                    );
                }
            }
        }
    }

    /**
     * @param list<DistributedLink> $links
     */
    public function drawArrowsBetweenServices(array $links): void
    {
        foreach ($links as $link) {
            $entry = 'channel:' . $link->routingKey;
            $toNodeId = $link->kind === 'message' && isset($this->ids[$link->toService][$entry]) ? $entry : $link->toNodeId;
            $senders = $this->drawnEnds(service: $link->fromService, nodeId: $link->fromNodeId, sending: true);
            $receivers = $this->drawnEnds(service: $link->toService, nodeId: $toNodeId, sending: false);
            if ($link->kind !== 'reply' && isset($this->ids[$link->fromService][$link->fromNodeId]) && ($receivers === [] || $link->kind === 'message')) {
                $this->peers[$this->ids[$link->fromService][$link->fromNodeId]]['to ' . $link->toService] = $link->toService;
            }
            if ($link->kind !== 'reply' && isset($this->ids[$link->toService][$toNodeId]) && ! isset($this->merged[$link->toService][$toNodeId])) {
                $this->peers[$this->ids[$link->toService][$toNodeId]]['from ' . $link->fromService] = $link->fromService;
            }
            foreach ($senders as $from) {
                foreach ($receivers as $to) {
                    $this->draw(
                        edge: new DiagramEdge(from: $from, to: $to, arrow: $link->kind === 'reply' ? DiagramEdge::DASHED : DiagramEdge::THICK, label: $link->label()),
                        highlighted: $this->highlight?->traverses($link) ?? false,
                    );
                }
            }
        }
    }

    public function nameTheServicesMessagesAreSentTo(ServiceFlow $flow): void
    {
        foreach ($flow->graph->edgesOfKind(FlowEdgeKind::SENDS_TO) as $edge) {
            $target = $edge->attributes['targetService'] ?? null;
            if (is_string($target) && isset($this->ids[$flow->name][$edge->from]) && $flow->graph->node($edge->to)->kind === FlowNodeKind::DISTRIBUTED_BUS) {
                $this->peers[$this->ids[$flow->name][$edge->from]]['to ' . $target] = $target;
            }
        }
    }

    public function diagram(): Diagram
    {
        $peers = $this->peers;
        $nodes = array_map(
            static fn (DiagramNode $node): DiagramNode => isset($peers[$node->id])
                ? $node->withPeers(array_map(static fn (string $label, string $service): array => ['label' => $label, 'service' => $service, 'href' => null], array_keys($peers[$node->id]), array_values($peers[$node->id])))
                : $node,
            $this->nodes,
        );

        return new Diagram(groups: $this->groups, nodes: $nodes, edges: array_values($this->edges), boxes: $this->boxes);
    }

    public function idOf(string $service, string $nodeId): ?string
    {
        return $this->ids[$service][$nodeId] ?? null;
    }

    private function channelsComparedIn(ServiceFlow $flow): ?ComparedChannels
    {
        return $this->comparison === null || $this->layers->channels ? null : new ComparedChannels($flow->graph, $this->comparison);
    }

    private function moveOf(ServiceFlow $flow, string $handlerId): ?FlowChange
    {
        return $this->channelsComparedIn($flow)?->isMoved($handlerId) === true ? FlowChange::CHANGED : null;
    }

    private function changeOf(?FlowChange ...$changes): ?string
    {
        $marks = array_values(array_unique(array_map(
            static fn (FlowChange $change): string => $change->value,
            array_filter($changes, static fn (?FlowChange $change): bool => $change !== null && $change !== FlowChange::UNCHANGED),
        )));

        return match (count($marks)) {
            0 => null,
            1 => $marks[0],
            default => FlowChange::CHANGED->value,
        };
    }

    private function noteChannelsThatAreNotDrawn(ServiceFlow $flow): void
    {
        foreach ($flow->graph->edgesOfKind(FlowEdgeKind::ASYNCHRONOUS) as $edge) {
            $channel = $flow->graph->node($edge->from);
            if ($this->channelsComparedIn($flow)?->isLeftBy($edge) === true) {
                continue;
            }
            if ($channel->kind === FlowNodeKind::CHANNEL && $this->focus?->includes($flow->name, $edge->to) !== false && ($this->focus?->includes($flow->name, $channel->id) === false || ! $this->layers->channels)) {
                $this->asyncVia[$flow->name][$edge->to] = $channel->label;
            }
        }
    }

    private function isDrawn(ServiceFlow $flow, FlowNode $node): bool
    {
        if ($this->focus?->includes($flow->name, $node->id) === false || $this->layers->hides($flow, $node)) {
            return false;
        }
        if (isset($this->merged[$flow->name][$node->id]) || $this->isStoodForByItsHandlers(flow: $flow, nodeId: $node->id) || $this->distributed->isSentStraightToItsHandler($flow->name, $node->id)) {
            return false;
        }

        return ! isset($this->ownersInBoxes[$flow->name][$node->id]) || $this->arrowsOfBoxedOwner(flow: $flow, ownerId: $node->id) !== [];
    }

    /**
     * @param array<string, array{id: string, kind: string, title: string, owner: ?string}> $boxesByClass
     * @return array{id: string, kind: string, title: string, owner: ?string}|null
     */
    private function boxOf(FlowNode $node, array $boxesByClass): ?array
    {
        $box = $boxesByClass[$node->attributes['class'] ?? ''] ?? null;

        return $box !== null && ($node->kind->isHandler() || $box['owner'] === $node->id) ? $box : null;
    }

    private function isKept(ServiceFlow $flow, FlowEdge $edge): bool
    {
        foreach ([$edge->from, $edge->to] as $end) {
            if (isset($this->ownersInBoxes[$flow->name][$end]) && ! in_array($edge, $this->arrowsOfBoxedOwner(flow: $flow, ownerId: $end), true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return list<FlowEdge>
     */
    private function arrowsOfBoxedOwner(ServiceFlow $flow, string $ownerId): array
    {
        $kept = [];
        foreach ([...$flow->graph->edgesFrom($ownerId), ...$flow->graph->edgesTo($ownerId)] as $edge) {
            $other = $flow->graph->node($edge->from === $ownerId ? $edge->to : $edge->from);
            $drawn = $this->focus?->includes($flow->name, $other->id) !== false && ! $this->layers->hides($flow, $other);
            $knownOtherwise = $edge->kind === FlowEdgeKind::APPLIES && array_any($flow->graph->edgesOfKind(FlowEdgeKind::EMITS, to: $other->id), static fn (FlowEdge $emits): bool => ($flow->graph->node($emits->from)->attributes['owner'] ?? null) === $ownerId);
            if ($drawn && $edge->kind !== FlowEdgeKind::PROJECTS_INTO && ! $knownOtherwise) {
                $kept[] = $edge;
            }
        }

        return $kept;
    }

    private function isStoodForByItsHandlers(ServiceFlow $flow, string $nodeId): bool
    {
        return array_any($this->distributed->handlersStandingFor($flow->name, $nodeId) ?? [], fn (string $handlerId): bool => $this->focus?->includes($flow->name, $handlerId) !== false);
    }

    /**
     * @return list<string>
     */
    private function drawnInPlaceOf(ServiceFlow $flow, string $nodeId): array
    {
        if (isset($this->ids[$flow->name][$nodeId])) {
            return [$this->ids[$flow->name][$nodeId]];
        }
        $drawn = [];
        foreach ($this->distributed->handlersStandingFor($flow->name, $nodeId) ?? [] as $handlerId) {
            if (isset($this->ids[$flow->name][$handlerId])) {
                $drawn[] = $this->ids[$flow->name][$handlerId];
            }
        }

        return $drawn;
    }

    private function draw(DiagramEdge $edge, bool $highlighted): void
    {
        if ($edge->from !== $edge->to) {
            $this->edges[$edge->key()] = ($this->edges[$edge->key()] ?? $edge)->orHighlighted($highlighted)->orChanged($edge->change);
        }
    }

    /**
     * @return list<string>
     */
    private function drawnEnds(string $service, string $nodeId, bool $sending): array
    {
        $flow = $this->flows[$service] ?? null;
        if ($flow === null) {
            return [];
        }
        if (isset($this->ids[$service][$nodeId])) {
            return [$this->ids[$service][$nodeId]];
        }
        if (! $flow->graph->hasNode($nodeId)) {
            return [];
        }
        if (! $sending && $this->distributed->handlersStandingFor($service, $nodeId) !== null) {
            return $this->drawnInPlaceOf(flow: $flow, nodeId: $nodeId);
        }
        if ($flow->graph->node($nodeId)->kind !== FlowNodeKind::CHANNEL && ! ($sending && $this->distributed->isSentStraightToItsHandler($service, $nodeId))) {
            return [];
        }
        $ends = [];
        foreach ($sending ? $flow->graph->edgesTo($nodeId) : $flow->graph->edgesFrom($nodeId) as $edge) {
            $other = $sending ? $edge->from : $edge->to;
            if (isset($this->ids[$service][$other])) {
                $ends[$this->ids[$service][$other]] = true;
            }
        }

        return array_map('strval', array_keys($ends));
    }
}
