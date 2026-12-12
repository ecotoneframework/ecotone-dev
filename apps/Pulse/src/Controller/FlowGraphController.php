<?php

declare(strict_types=1);

namespace App\Controller;

use App\Graph\FlowFocus;
use App\Graph\MalformedFlowParameter;
use App\Graph\ServiceFlow;
use App\Graph\ServiceFlows;
use App\Graph\ServiceScopeFilter;
use App\Graph\ShortLabel;
use App\Graph\StitchedFlowGraph;
use App\Graph\TraceHighlight;
use App\Graph\UnknownChannelsChoice;
use App\Graph\UnknownCollapse;
use App\Graph\UnknownFold;
use App\Snapshot\Snapshots;
use App\Trace\TraceLoader;
use App\Ui\FlowGraphSummary;
use App\Ui\Status;
use App\Ui\TraceSteps;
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
    ) {
    }

    #[Route('/flow', name: 'flow_graph', methods: ['GET'])]
    public function flowGraph(Request $request): Response
    {
        $snapshots = $this->snapshots->viewAndRequestStale();
        $serviceFlows = ServiceFlows::of($snapshots);
        $traceId = trim($this->oneOf($request, 'trace'));
        $traceView = $traceId === '' ? null : $this->traces->load($traceId, $snapshots);
        $flows = $serviceFlows->flows;
        $wholePath = $this->oneOf($request, 'path') === 'whole';
        $focus = $this->focusOf($flows, $this->oneOf($request, 'focus'), $wholePath);
        $channelsAsked = $this->asksForChannels($this->oneOf($request, 'channels'), $this->oneOf($request, 'fold'));
        $showChannels = $channelsAsked || ($focus?->node !== null && StitchedFlowGraph::isPlumbing($focus->node));
        $highlight = $traceView === null ? null : TraceHighlight::of($traceId, $traceView->trace, $flows, StitchedFlowGraph::drawnAs($flows, $showChannels));
        $available = array_map(fn (ServiceFlow $flow) => $flow->name, $flows);
        $scope = ServiceScopeFilter::of($flows, $this->oneOf($request, 'service'));
        $requested = $scope->isNarrowed() ? $scope->visible() : $this->listOf($request, 'services');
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
        $collapsed = $this->collapsedOf($available, $this->listOf($request, 'collapse'));
        $crossedNodes = array_sum(array_map(fn (ServiceFlow $flow) => in_array($flow->name, $crossed, true) ? count($flow->graph->nodes()) : 0, $flows));
        $overview = $focus === null && $collapsed === [] && $requested === [] && $view !== 'detail' && match (true) {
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

        $carried = array_filter(['trace' => $traceId, 'service' => $scope->selected, 'collapse' => $collapsed, 'channels' => $channelsAsked ? 'show' : '']);
        $find = trim($this->oneOf($request, 'find'));
        $found = $find === '' ? [] : $this->found($flows, $find, $carried);
        if (count($found) === 1) {
            return $this->redirect($found[0]['href']);
        }

        $nodes = $overview ? StitchedFlowGraph::overviewDetails($flows) : StitchedFlowGraph::nodeDetails($flows, $shown, $focus, $collapsed);
        $nodes = array_map(fn (array $node): array => [...$node, 'href' => match (true) {
            $overview => $this->generateUrl('flow_graph', array_filter(['trace' => $traceId, 'channels' => $channelsAsked ? 'show' : '', 'collapse' => array_values(array_diff($available, [$node['service']]))])),
            isset($node['collapsed']) => $this->collapseUrl($request, $collapsed, $node['service']),
            isset($node['node']) => $this->focusUrl($node['service'], $node['node'], $carried),
            isset($node['class']) => $this->focusUrl($node['service'], FlowFocus::CLASS_PREFIX . $node['class'], $carried),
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
            'action' => ['label' => 'Follow ' . $finding['follow']['label'], 'href' => $this->focusUrl($finding['follow']['service'], $finding['follow']['node'], $carried)],
            'secondary' => $finding['kind'] === 'trace-failed' ? ['label' => 'Open the trace', 'href' => $this->generateUrl('trace_detail', ['traceId' => $traceId])] : null,
        ], $summary->findings);

        $doubts = array_values(array_filter($findings, static fn (array $finding): bool => $finding['status'] === Status::Info));

        $collapsible = array_values(array_filter($available, static fn (string $service): bool => in_array($service, $shown, true) || in_array($service, $collapsed, true)));
        $diagram = ($overview ? StitchedFlowGraph::overview($flows, $highlight) : StitchedFlowGraph::diagram($flows, $shown, $highlight, $scope, $focus, $collapsed, $showChannels))->linked($nodes);

        return $this->render('graph/flow.html.twig', [
            'summary' => $summary,
            'findings' => array_values(array_filter($findings, static fn (array $finding): bool => $finding['status'] !== Status::Info)),
            'doubts' => $doubts,
            'scope' => $scope,
            'find' => $find,
            'carried' => $carried,
            'found' => $found,
            'nodeNames' => $this->nodeNamesOf($flows),
            'focus' => $focus === null ? null : [
                'label' => ShortLabel::of($focus->label),
                'parameter' => $focus->service . ':' . $focus->nodeId,
                'service' => $focus->service,
                'node' => $focus->node?->id,
                'clearUrl' => $this->generateUrl('flow_graph', $carried),
                'wholePath' => $wholePath,
                'depth' => self::NEAREST_STEPS,
                'wholePathUrl' => $this->generateUrl('flow_graph', ['focus' => $focus->service . ':' . $focus->nodeId, 'path' => 'whole', ...$carried]),
                'nearestStepsUrl' => $this->focusUrl($focus->service, $focus->nodeId, $carried),
                'upstream' => $this->stepsOf($this->drawnSteps($focus->upstream, $showChannels), $carried),
                'downstream' => $this->stepsOf($this->drawnSteps($focus->downstream, $showChannels), $carried),
            ],
            'overview' => $overview,
            'nodes' => $nodes,
            'overviewUrl' => $this->generateUrl('flow_graph', array_filter(['view' => 'overview', 'trace' => $traceId])),
            'detailUrl' => $this->generateUrl('flow_graph', array_filter(['view' => 'detail', 'trace' => $traceId])),
            'services' => $available,
            'shown' => $shown,
            'collapsed' => $collapsed,
            'showChannels' => $showChannels,
            'channelsAsked' => $channelsAsked,
            'channelsUrl' => $this->generateUrl('flow_graph', array_filter([...$request->query->all(), 'fold' => '', 'channels' => $channelsAsked ? '' : 'show'])),
            'collapseUrls' => array_combine($collapsible, array_map(fn (string $service): string => $this->collapseUrl($request, $collapsed, $service), $collapsible)),
            'notices' => $serviceFlows->notices,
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
     * @param list<array{service: string, node: FlowNode}> $steps
     * @param array<string, string|list<string>> $carried
     * @return list<array{label: string, kind: string, service: string, href: string}>
     */
    private function stepsOf(array $steps, array $carried): array
    {
        return array_map(fn (array $step): array => [
            'label' => ShortLabel::of($step['node']->label),
            'kind' => $step['node']->kind->value,
            'service' => $step['service'],
            'href' => $this->focusUrl($step['service'], $step['node']->id, $carried),
        ], $steps);
    }

    /**
     * @param list<array{service: string, node: FlowNode}> $steps
     * @return list<array{service: string, node: FlowNode}>
     */
    private function drawnSteps(array $steps, bool $showChannels): array
    {
        return $showChannels ? $steps : array_values(array_filter($steps, static fn (array $step): bool => ! StitchedFlowGraph::isPlumbing($step['node'])));
    }

    /**
     * @param array<string, string|list<string>> $carried
     */
    private function focusUrl(string $service, string $nodeId, array $carried): string
    {
        return $this->generateUrl('flow_graph', ['focus' => $service . ':' . $nodeId, ...$carried]);
    }

    /**
     * @param list<ServiceFlow> $flows
     * @param array<string, string|list<string>> $carried
     * @return list<array{label: string, kind: string, service: string, href: string}>
     */
    private function found(array $flows, string $find, array $carried): array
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
        $steps = $this->stepsOf($exact === [] ? $containing : $exact, $carried);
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
     * @param list<string> $collapsed
     */
    private function collapseUrl(Request $request, array $collapsed, string $service): string
    {
        $toggled = in_array($service, $collapsed, true) ? array_values(array_diff($collapsed, [$service])) : [...$collapsed, $service];

        return $this->generateUrl('flow_graph', array_filter([...$request->query->all(), 'collapse' => $toggled]));
    }

    /**
     * @param list<string> $available
     * @param list<string> $requested
     * @return list<string>
     */
    private function collapsedOf(array $available, array $requested): array
    {
        foreach ($requested as $service) {
            if (! in_array($service, $available, true)) {
                throw new UnknownCollapse($service, $available);
            }
        }

        return array_values(array_intersect($available, $requested));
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

    private function asksForChannels(string $channels, string $fold): bool
    {
        if ($fold !== '' && $fold !== 'channels') {
            throw new UnknownFold($fold);
        }
        if ($channels !== '' && $channels !== 'show') {
            throw new UnknownChannelsChoice($channels);
        }

        return $channels === 'show';
    }
}
