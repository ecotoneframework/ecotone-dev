<?php

declare(strict_types=1);

namespace App\Graph;

use Ecotone\Api\Messaging\Flow\FlowNode;
use Ecotone\Api\Messaging\Flow\FlowNodeKind;

final readonly class GraphLayers
{
    public function __construct(public bool $channels = false, public bool $queries = false)
    {
    }

    public static function asked(string $channels, string $queries, string $fold = ''): self
    {
        if ($fold !== '' && $fold !== 'channels') {
            throw new UnknownFold($fold);
        }
        if ($channels !== '' && $channels !== 'show') {
            throw new UnknownChannelsChoice($channels);
        }
        if ($queries !== '' && $queries !== 'show') {
            throw new UnknownQueriesChoice($queries);
        }

        return new self(channels: $channels === 'show', queries: $queries === 'show');
    }

    public function orShowing(bool $channels, bool $queries): self
    {
        return new self(channels: $this->channels || $channels, queries: $this->queries || $queries);
    }

    public static function isChannel(FlowNode $node): bool
    {
        return StitchedFlowGraph::isPlumbing($node);
    }

    public function hides(ServiceFlow $flow, FlowNode $node): bool
    {
        if (! $this->queries && self::isQuery($node)) {
            return true;
        }

        return ! $this->channels && StitchedFlowGraph::isPlumbing($node) && StitchedFlowGraph::distributedKindOf(flow: $flow, node: $node) === null;
    }

    public static function isQuery(FlowNode $node): bool
    {
        return in_array($node->kind, [FlowNodeKind::QUERY, FlowNodeKind::QUERY_HANDLER], true);
    }
}
