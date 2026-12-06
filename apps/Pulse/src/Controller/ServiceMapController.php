<?php

declare(strict_types=1);

namespace App\Controller;

use App\Graph\Diagram;
use App\Graph\Mismatch;
use App\Graph\ServiceFlows;
use App\Graph\ServiceMapReport;
use App\Graph\ServiceScopeFilter;
use App\Settings\PulseSettings;
use App\Snapshot\Snapshots;
use App\Ui\ServiceMapSummary;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class ServiceMapController extends AbstractController
{
    private const EVENT_MAPPING_DOCS = 'https://docs.ecotone.tech/modelling/microservices-php/distributed-bus/distributed-bus-with-service-map/configuration#register-service-map-for-publishing';

    public function __construct(private readonly Snapshots $snapshots, private readonly PulseSettings $settings)
    {
    }

    #[Route('/service-map', name: 'service_map', methods: ['GET'])]
    public function serviceMap(Request $request): Response
    {
        $snapshots = $this->snapshots->viewAndRequestStale();
        $serviceFlows = ServiceFlows::of($snapshots);
        $scope = ServiceScopeFilter::of($serviceFlows->flows, $request->query->getString('service'));
        $report = ServiceMapReport::of($serviceFlows, array_keys($this->settings->serviceChannels), $this->settings->serviceName);
        $report = $scope->isNarrowed() ? $report->narrowedTo($scope) : $report;
        $summary = ServiceMapSummary::of($report, $serviceFlows->flows !== []);
        $problems = array_map(fn (array $problem): array => [
            'kind' => $problem['kind'],
            'status' => $problem['status'],
            'text' => $problem['text'],
            'where' => $problem['where'],
            'evidence' => $problem['evidence'],
            'fix' => $problem['fix'],
            'concept' => $problem['concept'],
            'action' => $this->actionFor($problem['mismatch']),
        ], $summary->problems);

        return $this->render('graph/service_map.html.twig', [
            'scope' => $scope,
            'report' => $report,
            'summary' => $summary,
            'problems' => $problems,
            'notices' => $serviceFlows->notices,
            'diagram' => $this->linkedToServices($report->toDiagram()),
        ]);
    }

    private function linkedToServices(Diagram $diagram): Diagram
    {
        $links = [];
        foreach ($diagram->nodes as $node) {
            if (isset($this->settings->serviceChannels[$node->label])) {
                $links[$node->id] = ['href' => $this->generateUrl('service_hub', ['service' => $node->label]), 'title' => match ($node->connection) {
                    ServiceMapReport::NEVER_CONNECTED => sprintf('%s has not answered Pulse yet, so its routes cannot be checked. Open it to diagnose.', $node->label),
                    ServiceMapReport::STALE => sprintf('%s stopped answering; its routes are from its last answer. Open it to diagnose.', $node->label),
                    default => 'Open ' . $node->label,
                }];
            }
        }

        return $diagram->linked($links);
    }

    /**
     * @return array{label: string, href: string}
     */
    private function actionFor(Mismatch $mismatch): array
    {
        [$from, $subject] = [$mismatch->where[0], $mismatch->where[1] ?? $mismatch->where[0]];

        return match ($mismatch->kind) {
            'unconfigured-command-target' => ['label' => "Connect {$subject} to Pulse", 'href' => $this->generateUrl('connect', ['service' => $subject])],
            'unsubscribed-event' => ['label' => "Find {$subject} on the flow graph", 'href' => $this->generateUrl('flow_graph', ['find' => $subject])],
            'unpublished-subscription' => ['label' => 'How withEventMapping() works', 'href' => self::EVENT_MAPPING_DOCS],
            default => ['label' => "Open the sends of {$from} on the flow graph", 'href' => $this->generateUrl('flow_graph', ['service' => $from])],
        };
    }
}
