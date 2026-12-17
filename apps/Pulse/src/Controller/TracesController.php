<?php

declare(strict_types=1);

namespace App\Controller;

use App\Snapshot\ServiceScope;
use App\Snapshot\ServiceSnapshot;
use App\Snapshot\Snapshots;
use App\Trace\FlameGraph;
use App\Trace\FlowTypeOverview;
use App\Trace\TraceAnswerState;
use App\Trace\TraceLoader;
use App\Trace\TraceQueries;
use App\Trace\TraceQuery;
use App\Ui\FlowTypeList;
use App\Ui\ServiceOverview;
use App\Ui\TraceDetail;
use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class TracesController extends AbstractController
{
    public function __construct(
        private readonly Snapshots $snapshots,
        private readonly TraceQueries $queries,
        private readonly TraceLoader $traces,
        private readonly ServiceOverview $overview,
        #[Autowire(service: 'pulse.clock')] private readonly ClockInterface $clock,
    ) {
    }

    #[Route('/traces', name: 'traces', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $traceId = trim((string) $request->query->get('traceId', ''));
        $searchError = null;
        if ($traceId !== '' && str_contains($traceId, '/')) {
            $searchError = sprintf('"%s" cannot be a trace id: a trace id cannot contain a slash. Paste the trace id as the service logged it.', $traceId);
        } elseif ($traceId !== '' && preg_match('/^[0-9a-f]{32}$/i', $traceId) !== 1) {
            $searchError = sprintf('"%s" is not a trace id: a trace id is 32 hexadecimal characters, such as 4bf92f3577b34da6a3ce929d0e0e4736. Copy it from a failed message, a trace link or the traceparent header the service logged.', $traceId);
        } elseif ($traceId !== '') {
            return new RedirectResponse($this->generateUrl('trace_detail', ['traceId' => $traceId]));
        }

        $snapshots = $this->snapshots->viewScopesAndRequestStale();
        $scope = self::scopeOf($request);
        $header = $scope === null ? null : $this->serviceHeader($scope, $snapshots);
        $overview = FlowTypeOverview::of($snapshots, $scope === null ? '' : $scope->key());
        $unmatched = match (true) {
            $scope === null || $overview !== [] => null,
            $header === null => sprintf('%s is not one of the services in PULSE_SERVICES', $scope->service),
            default => sprintf('%s advertises no tenant %s', $scope->service, (string) $scope->tenant),
        };

        return $this->render('traces/index.html.twig', [
            'list' => FlowTypeList::of($overview, DateTimeImmutable::createFromInterface($this->clock->now()), $unmatched),
            'unmatched' => $unmatched,
            'scope' => $scope,
            'header' => $header,
            'searchError' => $searchError,
            'waiting' => Snapshots::needsAutoRefresh($snapshots),
        ]);
    }

    private static function scopeOf(Request $request): ?ServiceScope
    {
        $service = trim($request->query->getString('service'));
        if ($service === '') {
            return null;
        }
        $scope = ServiceScope::fromKey($service);
        $tenant = trim($request->query->getString('tenant'));

        return $scope->tenant === null && $tenant !== '' ? ServiceScope::ofTenant($scope->service, $tenant) : $scope;
    }

    /**
     * @param list<ServiceSnapshot> $snapshots
     * @return array{service: ServiceSnapshot, tenant: ?string, tabs: array<string, string>, failureCount: ?int}|null
     */
    private function serviceHeader(ServiceScope $scope, array $snapshots): ?array
    {
        $service = null;
        foreach ($this->snapshots->all() as $snapshot) {
            if ($snapshot->service === $scope->service) {
                $service = $snapshot;
            }
        }
        if ($service === null) {
            return null;
        }
        $focus = null;
        foreach ($snapshots as $snapshot) {
            if ($snapshot->service === $service->service && ($scope->tenant === null ? ! $service->isMultiTenant() : $snapshot->tenant === $scope->tenant)) {
                $focus = $snapshot;
            }
        }

        return [
            'service' => $service,
            'tenant' => $scope->tenant,
            'tabs' => $this->overview->tabRoutes($service, $scope->tenant),
            'failureCount' => $focus?->failureCount(),
        ];
    }

    #[Route('/traces/trace/{traceId}', name: 'trace_detail', methods: ['GET'], requirements: ['traceId' => '[^/]+'])]
    public function detail(string $traceId, Request $request): Response
    {
        $snapshots = $this->snapshots->viewScopesAndRequestStale();
        $chosenRun = $request->query->getString('run');
        $view = $this->traces->load($traceId, $snapshots, $chosenRun === '' ? null : $chosenRun);
        $chosenService = $request->query->getString('service');
        $chosenFlowType = $request->query->getString('flowType');
        $detail = TraceDetail::of(view: $view, snapshots: $snapshots, chosenScope: $chosenService === '' ? null : ServiceScope::fromKey($chosenService), chosenFlowType: $chosenFlowType === '' ? null : $chosenFlowType, chosenRun: $chosenRun === '' ? null : $chosenRun);

        return $this->render('traces/detail.html.twig', ['traceId' => $traceId, 'trace' => $view->trace, 'flame' => FlameGraph::of($view->trace), 'detail' => $detail, 'states' => $view->states, 'waiting' => $view->waiting]);
    }

    #[Route('/traces/{service}/{flowType}', name: 'trace_list', methods: ['GET'], requirements: ['service' => '[^/]+', 'flowType' => '.+'])]
    public function list(Request $request, string $service, string $flowType): Response
    {
        $snapshots = $this->snapshots->viewScopesAndRequestStale();
        $snapshot = $this->snapshotOf($snapshots, $service);
        if ($snapshot === null) {
            throw $this->createNotFoundException(sprintf('Service "%s" is not configured in Pulse. Add it to PULSE_SERVICES.', $service));
        }

        $page = max(1, $request->query->getInt('page', 1));
        $tracing = is_array($snapshot->snapshot['tracing'] ?? null);
        $answer = $tracing ? $this->queries->askAll([ServiceScope::fromKey($service)], TraceQuery::list($flowType, $page))[0] : null;
        $total = (int) ($answer?->result['total'] ?? 0);

        return $this->render('traces/list.html.twig', [
            'service' => $service,
            'scope' => ServiceScope::fromKey($service),
            'flowType' => $flowType,
            'tracing' => $tracing,
            'answer' => $answer,
            'page' => $page,
            'total' => $total,
            'perPage' => TraceQuery::PER_PAGE,
            'pages' => max(1, (int) ceil($total / TraceQuery::PER_PAGE)),
            'traces' => $answer?->result['traces'] ?? [],
            'statistics' => self::statisticsOf($snapshot, $flowType),
            'waiting' => $answer !== null && $answer->state === TraceAnswerState::Waiting,
        ]);
    }

    /**
     * @param list<ServiceSnapshot> $snapshots
     */
    private function snapshotOf(array $snapshots, string $service): ?ServiceSnapshot
    {
        foreach ($snapshots as $snapshot) {
            if ($snapshot->scope() === $service) {
                return $snapshot;
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function statisticsOf(ServiceSnapshot $snapshot, string $flowType): ?array
    {
        foreach (FlowTypeOverview::of([$snapshot])[0]['flowTypes'] as $statistics) {
            if (($statistics['flowType'] ?? null) === $flowType) {
                return $statistics;
            }
        }

        return null;
    }
}
