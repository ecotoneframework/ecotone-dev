<?php

declare(strict_types=1);

namespace App\Graph;

use App\Snapshot\ServiceSnapshot;
use App\Snapshot\ServiceStatus;
use Ecotone\Api\Messaging\Flow\FlowEdgeKind;
use Ecotone\Api\Messaging\Flow\FlowNode;
use Ecotone\Api\Messaging\Flow\FlowNodeKind;
use Ecotone\Api\Messaging\Flow\MessageFlowGraph;
use Throwable;

final readonly class ServiceFlow
{
    /**
     * @param list<array<string, mixed>> $serviceMaps
     */
    public function __construct(
        public string $name,
        public string $channel,
        public MessageFlowGraph $graph,
        public array $serviceMaps,
        public ServiceStatus $status,
        public ?int $ageSeconds,
        private string $pulseServiceName,
    ) {
    }

    public function withGraph(MessageFlowGraph $graph): self
    {
        return new self(...[...get_object_vars($this), 'graph' => $graph]);
    }

    public static function fromSnapshot(ServiceSnapshot $snapshot): ?self
    {
        if (! is_array($snapshot->snapshot['flowGraph'] ?? null)) {
            return null;
        }

        $serviceMaps = $snapshot->snapshot['topology']['serviceMaps'] ?? [];
        $serviceMaps = is_array($serviceMaps) ? array_values($serviceMaps) : [];
        $graph = self::readGraph(flowGraph: $snapshot->snapshot['flowGraph'], serviceMaps: $serviceMaps, pulseServiceName: $snapshot->pulseServiceName);

        return $graph === null ? null : new self(name: $snapshot->service, channel: $snapshot->channel, graph: $graph, serviceMaps: $serviceMaps, status: $snapshot->status, ageSeconds: $snapshot->ageSeconds, pulseServiceName: $snapshot->pulseServiceName);
    }

    /**
     * @param array<string, mixed> $flowGraph
     */
    public function graphOf(array $flowGraph): ?MessageFlowGraph
    {
        return self::readGraph(flowGraph: $flowGraph, serviceMaps: $this->serviceMaps, pulseServiceName: $this->pulseServiceName);
    }

    /**
     * @param array<string, mixed> $flowGraph
     * @param list<array<string, mixed>> $serviceMaps
     */
    private static function readGraph(array $flowGraph, array $serviceMaps, string $pulseServiceName): ?MessageFlowGraph
    {
        try {
            return MessageFlowGraph::fromArray(PulseOwnParts::removedFrom(flowGraph: self::withKnownKinds($flowGraph), replyChannels: PulseOwnParts::replyChannelsOf($serviceMaps, $pulseServiceName), pulseServiceName: $pulseServiceName));
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param array<string, mixed> $flowGraph
     * @return array<string, mixed>
     */
    private static function withKnownKinds(array $flowGraph): array
    {
        $unknownNodes = [];
        if (is_array($flowGraph['nodes'] ?? null)) {
            foreach ($flowGraph['nodes'] as $node) {
                if (is_array($node) && is_string($node['kind'] ?? null) && FlowNodeKind::tryFrom($node['kind']) === null) {
                    $unknownNodes[(string) ($node['id'] ?? '')] = true;
                }
            }
            $flowGraph['nodes'] = array_values(array_filter($flowGraph['nodes'], fn (mixed $node) => ! is_array($node) || ! isset($unknownNodes[(string) ($node['id'] ?? '')])));
        }
        if (is_array($flowGraph['edges'] ?? null)) {
            $flowGraph['edges'] = array_values(array_filter($flowGraph['edges'], fn (mixed $edge) => ! is_array($edge) || (
                (! is_string($edge['kind'] ?? null) || FlowEdgeKind::tryFrom($edge['kind']) !== null)
                && ! isset($unknownNodes[(string) ($edge['from'] ?? '')])
                && ! isset($unknownNodes[(string) ($edge['to'] ?? '')])
            )));
        }

        return $flowGraph;
    }

    public function isStale(): bool
    {
        return $this->status !== ServiceStatus::Connected;
    }

    public function distributedKindOf(FlowNode $node): ?string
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
        foreach ($this->graph->edgesOfKind(FlowEdgeKind::DISTRIBUTES, to: $node->id) as $edge) {
            if ($this->graph->node($edge->from)->kind === FlowNodeKind::DISTRIBUTED_BUS) {
                return $kind;
            }
        }

        return null;
    }

    public static function routingKeyOf(FlowNode $message): string
    {
        $routingKey = $message->attributes['routingKey'] ?? null;

        return is_string($routingKey) ? $routingKey : $message->label;
    }

    /**
     * @return list<array{node: FlowNode, routingKey: string, targetService: string}>
     */
    public function sentCommands(): array
    {
        $sent = [];
        foreach ($this->graph->nodesOfKind(FlowNodeKind::COMMAND) as $node) {
            $target = $node->attributes['targetService'] ?? null;
            if (is_string($target) && $this->sendsToDistributedBus($node)) {
                $sent[] = ['node' => $node, 'routingKey' => self::routingKeyOf($node), 'targetService' => $target];
            }
        }

        return $sent;
    }

    /**
     * @return list<array{handler: FlowNode, targetService: string, targetChannel: string, replyChannel: string|null, withoutReply: bool}>
     */
    public function sentMessages(): array
    {
        $sent = [];
        foreach ($this->graph->edgesOfKind(FlowEdgeKind::SENDS_TO) as $edge) {
            $service = $edge->attributes['targetService'] ?? null;
            $channel = $edge->attributes['targetChannel'] ?? null;
            $replyChannel = $edge->attributes['replyChannel'] ?? null;
            if (($edge->attributes['via'] ?? null) === 'sendMessage' && is_string($service) && is_string($channel) && $this->graph->node($edge->to)->kind === FlowNodeKind::DISTRIBUTED_BUS) {
                $sent[] = ['handler' => $this->graph->node($edge->from), 'targetService' => $service, 'targetChannel' => $channel, 'replyChannel' => is_string($replyChannel) ? $replyChannel : null, 'withoutReply' => ($edge->attributes['withoutReply'] ?? false) === true];
            }
        }

        return $sent;
    }

    /**
     * @return list<array{target: FlowNode, handler: FlowNode, routingKey: string, replies: bool}>
     */
    public function distributedMessageReceivers(): array
    {
        $receivers = [];
        foreach ($this->graph->edgesOfKind(FlowEdgeKind::DISTRIBUTES) as $distributes) {
            $channel = $this->graph->node($distributes->to);
            if ($channel->kind !== FlowNodeKind::CHANNEL) {
                continue;
            }
            foreach ($this->graph->edgesOfKind(FlowEdgeKind::INPUT, from: $channel->id) as $input) {
                $handler = $this->graph->node($input->to);
                $receivers[] = ['target' => $handler, 'handler' => $handler, 'routingKey' => $channel->label, 'replies' => $this->replies($handler)];
            }
        }
        foreach ($this->distributedReceivers() as $received) {
            if ($received['node']->kind !== FlowNodeKind::COMMAND) {
                continue;
            }
            foreach ($this->graph->edgesOfKind(FlowEdgeKind::ROUTED_TO, from: $received['node']->id) as $routed) {
                $handler = $this->graph->node($routed->to);
                $receivers[] = ['target' => $received['node'], 'handler' => $handler, 'routingKey' => $received['routingKey'], 'replies' => $this->replies($handler)];
            }
        }

        return $receivers;
    }

    public function replyTargetOf(FlowNode $sendingHandler, ?string $replyChannel): string
    {
        if ($replyChannel === null) {
            return $sendingHandler->id;
        }
        if ($this->graph->hasNode('channel:' . $replyChannel)) {
            return 'channel:' . $replyChannel;
        }
        $command = 'message:' . $replyChannel;
        if ($this->graph->hasNode($command) && $this->graph->node($command)->kind === FlowNodeKind::COMMAND && $this->graph->edgesOfKind(FlowEdgeKind::ROUTED_TO, from: $command) !== []) {
            return $command;
        }

        return $sendingHandler->id;
    }

    private function replies(FlowNode $handler): bool
    {
        foreach ($this->graph->edgesOfKind(FlowEdgeKind::SENDS_TO, from: $handler->id) as $edge) {
            if (($edge->attributes['via'] ?? null) === 'replyRoutingKey') {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    public function targetServicesSentTo(): array
    {
        $targets = array_map(fn (array $sent) => $sent['targetService'], $this->sentCommands());
        foreach ($this->graph->edgesOfKind(FlowEdgeKind::SENDS_TO) as $edge) {
            $target = $edge->attributes['targetService'] ?? null;
            if (is_string($target) && $this->graph->node($edge->to)->kind === FlowNodeKind::DISTRIBUTED_BUS) {
                $targets[] = $target;
            }
        }

        return array_values(array_unique($targets));
    }

    /**
     * @return list<array{node: FlowNode, routingKey: string}>
     */
    public function publishedEvents(): array
    {
        $published = [];
        foreach ($this->graph->nodesOfKind(FlowNodeKind::EVENT) as $node) {
            if (($node->attributes['targetService'] ?? null) === null && $this->sendsToDistributedBus($node)) {
                $published[] = ['node' => $node, 'routingKey' => self::routingKeyOf($node)];
            }
        }

        return $published;
    }

    /**
     * @return list<array{node: FlowNode, routingKey: string}>
     */
    public function distributedReceivers(): array
    {
        $receivers = [];
        foreach ($this->graph->nodesOfKind(FlowNodeKind::COMMAND, FlowNodeKind::EVENT) as $node) {
            foreach ($this->graph->edgesOfKind(FlowEdgeKind::DISTRIBUTES, to: $node->id) as $edge) {
                if ($this->graph->node($edge->from)->kind === FlowNodeKind::DISTRIBUTED_BUS) {
                    $receivers[] = ['node' => $node, 'routingKey' => self::routingKeyOf($node)];
                    break;
                }
            }
        }

        return $receivers;
    }

    /**
     * @return array<string, string>
     */
    public function commandMappings(): array
    {
        $mappings = [];
        foreach ($this->serviceMaps as $serviceMap) {
            $mappings = [...$mappings, ...($serviceMap['commandMapping'] ?? [])];
        }

        return $mappings;
    }

    /**
     * @return list<array{channel: string, subscriptionKeys: list<string>, excludePublishingServices: list<string>, includePublishingServices: list<string>}>
     */
    public function eventSubscriptions(): array
    {
        $subscriptions = [];
        foreach ($this->serviceMaps as $serviceMap) {
            foreach ($serviceMap['eventSubscriptions'] ?? [] as $subscription) {
                $subscriptions[] = [
                    'channel' => $subscription['channel'],
                    'subscriptionKeys' => $subscription['subscriptionKeys'],
                    'excludePublishingServices' => $subscription['excludePublishingServices'] ?? [],
                    'includePublishingServices' => $subscription['includePublishingServices'] ?? [],
                ];
            }
        }

        return $subscriptions;
    }

    public function publishesToChannel(string $routingKey, string $channel): bool
    {
        foreach ($this->eventSubscriptions() as $subscription) {
            if ($subscription['channel'] === $channel && self::subscriptionAccepts($subscription, $this->name, $routingKey)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array{channel: string, subscriptionKeys: list<string>, excludePublishingServices: list<string>, includePublishingServices: list<string>} $subscription
     */
    public static function subscriptionAccepts(array $subscription, string $publishingService, string $routingKey): bool
    {
        $included = $subscription['includePublishingServices'] === [] || in_array($publishingService, $subscription['includePublishingServices'], true);
        $excluded = in_array($publishingService, $subscription['excludePublishingServices'], true);

        return $included && ! $excluded && self::anyKeyMatches($subscription['subscriptionKeys'], $routingKey);
    }

    /**
     * @param list<string> $patterns
     */
    private static function anyKeyMatches(array $patterns, string $routingKey): bool
    {
        foreach ($patterns as $pattern) {
            if (RoutingKeyPattern::matches($pattern, $routingKey)) {
                return true;
            }
        }

        return false;
    }

    private function sendsToDistributedBus(FlowNode $message): bool
    {
        foreach ($this->graph->edgesOfKind(FlowEdgeKind::SENDS_TO, from: $message->id) as $edge) {
            if ($this->graph->node($edge->to)->kind === FlowNodeKind::DISTRIBUTED_BUS) {
                return true;
            }
        }

        return false;
    }
}
