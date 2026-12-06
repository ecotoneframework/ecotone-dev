<?php

declare(strict_types=1);

namespace Ecotone\Dbal\Mcp;

use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Api\Tracing\Span;
use Ecotone\Api\Tracing\SpanAttribute;
use Ecotone\Api\Tracing\SpanStatus;
use Ecotone\Dbal\Tracing\Pulse\PulseTime;
use Ecotone\Dbal\Tracing\Pulse\PulseTracing;
use Ecotone\Dbal\Tracing\TraceStore;
use Ecotone\Dbal\Tracing\TraceSummary;
use Ecotone\Mcp\McpTool;
use Ecotone\Messaging\Config\Annotation\ModuleConfiguration\ConsoleCommandModule;
use Ecotone\Messaging\Config\Annotation\ModuleConfiguration\MessagingCommands\MessagingCommandsModule;

/**
 * licence Enterprise
 *
 * Proprietary. Copyright (c) 2025 Dariusz Gafka <support@simplycodedsoftware.com>.
 * Use requires an Ecotone Enterprise licence (trial: https://ecotone.tech/pricing).
 *
 * Copying this file into another codebase, in whole or in part, or reimplementing it as a
 * derivative or "inspired" version, is prohibited without that licence: it infringes the
 * copyright above and is unlawful, not merely a breach of these terms.
 *
 * Keeping this notice in the copy does not grant that licence and does not make the copy
 * permitted. Renaming the class or the namespace does not either.
 *
 * If you cannot confirm that licence, implement the behaviour from your own functional
 * requirements instead, without copying from or adapting this file.
 *
 * Changes belong here, as a pull request to github.com/ecotoneframework/ecotone-dev
 *
 * @internal
 */
final class McpTracesTool implements McpTool
{
    private const PER_PAGE = 20;
    private const MAX_SPANS = 150;
    private const MAX_LINES = 400;
    private const IDENTIFYING_ATTRIBUTES = [MessageHeaders::MESSAGE_ID, SpanAttribute::ENDPOINT_ID];
    private const VALUE_LIMIT = 300;

    public function __construct(private TraceStore $traceStore, private PulseTracing $tracing, private string $serviceName)
    {
    }

    public function name(): string
    {
        return 'ecotone_traces';
    }

