<?php

declare(strict_types=1);

namespace App\Graph;

use Ecotone\Api\Messaging\Flow\FlowEdgeKind;
use Ecotone\Api\Messaging\Flow\FlowNode;
use Ecotone\Api\Messaging\Flow\FlowNodeKind;

final readonly class FlowFocus
{
    public const CLASS_PREFIX = 'class:';

    private const OWNERS = [FlowNodeKind::AGGREGATE, FlowNodeKind::SAGA, FlowNodeKind::PROJECTION];

    /**
     * @param array<string, array<string, true>> $members
     * @param list<array{service: string, node: FlowNode, distance: int}> $upstream
     * @param list<array{service: string, node: FlowNode, distance: int}> $downstream
     */
    private function __construct(
        public string $service,
        public string $nodeId,
        public string $label,
        public ?FlowNode $node,
        public ?string $class,
        private array $members,
        public bool $onlyQueries,
        public array $upstream,
        public array $downstream,
    ) {
    }

    /**
     * @param list<ServiceFlow> $flows
     */
    public static function of(array $flows, string $service, string $nodeId): self
    {
        return self::reaching($flows, $service, $nodeId, null);
    }

    /**
     * @param list<ServiceFlow> $flows
     */
    public static function neighbourhood(array $flows, string $service, string $nodeId, int $hops): self
    {
        return self::reaching($flows, $service, $nodeId, $hops);
    }

    /**
     * @param list<ServiceFlow> $flows
     */
    private static function reaching(array $flows, string $service, string $nodeId, ?int $hops): self
    {
        $byName = [];
        foreach ($flows as $flow) {
            $byName[$flow->name] = $flow;
        }
        if (! isset($byName[$service])) {
            throw UnknownFlowFocus::ofService($service . ':' . $nodeId, $service, array_keys($byName));
        }
        $graph = $byName[$service]->graph;
        $class = str_starts_with($nodeId, self::CLASS_PREFIX) ? substr($nodeId, strlen(self::CLASS_PREFIX)) : null;
        if ($class === null && ! $graph->hasNode($nodeId)) {
            throw UnknownFlowFocus::ofNode(requested: $service . ':' . $nodeId, service: $service, nodeId: $nodeId);
        }
        $node = $class === null ? $graph->node($nodeId) : null;
        if ($node !== null && in_array($node->kind, self::OWNERS, true) && is_string($node->attributes['class'] ?? null)) {
            $class = $node->attributes['class'];
        }
        $seeds = $class === null ? [$nodeId] : array_values(array_map(static fn (FlowNode $member): string => $member->id, array_filter($graph->nodes(), static fn (FlowNode $member): bool => ($member->attributes['class'] ?? null) === $class && ($member->kind->isHandler() || in_array($member->kind, self::OWNERS, true)))));
        if ($seeds === []) {
            throw UnknownFlowFocus::ofNode(requested: $service . ':' . $nodeId, service: $service, nodeId: $nodeId);
        }
        $links = DistributedLinks::between($flows);
        $members = [$service => array_fill_keys($seeds, true)];
        $steps = [false => [], true => []];
        foreach ($seeds as $seed) {
            $isHub = in_array($graph->node($seed)->kind, [FlowNodeKind::CHANNEL, FlowNodeKind::DISTRIBUTED_BUS], true);
            foreach ([false, true] as $down) {
                foreach (self::walk(flows: $byName, links: $links, service: $service, nodeId: $seed, downstream: $down, oneStep: $isHub, hops: $hops) as $step) {
                    if ($step['service'] === $service && in_array($step['node']->id, $seeds, true)) {
                        continue;
                    }
                    $members[$step['service']][$step['node']->id] = true;
                    $steps[$down][$step['service'] . '|' . $step['node']->id] ??= $step;
                }
            }
        }
        $upstream = array_values($steps[false]);
        $downstream = array_values($steps[true]);
        $owner = $class === null ? null : array_find($graph->nodes(), static fn (FlowNode $member): bool => ($member->attributes['class'] ?? null) === $class && in_array($member->kind, self::OWNERS, true));

        return new self(
            service: $service,
            nodeId: $nodeId,
            label: $class === null ? $node->label : ($owner?->label ?? ShortLabel::ofClass($class)),
            node: $class === null ? $node : $owner,
            class: $class,
            members: $members,
            onlyQueries: self::areOnlyQueries(array_map($graph->node(...), $seeds)),
            upstream: array_reverse($upstream),
            downstream: $downstream,
        );
    }

    /**
     * @param list<FlowNode> $followed
     */
    private static function areOnlyQueries(array $followed): bool
    {
        $handled = array_filter($followed, static fn (FlowNode $node): bool => ! in_array($node->kind, self::OWNERS, true));

        return $handled !== [] && array_all($handled, GraphLayers::isQuery(...));
    }

    public function isOn(string $service, ?string $nodeId): bool
    {
        return $this->class === null && $this->service === $service && $this->nodeId === $nodeId;
    }

    public function isOnClass(string $service, string $class): bool
    {
        return $this->service === $service && $this->class === $class;
    }

    public function includes(string $service, string $nodeId): bool
    {
        return isset($this->members[$service][$nodeId]);
    }

    /**
     * @return list<string>
     */
    public function services(): array
    {
        return array_keys($this->members);
    }

    /**
     * @param array<string, ServiceFlow> $flows
     * @param list<DistributedLink> $links
     * @return list<array{service: string, node: FlowNode, distance: int}>
     */
    private static function walk(array $flows, array $links, string $service, string $nodeId, bool $downstream, bool $oneStep, ?int $hops): array
    {
        $seen = [$service => [$nodeId => true]];
        $queue = [[$service, $nodeId, 0]];
        $steps = [];
        while ($queue !== []) {
            [$currentService, $currentId, $distance] = array_shift($queue);
            foreach (self::neighbours($flows[$currentService], $links, $currentService, $currentId, $downstream, isStart: [$currentService, $currentId] === [$service, $nodeId]) as [$nextService, $nextId, $continues]) {
                if (isset($seen[$nextService][$nextId])) {
                    continue;
                }
                $seen[$nextService][$nextId] = true;
                $steps[] = ['service' => $nextService, 'node' => $flows[$nextService]->graph->node($nextId), 'distance' => $distance + 1];
                if ($continues && ! $oneStep && ($hops === null || $distance + 1 < $hops)) {
                    $queue[] = [$nextService, $nextId, $distance + 1];
                }
            }
        }

        return $steps;
    }

    /**
     * @param list<DistributedLink> $links
     * @return list<array{string, string, bool}>
     */
    private static function neighbours(ServiceFlow $flow, array $links, string $service, string $nodeId, bool $downstream, bool $isStart): array
    {
        $neighbours = [];
        foreach ($downstream ? $flow->graph->edgesFrom($nodeId) : $flow->graph->edgesTo($nodeId) as $edge) {
            if ($edge->kind === FlowEdgeKind::INTERCEPTED_BY) {
                continue;
            }
            $hostedOnChannel = $edge->kind === FlowEdgeKind::ASYNCHRONOUS && $flow->graph->node($edge->from)->kind === FlowNodeKind::CHANNEL;
            if ($hostedOnChannel && $downstream && ! $isStart) {
                continue;
            }
            $next = $downstream ? $edge->to : $edge->from;
            $projectionChannel = in_array($edge->kind, [FlowEdgeKind::ASYNCHRONOUS, FlowEdgeKind::INPUT], true) && $flow->graph->node($nodeId)->kind === FlowNodeKind::PROJECTION;
            $neighbours[] = [$service, $next, $flow->graph->node($next)->kind !== FlowNodeKind::DISTRIBUTED_BUS && ! $hostedOnChannel && ! $projectionChannel];
        }
        foreach ($links as $link) {
            if ($downstream && $link->fromService === $service && $link->fromNodeId === $nodeId) {
                $neighbours[] = [$link->toService, $link->toNodeId, true];
            }
            if (! $downstream && $link->toService === $service && $link->toNodeId === $nodeId) {
                $neighbours[] = [$link->fromService, $link->fromNodeId, true];
            }
        }

        return $neighbours;
    }
}
