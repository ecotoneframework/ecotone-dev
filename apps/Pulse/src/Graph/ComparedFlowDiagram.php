<?php

declare(strict_types=1);

namespace App\Graph;

use Ecotone\Api\Messaging\Flow\FlowComparison;
use Ecotone\Api\Messaging\Flow\FlowEdge;
use Ecotone\Api\Messaging\Flow\FlowEdgeChange;
use Ecotone\Api\Messaging\Flow\FlowNode;
use Ecotone\Api\Messaging\Flow\FlowNodeChange;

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
        $graph = $comparison->combinedGraph();
        $flow = $live->withGraph($graph);
        $drawing = new FlowDrawing(highlight: null, scope: null, focus: null, layers: $layers, comparison: $comparison);
        $drawing->drawService(serviceIndex: 0, flow: $flow);
        $drawing->drawArrowsWithin($flow);
        $drawing->drawArrowsPastHiddenChannels($flow);
        $idOf = static fn (string $nodeId): ?string => $drawing->idOf($flow->name, $nodeId);
        $drawn = static fn (FlowNode $node): bool => ! $layers->hides($flow, $node);
        $drawnEdge = static fn (FlowEdge $edge): bool => $drawn($graph->node($edge->from)) && $drawn($graph->node($edge->to));

        $changes = [];
        $counts = ['added' => 0, 'removed' => 0, 'changed' => 0];
        $notDrawn = ['channels' => 0, 'queries' => 0];
        $nodeChanges = [
            ...array_map(static fn (FlowNode $node): array => ['added', $node, []], $comparison->addedNodes),
            ...array_map(static fn (FlowNode $node): array => ['removed', $node, []], $comparison->removedNodes),
            ...array_map(static fn (FlowNodeChange $change): array => ['changed', $change->after, self::differences(
                ['kind' => $change->before->kind->value, 'label' => $change->before->label, ...$change->before->attributes],
                ['kind' => $change->after->kind->value, 'label' => $change->after->label, ...$change->after->attributes],
            )], $comparison->changedNodes),
        ];
        $edgeChanges = [
            ...array_map(static fn (FlowEdge $edge): array => ['added', $edge, []], $comparison->addedEdges),
            ...array_map(static fn (FlowEdge $edge): array => ['removed', $edge, []], $comparison->removedEdges),
            ...array_map(static fn (FlowEdgeChange $change): array => ['changed', $change->after, self::differences($change->before->attributes, $change->after->attributes)], $comparison->changedEdges),
        ];
        foreach (['added', 'removed', 'changed'] as $kind) {
            foreach ($nodeChanges as [$change, $node, $differences]) {
                if ($change !== $kind) {
                    continue;
                }
                if (! $drawn($node)) {
                    $notDrawn[GraphLayers::isQuery($node) ? 'queries' : 'channels']++;
                    continue;
                }
                $counts[$change]++;
                $changes[] = self::nodeChange($change, $node, $idOf($node->id), $differences);
            }
            foreach ($edgeChanges as [$change, $edge, $differences]) {
                if ($change !== $kind) {
                    continue;
                }
                $from = $graph->node($edge->from);
                $to = $graph->node($edge->to);
                if (! $drawnEdge($edge)) {
                    $notDrawn[GraphLayers::isQuery($from) || GraphLayers::isQuery($to) ? 'queries' : 'channels']++;
                    continue;
                }
                $counts[$change]++;
                $changes[] = self::edgeChange($change, $edge, $from, $to, $idOf($edge->to), $differences);
            }
        }

        return new self(diagram: $drawing->diagram(), changes: $changes, added: $counts['added'], removed: $counts['removed'], changed: $counts['changed'], notDrawn: $notDrawn);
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
                $parts[] = sprintf('%d %s in %s', $count, $count === 1 ? 'change' : 'changes', $layer);
            }
        }

        return $parts === [] ? '' : 'Not drawn: ' . implode(', ', $parts) . '.';
    }

    /**
     * @param list<string> $differences
     * @return array{change: string, kind: string, label: string, title: string, show: ?string, differences: list<string>}
     */
    private static function nodeChange(string $change, FlowNode $node, ?string $show, array $differences): array
    {
        return ['change' => $change, 'kind' => DiagramNode::kindLabelOf($node->kind->value), 'label' => ShortLabel::of($node->label), 'title' => $node->label, 'show' => $show, 'differences' => $differences];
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
            'label' => ShortLabel::of($from->label) . ' → ' . ShortLabel::of($to->label) . ($label === '' ? '' : ' (' . $label . ')'),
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