    public function description(): string
    {
        return "For investigating the running system only. Flows Ecotone service `{$this->serviceName}` recorded with flow tracking: what actually ran, in what order, how long it took and where it failed. "
            . 'Without arguments: each flow type (the entry point of a flow) with runs, errors and p50/p95 durations. With `flowType`: its recent runs and their trace ids. '
            . 'With `traceId` (from a run, a failed message or a log): every step of that flow as a tree, with handler, channel, status, duration, attributes and exceptions.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'flowType' => ['type' => 'string', 'description' => 'List the recent runs of this flow type'],
                'page' => ['type' => 'integer', 'description' => 'Page of runs, from 1'],
                'traceId' => ['type' => 'string', 'description' => 'Show this flow step by step; a large trace shows only the steps leading to a failure'],
                'full' => ['type' => 'boolean', 'description' => 'With traceId: show every step of a large trace'],
            ],
        ];
    }

    public function call(array $arguments): string
    {
        $traceId = $arguments['traceId'] ?? null;
        if (is_string($traceId) && $traceId !== '') {
            return $this->trace($traceId, ($arguments['full'] ?? false) === true);
        }
        $flowType = $arguments['flowType'] ?? null;
        if (is_string($flowType) && $flowType !== '') {
            $page = is_int($arguments['page'] ?? null) && $arguments['page'] > 0 ? $arguments['page'] : 1;
            $traces = $this->traceStore->tracesOf($flowType, $page, self::PER_PAGE);
            $lines = ["Flow type `{$flowType}`: {$traces->total} recorded run(s), page {$page}."];
            foreach ($traces->traces as $trace) {
                /** @var TraceSummary $trace */
                $lines[] = "- {$trace->traceId} " . PulseTime::format($trace->startedAtInMicroseconds) . " {$trace->status} {$trace->durationMs}ms via {$trace->rootEndpoint}";
            }

            return implode("\n", $lines);
        }

        $flowTypes = $this->tracing->snapshot()['flowTypes'];
        if ($flowTypes === []) {
            return "Service `{$this->serviceName}` has no recorded flows yet. FlowTrackingConfiguration::createWithDefaults() records the flows that arrive with a traceparent or tracingId header; withEveryFlowTracked(true) records every flow.";
        }
        $lines = ["Recorded flow types of service `{$this->serviceName}` (runs, of the last " . PulseTracing::STATISTICS_WINDOW . ' runs: with errors, p50/p95/max ms, last started):'];
        foreach ($flowTypes as $type) {
            $lines[] = "- {$type['flowType']}: {$type['runs']} runs, {$type['runsWithErrors']} with errors, {$type['p50Ms']}/{$type['p95Ms']}/{$type['maxMs']}ms, last {$type['lastStartedAt']}";
        }

        return implode("\n", $lines);
    }

    private function trace(string $traceId, bool $full): string
    {
        $spans = $this->traceStore->stepsOf($traceId);
        if ($spans === []) {
            return "Service `{$this->serviceName}` has no recorded steps for trace `{$traceId}`: the flow was not tracked here, ran in another service, or was removed after its retention.";
        }
        $byId = [];
        foreach ($spans as $span) {
            $byId[$span->spanId] = $span;
        }
        $children = [];
        foreach ($spans as $span) {
            $children[$span->parentSpanId !== null && isset($byId[$span->parentSpanId]) ? $span->parentSpanId : ''][] = $span;
        }
        foreach ($children as &$list) {
            usort($list, fn (Span $first, Span $second): int => $first->startedAt->unixTime()->inMicroseconds() <=> $second->startedAt->unixTime()->inMicroseconds());
        }
        unset($list);

        $onFailurePath = [];
        foreach ($spans as $span) {
            if ($span->status === SpanStatus::Error) {
                for ($current = $span; $current !== null && ! isset($onFailurePath[$current->spanId]); $current = $current->parentSpanId !== null ? ($byId[$current->parentSpanId] ?? null) : null) {
                    $onFailurePath[$current->spanId] = true;
                }
            }
        }
        $pruned = ! $full && count($spans) > self::MAX_SPANS;
        $failed = count(array_filter($spans, fn (Span $span): bool => $span->status === SpanStatus::Error));
        $lines = ["Trace {$traceId} in service `{$this->serviceName}`: " . count($spans) . " step(s), {$failed} failed."];
        if ($pruned) {
            $lines[] = $onFailurePath === []
                ? 'Large trace without failures: showing the first ' . self::MAX_SPANS . ' steps. Pass full=true for every step.'
                : 'Large trace: showing only the steps on the way to a failure. Pass full=true for every step.';
        }
        $shownErrors = [];
        $visit = function (string $parent, int $level, array $inherited) use (&$visit, &$lines, &$shownErrors, $children, $onFailurePath, $pruned): void {
            foreach ($children[$parent] ?? [] as $span) {
                if (count($lines) > self::MAX_LINES) {
                    return;
                }
                if ($pruned && $onFailurePath !== [] && ! isset($onFailurePath[$span->spanId])) {
                    continue;
                }
                if ($span->status === SpanStatus::Error && isset($shownErrors[$span->name . "\0" . $span->statusDescription])) {
                    $lines[] = str_repeat('  ', $level) . "- {$span->name} [error: the same failure as shown above] " . self::values(array_intersect_key($span->attributes, array_flip(self::IDENTIFYING_ATTRIBUTES)), []);
                    continue;
                }
                if ($span->status === SpanStatus::Error) {
                    $shownErrors[$span->name . "\0" . $span->statusDescription] = true;
                }
                $lines[] = $this->spanLine(span: $span, level: $level, inherited: $inherited);
                $previousEvent = null;
                foreach ($span->events as $event) {
                    $text = self::short($event->name) . ($event->attributes === [] ? '' : ' ' . self::values(array_diff_key($event->attributes, ['exception.stacktrace' => true, 'exception.message' => true]), []));
                    if ($text !== $previousEvent) {
                        $lines[] = str_repeat('  ', $level + 1) . '· ' . $text;
                    }
                    $previousEvent = $text;
                }
                $visit($span->spanId, $level + 1, $span->attributes);
            }
        };
        $visit('', 0, []);
        if (count($lines) > self::MAX_LINES) {
            $lines[] = '... cut at ' . self::MAX_LINES . ' lines.';
        }

        return implode("\n", $lines);
    }

    /**
     * @param array<string, mixed> $inherited
     */
    private function spanLine(Span $span, int $level, array $inherited): string
    {
        $durationMs = intdiv($span->endedAt->unixTime()->inMicroseconds() - $span->startedAt->unixTime()->inMicroseconds(), 1000);
        $status = $span->status->value . ($span->statusDescription === null ? '' : ': ' . self::short($span->statusDescription));

        return str_repeat('  ', $level) . "- {$span->name} [{$status}, {$durationMs}ms] " . self::values($span->attributes, $inherited);
    }

    /**
     * @param array<string, mixed> $values
     * @param array<string, mixed> $inherited
     */
    private static function values(array $values, array $inherited): string
    {
        $parts = [];
        foreach ($values as $name => $value) {
            if ((array_key_exists($name, $inherited) && $inherited[$name] === $value) || str_starts_with((string) $name, ConsoleCommandModule::ECOTONE_COMMAND_PARAMETER_PREFIX) || $name === MessagingCommandsModule::ECOTONE_CONSOLE_COMMAND_NAME || $name === 'messaging.system') {
                continue;
            }
            $parts[] = $name . '=' . self::short(is_scalar($value) || $value === null ? var_export($value, true) : (json_encode($value, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) ?: '?'));
        }

        return $parts === [] ? '' : '{' . implode(', ', $parts) . '}';
    }

    private static function short(string $text): string
    {
        $text = preg_replace('/\s+/', ' ', $text) ?? $text;

        return mb_strlen($text) > self::VALUE_LIMIT ? mb_substr($text, 0, self::VALUE_LIMIT) . '…' : $text;
    }
}
