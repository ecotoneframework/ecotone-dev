<?php

declare(strict_types=1);

namespace App\Graph;

use Ecotone\Api\Messaging\Flow\FlowComparison;
use Ecotone\Api\Messaging\Flow\FlowEdge;
use Ecotone\Api\Messaging\Flow\FlowEdgeChange;
use Ecotone\Api\Messaging\Flow\FlowNode;

final readonly class ComparedFlowDiagram
{
    /**
     * @param list<array{change: string, kind: string, label: string, title: string, show: ?string, differences: list<string>}> $changes
     * @param array{channels: int, queries: int} $notDrawn
     */
    private function __construct(public Diagram $diagram, public array $changes, public int $added, public int $removed, public int $changed, public array $notDrawn)
    {
    }

    public static function of(ServiceFlow $live, FlowComparison $comparison, GraphLayers $layers): self
    {
        $flow = $live->withGraph($comparison->combinedGraph());
        $drawing = new FlowDrawing(highlight: null, scope: null, focus: null, layers: $layers, distributed: DistributedMessages::of(flows: [$flow], shownServices: [$flow->name], layers: $layers), comparison: $comparison);
        $drawing->drawService(serviceIndex: 0, flow: $flow);
        $drawing->drawArrowsWithin($flow);
        $drawing->drawArrowsPastHiddenChannels($flow);

        $listed = [];
        $notDrawn = ['channels' => 0, 'queries' => 0];
        foreach (['added', 'removed', 'changed'] as $kind) {
            foreach (self::nodeChangesOf(flow: $flow, comparison: $comparison, layers: $layers)[$kind] as [$node, $differences]) {
                if ($layers->hides($flow, $node)) {
                    $notDrawn[self::layerOf($node)]++;
                    continue;
                }
                $listed[] = self::nodeChange(change: $kind, node: $node, show: $drawing->idOf($flow->name, $node->id), differences: $differences);
            }
            foreach (self::edgeChangesOf($comparison)[$kind] as [$edge, $differences]) {
                $from = $flow->graph->node($edge->from);
                $to = $flow->graph->node($edge->to);
                if ($layers->hides($flow, $from) || $layers->hides($flow, $to)) {
                    $notDrawn[self::layerOf($from, $to)]++;
                    continue;
                }
                $listed[] = self::edgeChange(change: $kind, edge: $edge, from: $from, to: $to, show: $drawing->idOf($flow->name, $edge->to), differences: $differences);
            }
        }
        $counts = array_count_values(array_column($listed, 'change'));

        return new self(diagram: $drawing->diagram(), changes: $listed, added: $counts['added'] ?? 0, removed: $counts['removed'] ?? 0, changed: $counts['changed'] ?? 0, notDrawn: $notDrawn);
    }

    /**
     * @return array{added: list<array{FlowNode, list<string>}>, removed: list<array{FlowNode, list<string>}>, changed: list<array{FlowNode, list<string>}>}
     */
    private static function nodeChangesOf(ServiceFlow $flow, FlowComparison $comparison, GraphLayers $layers): array
    {
        $channels = new ComparedChannels($flow->graph, $comparison);
        $moved = $layers->channels ? [] : array_fill_keys($channels->movedHandlers(), true);
        $changed = [];
        foreach ($comparison->changedNodes as $change) {
            $differences = self::differences(
                ['kind' => $change->before->kind->value, 'label' => $change->before->label, ...$change->before->attributes],
                ['kind' => $change->after->kind->value, 'label' => $change->after->label, ...$change->after->attributes],
            );
            $changed[] = [$change->after, isset($moved[$change->after->id]) ? [...$differences, (string) $channels->differenceOf($change->after->id)] : $differences];
            unset($moved[$change->after->id]);
        }
        foreach (array_keys($moved) as $handlerId) {
            $changed[] = [$flow->graph->node((string) $handlerId), [(string) $channels->differenceOf((string) $handlerId)]];
        }

        return [
            'added' => array_map(static fn (FlowNode $node): array => [$node, []], $comparison->addedNodes),
            'removed' => array_map(static fn (FlowNode $node): array => [$node, []], $comparison->removedNodes),
            'changed' => $changed,
        ];
    }

    /**
     * @return array{added: list<array{FlowEdge, list<string>}>, removed: list<array{FlowEdge, list<string>}>, changed: list<array{FlowEdge, list<string>}>}
     */
    private static function edgeChangesOf(FlowComparison $comparison): array
    {
        return [
            'added' => array_map(static fn (FlowEdge $edge): array => [$edge, []], $comparison->addedEdges),
            'removed' => array_map(static fn (FlowEdge $edge): array => [$edge, []], $comparison->removedEdges),
            'changed' => array_map(static fn (FlowEdgeChange $change): array => [$change->after, self::differences($change->before->attributes, $change->after->attributes)], $comparison->changedEdges),
        ];
    }

    private static function layerOf(FlowNode ...$ends): string
    {
        return array_any($ends, GraphLayers::isQuery(...)) ? 'queries' : 'channels';
    }

    /**
     * @return array<string, list<array{change: string, kind: string, label: string, title: string, show: ?string, differences: list<string>}>>
     */
    public function changesByKind(): array
    {
        $byKind = [];
        foreach (['changed', 'added', 'removed'] as $kind) {
            $byKind[$kind] = array_values(array_filter($this->changes, static fn (array $change): bool => $change['change'] === $kind));
        }

        return array_filter($byKind);
    }

    public function hasChanges(): bool
    {
        return $this->changes !== [];
    }

    public function notDrawnSentence(): string
    {
        $parts = [];
        foreach ($this->notDrawn as $layer => $count) {
            if ($count > 0) {
                $parts[] = sprintf('%d in %s', $count, $layer);
            }
        }
        $total = array_sum($this->notDrawn);

        return $parts === [] ? '' : sprintf('%d %s not drawn: %s.', $total, match (true) {
            $this->hasChanges() => $total === 1 ? 'more is' : 'more are',
            default => $total === 1 ? 'change is' : 'changes are',
        }, implode(', ', $parts));
    }

    /**
     * @param list<string> $differences
     * @return array{change: string, kind: string, label: string, title: string, show: ?string, differences: list<string>}
     */
    private static function nodeChange(string $change, FlowNode $node, ?string $show, array $differences): array
    {
        return ['change' => $change, 'kind' => DiagramNode::kindLabelOf($node->kind->value), 'label' => ShortLabel::whole($node->label), 'title' => $node->label, 'show' => $show, 'differences' => $differences];
    }

    /**
     * @param list<string> $differences
     * @return array{change: string, kind: string, label: string, title: string, show: ?string, differences: list<string>}
     */
    private static function edgeChange(string $change, FlowEdge $edge, FlowNode $from, FlowNode $to, ?string $show, array $differences): array
    {
        $label = StitchedFlowGraph::arrow($edge, $to)[1];

        return [
            'change' => $change,
            'kind' => 'Arrow',
            'label' => ShortLabel::whole($from->label) . ' → ' . ShortLabel::whole($to->label) . ($label === '' ? '' : ' (' . $label . ')'),
            'title' => $from->label . ' → ' . $to->label,
            'show' => $show,
            'differences' => $differences,
        ];
    }

    /**
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     * @return list<string>
     */
    private static function differences(array $before, array $after): array
    {
        $names = array_keys($before + $after);
        sort($names, SORT_STRING);
        $differences = [];
        foreach ($names as $name) {
            $earlier = json_encode($before[$name] ?? null, JSON_UNESCAPED_SLASHES);
            $later = json_encode($after[$name] ?? null, JSON_UNESCAPED_SLASHES);
            if ($earlier !== $later) {
                $differences[] = sprintf('%s: %s → %s', $name, $earlier, $later);
            }
        }

        return $differences;
    }
}
