<?php

declare(strict_types=1);

namespace App\Controller;

use App\DeadLetter\DeadLetterOverview;
use App\DeadLetter\FailedMessage;
use App\Graph\DiagramNode;
use App\Graph\DistributedMessages;
use App\Graph\FlowFocus;
use App\Graph\GraphLayers;
use App\Graph\MalformedFlowParameter;
use App\Graph\ServiceFlow;
use App\Graph\ServiceFlows;
use App\Graph\ServiceScopeFilter;
use App\Graph\ShortLabel;
use App\Graph\StitchedFlowGraph;
use App\Graph\TraceHighlight;
use App\Snapshot\Snapshots;
use App\Trace\TraceLoader;
use App\Ui\FlowGraphSummary;
use App\Ui\Status;
use App\Ui\TraceSteps;
use Ecotone\Api\Messaging\Flow\FlowEdgeKind;
use Ecotone\Api\Messaging\Flow\FlowNode;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class FlowGraphController extends AbstractController
{
    private const NEAREST_STEPS = 5;

    private const OVERVIEW_ABOVE_SERVICES = 6;

    public function __construct(
        private readonly Snapshots $snapshots,
        private readonly TraceLoader $traces,
        #[Autowire(param: 'pulse.graph_default_node_limit')] private readonly int $defaultNodeLimit,
        #[Autowire(param: 'pulse.graph_start_point_limit')] private readonly int $startPointLimit,
    ) {
    }

    #[Route('/flow', name: 'flow_graph', methods: ['GET'])]
    public function flowGraph(Request $request): Response
    {
        return $this->graph($request, route: 'flow_graph', template: 'graph/flow.html.twig');
    }

    #[Route('/flow/graph', name: 'flow_graph_alone', methods: ['GET'])]
    public function flowGraphAlone(Request $request): Response
    {
        return $this->graph($request, route: 'flow_graph_alone', template: 'graph/flow_alone.html.twig');
    }

    private function graph(Request $request, string $route, string $template): Response
    {
        $snapshots = $this->snapshots->viewAndRequestStale();
        $serviceFlows = ServiceFlows::of($snapshots);
        $traceId = trim($this->oneOf($request, 'trace'));
        $traceView = $traceId === '' ? null : $this->traces->load($traceId, $snapshots);
        $flows = $serviceFlows->flows;
        $wholePath = $this->oneOf($request, 'path') === 'whole';
        $focus = $this->focusOf(flows: $flows, requested: $this->oneOf($request, 'focus'), wholePath: $wholePath);
        $failedRequested = $this->oneOf($request, 'failed');
        [$failed, $failedNotice] = $this->failedMessageOf($flows, $failedRequested);
        $asked = GraphLayers::asked(channels: $this->oneOf($request, 'channels'), queries: $this->oneOf($request, 'queries'), fold: $this->oneOf($request, 'fold'));
        $channelsAsked = $asked->channels;
        $queriesAsked = $asked->queries;
        $available = array_map(fn (ServiceFlow $flow) => $flow->name, $flows);
        $traceOf = static fn (GraphLayers $drawn, array $drawnServices): ?TraceHighlight => $traceView === null ? null : TraceHighlight::of(traceId: $traceId, trace: $traceView->trace, flows: $flows, drawnAs: StitchedFlowGraph::drawnAs(flows: $flows, layers: $drawn, shownServices: $drawnServices));
        $queriesReason = match (true) {
            $queriesAsked => null,
            $focus?->onlyQueries === true => $focus->class === null ? 'a query is followed' : 'the followed class handles only queries',
            $traceOf($asked->orShowing(channels: false, queries: true), $available)?->passesAQuery($flows) === true => 'the trace passed a query',
            default => null,
        };
        $layers = $asked->orShowing(channels: $focus?->node !== null && StitchedFlowGraph::isPlumbing($focus->node), queries: $queriesReason !== null);
        $highlight = $traceOf($layers, $available);
        $scope = ServiceScopeFilter::of($flows, $this->oneOf($request, 'service'));
        $requested = $scope->isNarrowed() ? [$scope->selected] : $this->listOf($request, 'services');
        $totalNodes = array_sum(array_map(fn (ServiceFlow $flow) => count($flow->graph->nodes()), $flows));
        $crossed = $highlight === null ? [] : array_values(array_intersect($available, $highlight->services));
        $narrowedByTrace = $requested === [] && $crossed !== [];
        $view = $this->oneOf($request, 'view');
        if ($focus !== null && $this->listOf($request, 'services') !== []) {
            throw MalformedFlowParameter::focusOverriding($this->oneOf($request, 'focus'), 'services[]', 'services[]', 'the services');
        }
        if ($focus !== null && $view !== '') {
            throw MalformedFlowParameter::focusOverriding($this->oneOf($request, 'focus'), 'view=' . $view, 'view', 'the view');
        }
        $crossedNodes = array_sum(array_map(fn (ServiceFlow $flow) => in_array($flow->name, $crossed, true) ? count($flow->graph->nodes()) : 0, $flows));
        $collapseRetired = $request->query->has('collapse');
        $overview = $focus === null && ! $collapseRetired && $requested === [] && $view !== 'detail' && match (true) {
            $view === 'overview' => true,
            $narrowedByTrace => $crossedNodes > $this->defaultNodeLimit,
            default => count($available) > self::OVERVIEW_ABOVE_SERVICES || ($totalNodes > $this->defaultNodeLimit && count($available) > 1),
        };
        $shown = match (true) {
            $focus !== null => array_values(array_intersect($available, $focus->services())),
            $narrowedByTrace && ! $overview => $crossed,
            $requested === [] => $available,
            default => array_values(array_intersect($available, $requested)),
        };
        $highlight = $traceOf($layers, $shown);

        $carried = array_filter(['failed' => $failedRequested, 'trace' => $traceId, 'service' => $scope->selected, 'channels' => $channelsAsked ? 'show' : '', 'queries' => $queriesAsked ? 'show' : '']);
        $find = trim($this->oneOf($request, 'find'));
        $found = $find === '' ? [] : $this->found(flows: $flows, find: $find, carried: $carried, route: $route);
        if (count($found) === 1) {
            return $this->redirect($found[0]['href']);
        }

        $nodes = $overview ? StitchedFlowGraph::overviewDetails($flows) : StitchedFlowGraph::nodeDetails(flows: $flows, shownServices: $shown, focus: $focus, layers: $layers);
        $nodes = array_map(fn (array $node): array => [...$node, 'href' => match (true) {
            $overview => $this->serviceUrl(service: $node['service'], traceId: $traceId, shown: $carried, route: $route),
            isset($node['node']) => $this->focusUrl(service: $node['service'], nodeId: $node['node'], carried: $carried, route: $route),
            isset($node['class']) => $this->focusUrl(service: $node['service'], nodeId: FlowFocus::CLASS_PREFIX . $node['class'], carried: $carried, route: $route),
            default => $this->generateUrl('dead_letters', ['service' => $node['service']]),
        }], $nodes);

        $described = array_values(array_intersect($shown, [$scope->selected]));
        $summary = FlowGraphSummary::of($flows, $described === [] ? $shown : $described, $highlight, $traceView !== null && $traceView->trace->isEmpty(), $traceView?->waiting ?? false);
        $findings = array_map(fn (array $finding): array => [
            'kind' => $finding['kind'],
            'status' => $finding['status'],
            'text' => $finding['text'],
            'where' => $finding['where'],
            'evidence' => $finding['evidence'],
            'concept' => $finding['concept'],
            'action' => ['label' => 'Follow ' . $finding['follow']['label'], 'href' => $this->focusUrl(service: $finding['follow']['service'], nodeId: $finding['follow']['node'], carried: $carried, route: $route)],
            'secondary' => $finding['kind'] === 'trace-failed' ? ['label' => 'Open the trace', 'href' => $this->generateUrl('trace_detail', ['traceId' => $traceId])] : null,
        ], $summary->findings);

        if ($failed !== null) {
            array_unshift($findings, [
                'kind' => 'failed-message',
                'status' => Status::Error,
                'text' => $failed->sentence(),
                'where' => [['label' => $failed->scope], ['label' => ShortLabel::of($failed->handler->label), 'title' => $failed->handler->label]],
                'evidence' => 'Red marks the handler that threw, read from the stack trace and headers of the failed message. The nodes around it are what can lead to it and what it can cause, not the steps of this one run.',
                'concept' => 'dead-letter',
                'action' => ['label' => 'Open the failed message', 'href' => $this->generateUrl('dead_letter', ['service' => $failed->scope, 'messageId' => $failed->messageId])],
                'secondary' => $focus === null ? ['label' => 'Follow ' . ShortLabel::of($failed->handler->label), 'href' => $this->focusUrl(service: $failed->service, nodeId: $failed->handler->id, carried: $carried, route: $route)] : null,
            ]);
        }

        $doubts = array_values(array_filter($findings, static fn (array $finding): bool => $finding['status'] === Status::Info));

        $diagram = ($overview ? StitchedFlowGraph::overview($flows, $highlight, $failed) : StitchedFlowGraph::diagram(flows: $flows, shownServices: $shown, highlight: $highlight, scope: $scope, focus: $focus, layers: $layers, failed: $failed))->linked($nodes, array_combine($available, array_map(fn (string $service): string => $this->serviceUrl(service: $service, traceId: $traceId, shown: $carried, route: $route), $available)));

        $sameNode = $focus === null ? null : $this->drawnInTheFollowedNode($focus, $flows);
        $apartFromTheFollowedNode = static fn (array $steps): array => array_values(array_filter($steps, static fn (array $step): bool => $sameNode === null || $step['service'] !== $sameNode['service'] || $step['node']->id !== $sameNode['node']->id));

        return $this->render($template, [
            'summary' => $summary,
            'findings' => array_values(array_filter($findings, static fn (array $finding): bool => $finding['status'] !== Status::Info)),
            'doubts' => $doubts,
            'scope' => $scope,
            'find' => $find,
            'carried' => $carried,
            'found' => $found,
            'nodeNames' => $this->nodeNamesOf($flows),
            'laneNotes' => array_reduce($flows, static fn (array $notes, ServiceFlow $flow): array => $flow->isStale() ? [...$notes, $flow->name => 'stale, last answer ' . $flow->ageSeconds . ' s ago'] : $notes, []),
            'focus' => $focus === null ? null : [
                'label' => ShortLabel::of($focus->label),
                'parameter' => $focus->service . ':' . $focus->nodeId,
                'service' => $focus->service,
                'node' => $focus->node?->id,
                'clearUrl' => $this->generateUrl($route, $carried),
                'wholePath' => $wholePath,
                'depth' => self::NEAREST_STEPS,
                'wholePathUrl' => $this->generateUrl($route, ['focus' => $focus->service . ':' . $focus->nodeId, 'path' => 'whole', ...$carried]),
                'nearestStepsUrl' => $this->focusUrl(service: $focus->service, nodeId: $focus->nodeId, carried: $carried, route: $route),
                'sameNode' => $sameNode === null ? null : [...$this->stepsOf(steps: [$sameNode], flows: $flows, carried: $carried, route: $route, loopingThrough: [])[0], 'isHandler' => $sameNode['node']->kind->isHandler()],
                'upstream' => $this->stepsOf(steps: $this->drawnSteps(steps: $apartFromTheFollowedNode($focus->upstream), flows: $flows, layers: $layers, shown: $shown), flows: $flows, carried: $carried, route: $route, loopingThrough: $this->drawnSteps(steps: $focus->downstream, flows: $flows, layers: $layers, shown: $shown)),
                'downstream' => $this->stepsOf(steps: $this->drawnSteps(steps: $apartFromTheFollowedNode($focus->downstream), flows: $flows, layers: $layers, shown: $shown), flows: $flows, carried: $carried, route: $route, loopingThrough: $this->drawnSteps(steps: $focus->upstream, flows: $flows, layers: $layers, shown: $shown)),
            ],
            'overview' => $overview,
            'nodes' => $nodes,
            'overviewUrl' => $this->generateUrl($route, array_filter(['view' => 'overview', 'failed' => $failedRequested, 'trace' => $traceId])),
            'detailUrl' => $this->generateUrl($route, array_filter(['view' => 'detail', 'failed' => $failedRequested, 'trace' => $traceId])),
            'services' => $available,
            'shown' => $shown,
            'collapseRetired' => $collapseRetired,
            'showChannels' => $layers->channels,
            'showQueries' => $layers->queries,
            'queriesAsked' => $queriesAsked,
            'queriesReason' => $queriesReason,
            'queriesUrl' => $this->generateUrl($route, array_filter([...$request->query->all(), 'queries' => $queriesAsked ? '' : 'show'])),
            'channelsAsked' => $channelsAsked,
            'aloneUrl' => $this->generateUrl('flow_graph_alone', $request->query->all()),
            'withinPulseUrl' => $this->generateUrl('flow_graph', $request->query->all()),
            'channelsUrl' => $this->generateUrl($route, array_filter([...$request->query->all(), 'fold' => '', 'channels' => $channelsAsked ? '' : 'show'])),
            'notices' => $failedNotice === null ? $serviceFlows->notices : [$failedNotice, ...$serviceFlows->notices],
            'startingPoints' => $focus === null && $traceId === '' && ! $overview && $view !== 'detail' && count($diagram->nodes) > $this->startPointLimit
                ? $diagram->startingPoints()
                : [],
            'diagram' => $diagram,
            'trace' => $highlight,
            'traceSteps' => $highlight === null || $traceView === null || $traceView->trace->isEmpty() ? null : TraceSteps::of($traceView->trace, $highlight, $diagram),
            'traceStates' => $traceView?->states ?? [],
            'traceEmpty' => $traceView !== null && $traceView->trace->isEmpty(),
            'waiting' => $traceView?->waiting ?? false,
        ]);
    }

    /**
     * @param list<ServiceFlow> $flows
     * @return array{?FailedMessage, array{kind: string, message: string, calm: bool}|null}
     */
    private function failedMessageOf(array $flows, string $requested): array
    {
        if ($requested === '') {
            return [null, null];
        }
        [$scope, $messageId] = explode(':', $requested, 2) + [1 => ''];
        if ($scope === '' || $messageId === '') {
            throw MalformedFlowParameter::failedWithoutServiceAndMessage($requested);
        }
        $entry = DeadLetterOverview::entry(snapshots: $this->snapshots->scopes(), service: $scope, messageId: $messageId);
        if ($entry === null) {
            return [null, ['kind' => 'failed-message-gone', 'message' => sprintf('Failed message "%s" of %s is not among the latest 100 Pulse lists, so no handler is marked: it was replayed or deleted, or newer failures pushed it out.', $messageId, $scope), 'calm' => false]];
        }
        $failed = FailedMessage::of(flows: $flows, scope: $scope, entry: $entry);

        return [$failed, $failed !== null ? null : ['kind' => 'failed-handler-unknown', 'message' => sprintf('The handler that failed on message "%s" of %s is not marked: its stack trace and headers name no single handler of the flow graph %s reported.', $messageId, $scope, $scope), 'calm' => false]];
    }

    /**
     * @param list<ServiceFlow> $flows
     */
    private function focusOf(array $flows, string $requested, bool $wholePath): ?FlowFocus
    {
        if ($requested === '') {
            return null;
        }
        [$service, $nodeId] = explode(':', $requested, 2) + [1 => ''];
        if ($service === '' || $nodeId === '') {
            throw MalformedFlowParameter::focusWithoutServiceAndNode($requested);
        }

        return $wholePath ? FlowFocus::of(flows: $flows, service: $service, nodeId: $nodeId) : FlowFocus::neighbourhood(flows: $flows, service: $service, nodeId: $nodeId, hops: self::NEAREST_STEPS);
    }

    /**
     * @param list<array{service: string, node: FlowNode, distance?: int}> $steps
     * @param list<ServiceFlow> $flows
     * @param array<string, string|list<string>> $carried
     * @param list<array{service: string, node: FlowNode, distance?: int}> $loopingThrough
     * @return list<array{label: string, kind: string, service: string, async: ?string, distance: ?int, loops: bool, href: string}>
     */
    private function stepsOf(array $steps, array $flows, array $carried, string $route, array $loopingThrough): array
    {
        $onTheOtherSide = array_map(static fn (array $step): string => $step['service'] . ':' . $step['node']->id, $loopingThrough);
        $byName = [];
        $drawnWith = [];
        foreach ($flows as $flow) {
            $byName[$flow->name] = $flow;
            foreach (StitchedFlowGraph::mergedIntoHandlers(flow: $flow, focus: null) as $messageId => $handlerId) {
                $drawnWith[$flow->name . ':' . $messageId] = $flow->name . ':' . $handlerId;
                $drawnWith[$flow->name . ':' . $handlerId] = $flow->name . ':' . $messageId;
            }
        }

        return array_map(fn (array $step): array => [
            'label' => ShortLabel::of($step['node']->label),
            'kind' => DiagramNode::kindLabelOf(DistributedMessages::kindOf($byName[$step['service']], $step['node']) ?? $step['node']->kind->value),
            'service' => $step['service'],
            'distance' => $step['distance'] ?? null,
            'async' => self::channelRunning($byName[$step['service']], $step['node']),
            'loops' => in_array($step['service'] . ':' . $step['node']->id, $onTheOtherSide, true) || in_array($drawnWith[$step['service'] . ':' . $step['node']->id] ?? null, $onTheOtherSide, true),
            'href' => $this->focusUrl(service: $step['service'], nodeId: $step['node']->id, carried: $carried, route: $route),
        ], $steps);
    }

    /**
     * @param list<ServiceFlow> $flows
     * @return array{service: string, node: FlowNode}|null
     */
    private function drawnInTheFollowedNode(FlowFocus $focus, array $flows): ?array
    {
        foreach ($flows as $flow) {
            if ($flow->name !== $focus->service || $focus->node === null) {
                continue;
            }
            foreach (StitchedFlowGraph::mergedIntoHandlers(flow: $flow, focus: $focus) as $messageId => $handlerId) {
                if ($messageId === $focus->node->id || $handlerId === $focus->node->id) {
                    return ['service' => $flow->name, 'node' => $flow->graph->node($messageId === $focus->node->id ? $handlerId : $messageId)];
                }
            }
        }

        return null;
    }

    private static function channelRunning(ServiceFlow $flow, FlowNode $step): ?string
    {
        $channels = $step->kind->isHandler() ? $flow->graph->edgesOfKind(FlowEdgeKind::ASYNCHRONOUS, to: $step->id) : [];

        return $channels === [] ? null : $flow->graph->node($channels[0]->from)->label;
    }

    /**
     * @param list<array{service: string, node: FlowNode, distance?: int}> $steps
     * @param list<ServiceFlow> $flows
     * @param list<string> $shown
     * @return list<array{service: string, node: FlowNode, distance?: int}>
     */
    private function drawnSteps(array $steps, array $flows, GraphLayers $layers, array $shown): array
    {
        $byName = [];
        foreach ($flows as $flow) {
            $byName[$flow->name] = $flow;
        }

        $distributed = DistributedMessages::of(flows: $flows, shownServices: $shown, layers: $layers);

        return array_values(array_filter($steps, static fn (array $step): bool => ! $layers->hides($byName[$step['service']], $step['node']) && ! $distributed->isDrawnThroughAnotherNode($step['service'], $step['node']->id)));
    }

    /**
     * @param array<string, string|list<string>> $carried
     */
    private function focusUrl(string $service, string $nodeId, array $carried, string $route): string
    {
        return $this->generateUrl($route, ['focus' => $service . ':' . $nodeId, ...$carried]);
    }

    /**
     * @param list<ServiceFlow> $flows
     * @param array<string, string|list<string>> $carried
     * @return list<array{label: string, kind: string, service: string, async: ?string, distance: ?int, href: string}>
     */
    private function found(array $flows, string $find, array $carried, string $route): array
    {
        $exact = [];
        $containing = [];
        foreach ($flows as $flow) {
            foreach ($flow->graph->nodes() as $node) {
                if (mb_strtolower(ShortLabel::of($node->label)) === mb_strtolower($find) || mb_strtolower($node->label) === mb_strtolower($find)) {
                    $exact[] = ['service' => $flow->name, 'node' => $node];
                } elseif (mb_stripos(ShortLabel::of($node->label), $find) !== false || mb_stripos($node->label, $find) !== false) {
                    $containing[] = ['service' => $flow->name, 'node' => $node];
                }
            }
        }
        $steps = $this->stepsOf(steps: $exact === [] ? $containing : $exact, flows: $flows, carried: $carried, route: $route, loopingThrough: []);
        usort($steps, fn (array $one, array $other): int => [$one['label'], $one['service']] <=> [$other['label'], $other['service']]);

        return $steps;
    }

    /**
     * @param list<ServiceFlow> $flows
     * @return list<string>
     */
    private function nodeNamesOf(array $flows): array
    {
        $names = [];
        foreach ($flows as $flow) {
            foreach ($flow->graph->nodes() as $node) {
                $names[ShortLabel::of($node->label)] = true;
            }
        }
        $names = array_keys($names);
        sort($names);

        return array_map('strval', $names);
    }

    /**
     * @param array<string, string|list<string>> $shown
     */
    private function serviceUrl(string $service, string $traceId, array $shown, string $route): string
    {
        return $this->generateUrl($route, array_filter(['service' => $service, 'failed' => $shown['failed'] ?? '', 'trace' => $traceId, 'channels' => $shown['channels'] ?? '', 'queries' => $shown['queries'] ?? '']));
    }

    private function oneOf(Request $request, string $name): string
    {
        $value = $request->query->all()[$name] ?? '';
        if (is_array($value)) {
            throw MalformedFlowParameter::oneValueGivenAList($name);
        }

        return (string) $value;
    }

    /**
     * @return list<string>
     */
    private function listOf(Request $request, string $name): array
    {
        $values = $request->query->all()[$name] ?? [];
        if (! is_array($values)) {
            throw MalformedFlowParameter::listGivenOneValue($name, (string) $values);
        }
        $list = [];
        foreach ($values as $value) {
            if (is_array($value)) {
                throw MalformedFlowParameter::listHoldingAList($name, (string) (array_values(array_filter($value, 'is_string'))[0] ?? '{service}'));
            }
            if ((string) $value === '') {
                throw MalformedFlowParameter::listHoldingAnEmptyValue($name);
            }
            $list[] = (string) $value;
        }

        return $list;
    }
}
