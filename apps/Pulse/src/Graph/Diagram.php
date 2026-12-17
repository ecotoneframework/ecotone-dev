<?php

declare(strict_types=1);

namespace App\Graph;

final readonly class Diagram
{
    /**
     * @param list<array{id: string, title: string}> $groups
     * @param list<DiagramNode> $nodes
     * @param list<DiagramEdge> $edges
     * @param list<array{id: string, group: string, kind: string, title: string, note: ?string, focused: bool, greyed: bool, href?: ?string, hint?: ?string}> $boxes
     */
    public function __construct(
        public array $groups,
        public array $nodes,
        public array $edges,
        public array $boxes = [],
    ) {
    }

    /**
     * @param array<string, array{href?: string, title?: string, current?: true}> $links
     * @param array<string, string> $serviceLinks
     */
    public function linked(array $links, array $serviceLinks = []): self
    {
        $withPeerLinks = static fn (DiagramNode $node): DiagramNode => $node->peers === [] ? $node : $node->withPeers(array_map(static fn (array $peer): array => [...$peer, 'href' => $serviceLinks[$peer['service']] ?? null], $node->peers));

        return new self(
            groups: $this->groups,
            nodes: array_map(static fn (DiagramNode $node): DiagramNode => $withPeerLinks(isset($links[$node->id]) ? $node->linked($links[$node->id]) : $node), $this->nodes),
            edges: $this->edges,
            boxes: array_map(static fn (array $box): array => [...$box, 'href' => $links[$box['id']]['href'] ?? null, 'hint' => $links[$box['id']]['title'] ?? null], $this->boxes),
        );
    }

    /**
     * @return list<array{id: string, group: string, kind: string, title: string, note: ?string, focused: bool, greyed: bool, href?: ?string, hint?: ?string}>
     */
    public function boxesIn(string $group): array
    {
        return array_values(array_filter($this->boxes, static fn (array $box): bool => $box['group'] === $group));
    }

    /**
     * @return list<DiagramNode>
     */
    public function nodesInBox(string $box): array
    {
        return array_values(array_filter($this->nodes, static fn (DiagramNode $node): bool => $node->box === $box));
    }

    /**
     * @return list<DiagramNode>
     */
    public function looseNodesIn(string $group): array
    {
        return array_values(array_filter($this->nodes, static fn (DiagramNode $node): bool => $node->group === $group && $node->box === null));
    }

    public function isEmpty(): bool
    {
        return $this->nodes === [];
    }

    /**
     * @return list<DiagramNode>
     */
    public function nodesIn(?string $group): array
    {
        return array_values(array_filter($this->nodes, static fn (DiagramNode $node): bool => $node->group === $group));
    }

    /**
     * @return array<string, list<DiagramNode>>
     */
    public function startingPoints(): array
    {
        $byId = array_column($this->nodes, null, 'id');
        $downstream = [];
        foreach ($this->edges as $edge) {
            if (isset($byId[$edge->from], $byId[$edge->to]) && $byId[$edge->from]->group === $byId[$edge->to]->group) {
                $downstream[$edge->to] = true;
            }
        }

        $points = [];
        foreach ($this->nodes as $node) {
            if ($node->group !== null && $node->href !== null && ! isset($downstream[$node->id]) && $node->family() !== 'channel') {
                $points[$node->group][] = $node;
            }
        }

        return $points;
    }

    public function node(string $id): ?DiagramNode
    {
        foreach ($this->nodes as $node) {
            if ($node->id === $id) {
                return $node;
            }
        }

        return null;
    }

    public function isCompared(): bool
    {
        return array_any($this->nodes, static fn (DiagramNode $node): bool => $node->change !== null) || array_any($this->edges, static fn (DiagramEdge $edge): bool => $edge->change !== null);
    }

    public function hasTrace(): bool
    {
        return array_any($this->nodes, static fn (DiagramNode $node): bool => $node->state !== null);
    }
}
