<?php

declare(strict_types=1);

namespace App\Graph;

use Ecotone\Api\Messaging\Flow\FlowEdgeKind;
use Ecotone\Api\Messaging\Flow\FlowNode;
use Ecotone\Api\Messaging\Flow\FlowNodeKind;
use Ecotone\Api\Messaging\Flow\MessageFlowGraph;

final class CatalogueEntities
{
    public const AGGREGATE = 'aggregate';
    public const PROJECTION = 'projection';

    /**
     * @param list<ServiceFlow> $flows
     * @return list<array{service: string, kind: string, name: string, nodeId: string, greyed: bool, eventSourced: bool, commands: list<string>, events: list<string>, queries: list<string>, streams: list<string>}>
     */
    public static function of(array $flows, string $query, ?ServiceScopeFilter $scope = null): array
    {
        $entities = [];
        foreach ($flows as $flow) {
            if ($scope !== null && ! in_array($flow->name, $scope->visible(), true)) {
                continue;
            }
            $greyed = $scope?->isGreyed($flow->name) === true;
            foreach ($flow->graph->nodesOfKind(FlowNodeKind::AGGREGATE, FlowNodeKind::PROJECTION) as $owner) {
                $entity = self::entityOf($flow, $owner, $greyed);
                if (self::matches($entity, $query)) {
                    $entities[] = $entity;
                }
            }
        }
        usort($entities, static fn (array $a, array $b): int => [$a['greyed'], $a['service'], $a['kind'], mb_strtolower($a['name'])] <=> [$b['greyed'], $b['service'], $b['kind'], mb_strtolower($b['name'])]);

        return $entities;
    }

    /**
     * @return array{service: string, kind: string, name: string, nodeId: string, greyed: bool, eventSourced: bool, commands: list<string>, events: list<string>, queries: list<string>, streams: list<string>}
     */
    private static function entityOf(ServiceFlow $flow, FlowNode $owner, bool $greyed): array
    {
        $graph = $flow->graph;
        $handled = ['command' => [], 'event' => [], 'query' => []];
        $recorded = [];
        foreach ($graph->nodes() as $handler) {
            if (($handler->attributes['owner'] ?? null) !== $owner->id) {
                continue;
            }
            foreach ($graph->edgesOfKind(FlowEdgeKind::ROUTED_TO, to: $handler->id) as $routed) {
                $message = $graph->node($routed->from);
                if (isset($handled[$message->kind->value])) {
                    $handled[$message->kind->value][] = self::shortName(ServiceFlow::routingKeyOf($message));
                }
            }
            foreach ($graph->edgesOfKind(FlowEdgeKind::EMITS, from: $handler->id) as $emitted) {
                $recorded[] = self::shortName(ServiceFlow::routingKeyOf($graph->node($emitted->to)));
            }
        }
        foreach ($graph->edgesOfKind(FlowEdgeKind::APPLIES, from: $owner->id) as $applied) {
            $recorded[] = self::shortName(ServiceFlow::routingKeyOf($graph->node($applied->to)));
        }
        $isProjection = $owner->kind === FlowNodeKind::PROJECTION;

        return [
            'service' => $flow->name,
            'kind' => $isProjection ? self::PROJECTION : self::AGGREGATE,
            'name' => $owner->label,
            'nodeId' => $owner->id,
            'greyed' => $greyed,
            'eventSourced' => ($owner->attributes['eventSourced'] ?? false) === true,
            'commands' => self::distinct($handled['command']),
            'events' => self::distinct($isProjection ? $handled['event'] : $recorded),
            'queries' => self::distinct($handled['query']),
            'streams' => $isProjection ? self::streamsOf($owner, $graph) : [],
        ];
    }

    /**
     * @return list<string>
     */
    private static function streamsOf(FlowNode $projection, MessageFlowGraph $graph): array
    {
        $streams = [];
        foreach (['fromStreams', 'fromAggregateStreams', 'fromTags'] as $source) {
            foreach (is_array($projection->attributes[$source] ?? null) ? $projection->attributes[$source] : [] as $name) {
                if (is_string($name)) {
                    $streams[] = $source === 'fromAggregateStreams' && $graph->hasNode('aggregate:' . $name) ? $graph->node('aggregate:' . $name)->label : self::shortName($name);
                }
            }
        }

        return self::distinct($streams);
    }

    private static function shortName(string $name): string
    {
        $separator = strrpos($name, '\\');

        return $separator === false ? $name : substr($name, $separator + 1);
    }

    /**
     * @param list<string> $names
     * @return list<string>
     */
    private static function distinct(array $names): array
    {
        $names = array_values(array_unique($names));
        sort($names);

        return $names;
    }

    /**
     * @param array{service: string, name: string, commands: list<string>, events: list<string>, queries: list<string>, streams: list<string>} $entity
     */
    private static function matches(array $entity, string $query): bool
    {
        $needle = mb_strtolower(trim($query));
        if ($needle === '') {
            return true;
        }
        foreach ([$entity['service'], $entity['name'], ...$entity['commands'], ...$entity['events'], ...$entity['queries'], ...$entity['streams']] as $haystack) {
            if (str_contains(mb_strtolower($haystack), $needle)) {
                return true;
            }
        }

        return false;
    }
}
