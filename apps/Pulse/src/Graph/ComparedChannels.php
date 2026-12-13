<?php

declare(strict_types=1);

namespace App\Graph;

use Ecotone\Api\Messaging\Flow\FlowChange;
use Ecotone\Api\Messaging\Flow\FlowComparison;
use Ecotone\Api\Messaging\Flow\FlowEdge;
use Ecotone\Api\Messaging\Flow\FlowEdgeKind;
use Ecotone\Api\Messaging\Flow\MessageFlowGraph;

final readonly class ComparedChannels
{
    public function __construct(private MessageFlowGraph $graph, private FlowComparison $comparison)
    {
    }

    public function isLeftBy(FlowEdge $edge): bool
    {
        return $edge->kind === FlowEdgeKind::ASYNCHRONOUS
            && $this->comparison->changeOfEdge($edge) === FlowChange::REMOVED
            && $this->comparison->changeOfNode($edge->to) !== FlowChange::REMOVED;
    }

    public function isMoved(string $handlerId): bool
    {
        return $this->moveOf($handlerId) !== null;
    }

    public function differenceOf(string $handlerId): ?string
    {
        $move = $this->moveOf($handlerId);

        return $move === null ? null : sprintf('asynchronousChannels: %s → %s', json_encode($move['before'], JSON_UNESCAPED_SLASHES), json_encode($move['after'], JSON_UNESCAPED_SLASHES));
    }

    /**
     * @return list<string>
     */
    public function movedHandlers(): array
    {
        $handlers = [];
        foreach ($this->graph->edgesOfKind(FlowEdgeKind::ASYNCHRONOUS) as $edge) {
            if ($this->isMoved($edge->to)) {
                $handlers[$edge->to] = true;
            }
        }

        return array_map('strval', array_keys($handlers));
    }

    /**
     * @return array{before: list<string>, after: list<string>}|null
     */
    private function moveOf(string $handlerId): ?array
    {
        if (in_array($this->comparison->changeOfNode($handlerId), [FlowChange::ADDED, FlowChange::REMOVED], true)) {
            return null;
        }
        $before = [];
        $after = [];
        foreach ($this->graph->edgesOfKind(FlowEdgeKind::ASYNCHRONOUS, to: $handlerId) as $edge) {
            $change = $this->comparison->changeOfEdge($edge);
            if ($change !== FlowChange::ADDED) {
                $before[] = $this->graph->node($edge->from)->label;
            }
            if ($change !== FlowChange::REMOVED) {
                $after[] = $this->graph->node($edge->from)->label;
            }
        }

        return $before === $after ? null : ['before' => $before, 'after' => $after];
    }
}
