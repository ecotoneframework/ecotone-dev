<?php

declare(strict_types=1);

namespace App\Graph;

use App\Trace\CrossServiceTrace;
use Ecotone\Api\Messaging\Flow\FlowNode;
use Ecotone\Api\Messaging\Flow\FlowNodeKind;

final readonly class TraceHighlight
{
    public const PASSED = 'tracePassed';
    public const PENDING = 'tracePending';
    public const FAILED = 'traceFailed';
    private const PRECEDENCE = [self::PASSED => 1, self::PENDING => 2, self::FAILED => 3];

    /**
     * @param array<string, array<string, string>> $nodeStates
     * @param array<string, array<string, int>> $durationsInMicroseconds
     * @param array<string, true> $traversedLinks
     * @param list<string> $services
     * @param array<string, array<string, int>> $steps
     * @param array<int, int> $rowSteps
     * @param array<string, array<string, ?string>> $drawnAs
     */
    private function __construct(
        public string $traceId,
        public string $status,
        private array $nodeStates,
        private array $durationsInMicroseconds,
        private array $traversedLinks,
        public array $services,
        private array $steps,
        private array $rowSteps,
        private array $drawnAs,
    ) {
    }

    /**
     * @param list<ServiceFlow> $flows
     * @param array<string, array<string, ?string>> $drawnAs
     */
    public static function of(string $traceId, CrossServiceTrace $trace, array $flows, array $drawnAs): self
    {
        $states = [];
        $durations = [];
        $hops = [];
        $services = [];
        $steps = [];
        $nextStep = 1;
        $rowSteps = [];
        $matched = [];
        foreach ($trace->rows as $index => $row) {
            $services[$row['service']] = true;
            if ($row['hop'] && is_string($row['parentService'])) {
                $hops[] = ['from' => $row['parentService'], 'to' => $row['service'], 'channel' => $row['channel'], 'entries' => self::entriesOf($trace->rows, $index)];
            }
        }
        foreach ($trace->rows as $rowIndex => $row) {
            foreach ($flows as $flow) {
                if ($row['service'] !== $flow->name) {
                    continue;
                }
                $state = $row['failed'] ? self::FAILED : ($row['pending'] ? self::PENDING : self::PASSED);
                $endpointIsKnown = array_filter($flow->graph->nodes(), fn (FlowNode $node) => self::endpointMatches($row, $node)) !== [];
                foreach ($flow->graph->nodes() as $node) {
                    $drawn = array_key_exists($node->id, $drawnAs[$flow->name] ?? []) ? $drawnAs[$flow->name][$node->id] : $node->id;
                    if ($drawn !== null && self::spanPassesThrough(row: $row, node: $node, endpointIsKnown: $endpointIsKnown)) {
                        $states[$flow->name][$drawn] = self::stronger($states[$flow->name][$drawn] ?? null, $state);
                        $durations[$flow->name][$drawn] = max($durations[$flow->name][$drawn] ?? 0, $row['durationMicro']);
                        $matched[$rowIndex][$flow->name . '|' . $drawn] = [$flow->name, $drawn];
                    }
                }
            }
        }

        foreach ($matched as $rowIndex => $nodes) {
            if ($trace->rows[$rowIndex]['boilerplate']) {
                continue;
            }
            $known = array_filter(array_map(static fn (array $node): ?int => $steps[$node[0]][$node[1]] ?? null, $nodes));
            $new = array_filter($nodes, static fn (array $node): bool => ! isset($steps[$node[0]][$node[1]]));
            foreach ($new as [$service, $nodeId]) {
                $steps[$service][$nodeId] = $nextStep;
            }
            $rowSteps[$rowIndex] = $new === [] ? min($known) : $nextStep;
            $nextStep += $new === [] ? 0 : 1;
        }

        $traversed = [];
        foreach (DistributedLinks::between($flows) as $link) {
            $to = array_key_exists($link->toNodeId, $drawnAs[$link->toService] ?? []) ? $drawnAs[$link->toService][$link->toNodeId] : $link->toNodeId;
            $from = array_key_exists($link->fromNodeId, $drawnAs[$link->fromService] ?? []) ? $drawnAs[$link->fromService][$link->fromNodeId] : $link->fromNodeId;
            if ($to !== null && isset($states[$link->toService][$to]) && self::hopCarries($hops, $link)) {
                $traversed[self::linkKey($link)] = true;
                if ($from !== null) {
                    $states[$link->fromService][$from] ??= self::PASSED;
                }
            }
        }

        return new self(traceId: $traceId, status: $trace->status, nodeStates: $states, durationsInMicroseconds: $durations, traversedLinks: $traversed, services: array_keys($services), steps: $steps, rowSteps: $rowSteps, drawnAs: $drawnAs);
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<string>
     */
    private static function entriesOf(array $rows, int $receiveIndex): array
    {
        $entries = [];
        for ($next = $receiveIndex + 1; isset($rows[$next]) && $rows[$next]['depth'] > $rows[$receiveIndex]['depth']; $next++) {
            if ($rows[$next]['depth'] === $rows[$receiveIndex]['depth'] + 1 && $rows[$next]['destination'] !== null && str_starts_with($rows[$next]['name'], 'send ')) {
                $entries[] = $rows[$next]['name'] . '|' . $rows[$next]['destination'];
            }
        }

        return $entries;
    }

    /**
     * @param list<array{from: string, to: string, channel: ?string, entries: list<string>}> $hops
     */
    private static function hopCarries(array $hops, DistributedLink $link): bool
    {
        foreach ($hops as $hop) {
            if ($hop['from'] !== $link->fromService || $hop['to'] !== $link->toService) {
                continue;
            }
            $carried = match ($link->kind) {
                'command' => in_array('send command|' . $link->routingKey, $hop['entries'], true),
                'event' => in_array('send event|' . $link->routingKey, $hop['entries'], true),
                'message' => $hop['channel'] === $link->routingKey,
                default => true,
            };
            if ($carried) {
                return true;
            }
        }

        return false;
    }

    public function stateOf(string $service, string $nodeId): ?string
    {
        return $this->nodeStates[$service][$this->drawn($service, $nodeId)] ?? null;
    }

    public function stateOfService(string $service): ?string
    {
        $state = null;
        foreach ($this->nodeStates[$service] ?? [] as $nodeState) {
            $state = self::stronger($state, $nodeState);
        }

        return $state;
    }

    /**
     * @param list<ServiceFlow> $flows
     */
    public function passesAQuery(array $flows): bool
    {
        foreach ($flows as $flow) {
            foreach (array_keys($this->nodeStates[$flow->name] ?? []) as $nodeId) {
                if ($flow->graph->hasNode((string) $nodeId) && GraphLayers::isQuery($flow->graph->node((string) $nodeId))) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @return array<string, list<string>>
     */
    public function nodesInState(string $state): array
    {
        $nodes = [];
        foreach ($this->nodeStates as $service => $states) {
            $inState = array_keys(array_filter($states, static fn (string $nodeState): bool => $nodeState === $state));
            if ($inState !== []) {
                $nodes[$service] = array_map('strval', $inState);
            }
        }

        return $nodes;
    }

    public function durationLabelOf(string $service, string $nodeId): ?string
    {
        $microseconds = $this->durationsInMicroseconds[$service][$this->drawn($service, $nodeId)] ?? null;

        return $microseconds === null ? null : self::milliseconds($microseconds);
    }

    public static function milliseconds(int $microseconds): string
    {
        return rtrim(rtrim(number_format($microseconds / 1000, 1, '.', ''), '0'), '.') . ' ms';
    }

    public function stepOf(string $service, string $nodeId): ?int
    {
        return $this->steps[$service][$this->drawn($service, $nodeId)] ?? null;
    }

    public function stepOfRow(int $rowIndex): ?int
    {
        return $this->rowSteps[$rowIndex] ?? null;
    }

    public function passes(string $service, string $fromNodeId, string $toNodeId): bool
    {
        return isset($this->nodeStates[$service][$this->drawn($service, $fromNodeId)], $this->nodeStates[$service][$this->drawn($service, $toNodeId)]);
    }

    public function traverses(DistributedLink $link): bool
    {
        return isset($this->traversedLinks[self::linkKey($link)]);
    }

    /**
     * @return array<string, int>
     */
    public function countsByState(): array
    {
        $counts = [self::PASSED => 0, self::PENDING => 0, self::FAILED => 0];
        foreach ($this->nodeStates as $nodes) {
            foreach ($nodes as $state) {
                $counts[$state]++;
            }
        }

        return $counts;
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function spanPassesThrough(array $row, FlowNode $node, bool $endpointIsKnown): bool
    {
        $endpoint = $row['endpoint'];
        if (self::endpointMatches($row, $node)) {
            return true;
        }
        if ($row['channel'] !== null) {
            return $node->kind === FlowNodeKind::CHANNEL && $node->label === $row['channel'];
        }
        if ($row['destination'] !== null && str_starts_with($row['name'], 'send ') && $node->kind->isMessage()) {
            return 'send ' . $node->kind->value === $row['name'] && ServiceFlow::routingKeyOf($node) === $row['destination'];
        }
        if ($row['function'] !== null && $node->kind->isHandler() && isset($node->attributes['class'], $node->attributes['method'])) {
            return $row['function'] === $node->attributes['class'] . '::' . $node->attributes['method']
                && ! $endpointIsKnown
                && ($endpoint === '' || ($node->attributes['endpointId'] ?? null) === null);
        }

        return false;
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function endpointMatches(array $row, FlowNode $node): bool
    {
        return $row['endpoint'] !== '' && ($node->attributes['endpointId'] ?? null) === $row['endpoint']
            && ($row['function'] === null || ! isset($node->attributes['class'], $node->attributes['method'])
                || $row['function'] === $node->attributes['class'] . '::' . $node->attributes['method']);
    }

    private function drawn(string $service, string $nodeId): string
    {
        return array_key_exists($nodeId, $this->drawnAs[$service] ?? []) ? (string) $this->drawnAs[$service][$nodeId] : $nodeId;
    }

    private static function stronger(?string $current, string $candidate): string
    {
        return $current === null || self::PRECEDENCE[$candidate] > self::PRECEDENCE[$current] ? $candidate : $current;
    }

    private static function linkKey(DistributedLink $link): string
    {
        return implode('|', [$link->fromService, $link->fromNodeId, $link->toService, $link->toNodeId, $link->kind]);
    }
}
