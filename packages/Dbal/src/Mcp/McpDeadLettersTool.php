<?php

declare(strict_types=1);

namespace Ecotone\Dbal\Mcp;

use Ecotone\Api\Messaging\ErrorContext;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Dbal\Recoverability\DeadLetterStore;
use Ecotone\Dbal\Recoverability\Pulse\PulseDeadLetterEntry;
use Ecotone\Dbal\Recoverability\Pulse\PulseDeadLetters;
use Ecotone\Mcp\McpApplicationTables;
use Ecotone\Mcp\McpFlowGraph;
use Ecotone\Mcp\McpFlowTool;
use Ecotone\Mcp\McpTool;
use Ecotone\Messaging\Config\Annotation\ModuleConfiguration\ConsoleCommandModule;
use Ecotone\Messaging\Config\Annotation\ModuleConfiguration\MessagingCommands\MessagingCommandsModule;
use ReflectionMethod;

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
final class McpDeadLettersTool implements McpTool
{
    private const NOISY_HEADERS = [...ErrorContext::WHOLE_ERROR_CONTEXT, MessageHeaders::TRACEPARENT, MessageHeaders::TYPE_ID, MessageHeaders::TIMESTAMP, MessageHeaders::TRACING_DELIVERY, MessageHeaders::POLLED_CHANNEL_NAME, MessagingCommandsModule::ECOTONE_CONSOLE_COMMAND_NAME];
    private const EXPLAINED_GROUPS = 3;

    public const TOOL_REFERENCE = 'ecotone.mcp.dead_letters_tool';

    public function __construct(private DeadLetterStore $store, private PulseDeadLetters $deadLetters, private McpFlowGraph $flowGraph, private McpFlowTool $flowTool, private string $serviceName)
    {
    }

    public function name(): string
    {
        return 'ecotone_dead_letters';
    }

    public function description(): string
    {
        return "For failures in the running system only. Failed messages kept in the dead letter of Ecotone service `{$this->serviceName}`. Without arguments: the failures grouped by message and exception (count, the failing application code, first and last time, an example message and trace id) and the most recent failed message ids. "
            . 'With `messageId`: that message in full — exception, stack trace, payload, headers, the channel it was consumed from and its trace id (pass it to ecotone_traces to see what the flow did).';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'messageId' => ['type' => 'string', 'description' => 'Show this failed message in full'],
            ],
        ];
    }

    public function call(array $arguments): string
    {
        return $this->answer($arguments);
    }

    /**
     * @param array<string, mixed> $arguments
     */
    public function answer(array $arguments): string
    {
        $messageId = $arguments['messageId'] ?? null;
        if (is_string($messageId) && $messageId !== '') {
            return $this->show($messageId);
        }

        $snapshot = $this->deadLetters->snapshot();
        if ($snapshot['total'] === 0) {
            return "The dead letter of service `{$this->serviceName}` is empty: no message failed after its retries.";
        }
        $lines = ["Dead letter of service `{$this->serviceName}`: {$snapshot['total']} failed message(s)."];
        $lines[] = '';
        $lines[] = '## Failures grouped by message and exception';
        $examples = [];
        foreach ($snapshot['recent'] as $entry) {
            $examples[$entry['failureId']] ??= $entry;
        }
        foreach ($snapshot['groups'] as $index => $group) {
            $example = $examples[$group['failureId']] ?? null;
            $frame = $example === null ? null : self::firstApplicationFrame($example['stackTrace']);
            $lines[] = "- {$group['count']}× {$group['messageName']}: {$group['exceptionClass']}: " . self::oneLine($group['exceptionMessage'])
                . ' @ ' . McpFlowGraph::relative($group['exceptionFile']) . ':' . $group['exceptionLine']
                . ($frame === null ? '' : ", reached from application code at {$frame}")
                . " (first {$group['firstFailedAt']}, last {$group['lastFailedAt']})"
                . ($example === null ? '' : ", e.g. message {$example['messageId']}" . ($example['traceId'] === null ? '' : " trace {$example['traceId']}"));
            if ($example !== null && $index < self::EXPLAINED_GROUPS) {
                foreach ($this->explain(exceptionFile: $group['exceptionFile'], exceptionLine: $group['exceptionLine'], stackTrace: $example['stackTrace']) as $explanation) {
                    $lines[] = '  ' . $explanation;
                }
            }
        }
        if ($snapshot['heldPartitions']['total'] > 0) {
            $lines[] = '';
            $lines[] = '## Partitions held behind a failed message (their later messages wait in the dead letter, in order)';
            foreach ($snapshot['heldPartitions']['partitions'] as $partition) {
                $lines[] = "- {$partition['trackingName']} / {$partition['partitionKey']}: {$partition['waitingMessages']} waiting, oldest {$partition['oldestMessageId']}";
            }
        }
        $lines[] = '';
        $lines[] = 'The failed messages stay in the dead letter until someone replays them after the fix (ecotone:deadletter:replay-all); fixing the code is enough to explain and solve the failure.';
        $lines[] = '';
        $lines[] = '## Most recent failed messages';
        foreach ($snapshot['recent'] as $entry) {
            $lines[] = "- {$entry['messageId']} {$entry['messageName']} at {$entry['failedAt']} on channel " . ($entry['channel'] ?? '?') . ($entry['traceId'] === null ? '' : " trace {$entry['traceId']}");
        }

        return implode("\n", $lines);
    }

    private function show(string $messageId): string
    {
        $message = $this->store->find($messageId);
        if ($message === null) {
            return "No failed message `{$messageId}` in the dead letter of service `{$this->serviceName}`: it was replayed, deleted, or the id is wrong. Call ecotone_dead_letters without arguments for the ids.";
        }
        $entry = PulseDeadLetterEntry::from($message)->toArray();
        $lines = [
            "Failed message {$entry['messageId']} ({$entry['messageName']}) at {$entry['failedAt']}",
            'Channel: ' . ($entry['channel'] ?? 'unknown'),
            'Trace id: ' . ($entry['traceId'] ?? 'none recorded'),
            "Exception: {$entry['exceptionClass']}: {$entry['exceptionMessage']}",
            'Thrown at: ' . McpFlowGraph::relative($entry['exceptionFile']) . ':' . $entry['exceptionLine'],
            ...$this->explain(exceptionFile: $entry['exceptionFile'], exceptionLine: $entry['exceptionLine'], stackTrace: $entry['stackTrace']),
            '',
            'Payload (' . ($entry['contentType'] ?? 'unknown content type') . '):',
            $entry['payload'],
            '',
            'Headers:',
        ];
        foreach ($entry['headers'] as $name => $value) {
            if (! in_array($name, self::NOISY_HEADERS, true) && ! str_starts_with((string) $name, ConsoleCommandModule::ECOTONE_COMMAND_PARAMETER_PREFIX)) {
                $lines[] = "  {$name}: " . self::oneLine($value);
            }
        }
        $lines[] = '';
        $lines[] = 'Stack trace, application frames only:';
        foreach (self::framesOf($entry['stackTrace']) as [$file, $line, $call]) {
            if (self::isApplicationFile($file) || self::isApplicationCall($call)) {
                $lines[] = '  ' . McpFlowGraph::relative($file) . ':' . $line . ' ' . self::oneLine($call);
            }
        }

        return implode("\n", $lines);
    }

    /**
     * @return list<string>
     */
    private function explain(string $exceptionFile, int $exceptionLine, string $stackTrace): array
    {
        $frames = self::framesOf($stackTrace);
        $lines = [];
        $handler = null;
        foreach ($frames as [, , $call]) {
            $method = self::methodOf($call);
            if ($method !== null && ($handler = $this->flowGraph->handlerOf(...$method)) !== null) {
                break;
            }
        }
        if ($handler !== null) {
            $lines[] = 'Failed in handler: ' . $this->flowGraph->describe($handler);
        }
        $chain = [];
        $classes = $handler === null ? [] : [self::shortClass((string) $handler->attributes['class'])];
        $failingCode = self::isApplicationFile($exceptionFile) ? McpFlowGraph::snippetAround($exceptionFile, $exceptionLine) : null;
        foreach ($frames as $index => [$file, $line, $call]) {
            if (! self::isApplicationFile($file)) {
                continue;
            }
            $enclosing = self::methodOf($frames[$index + 1][2] ?? '');
            if ($enclosing !== null) {
                $classes[] = self::shortClass($enclosing[0]);
            }
            $chain[] = McpFlowGraph::relative($file) . ":{$line}" . ($enclosing === null ? '' : ' in ' . self::shortClass($enclosing[0]) . '::' . $enclosing[1]) . ' calls ' . self::oneLine($call);
            if ($failingCode === null) {
                $failingCode = ($enclosing === null ? null : McpFlowGraph::methodAround(class: $enclosing[0], method: $enclosing[1], markedLine: (int) $line)) ?? McpFlowGraph::snippetAround($file, (int) $line);
            }
            if (count($chain) >= 4) {
                break;
            }
        }
        if ($chain !== []) {
            $lines[] = 'Application call chain, innermost first:';
            foreach ($chain as $link) {
                $lines[] = '  ' . $link;
            }
        }
        if ($failingCode !== null) {
            $lines[] = 'Failing application code (> marks the line):';
            foreach (explode("\n", $failingCode) as $codeLine) {
                $lines[] = '  ' . $codeLine;
            }
        }
        $tables = array_values(array_filter(
            McpApplicationTables::describe((string) getcwd()),
            fn (string $table): bool => ! str_starts_with($table, ' ') && array_filter(array_unique($classes), fn (string $class): bool => str_contains($table, " {$class} (")) !== [],
        ));
        if ($tables !== []) {
            $lines[] = 'Tables this failing code writes or reads:';
            foreach ($tables as $table) {
                $lines[] = '  ' . $table;
            }
        }
        if ($handler !== null) {
            $downstream = $this->flowTool->call(['of' => self::shortClass((string) $handler->attributes['class']) . '::' . $handler->attributes['method'], 'direction' => 'downstream', 'code' => false, 'depth' => 6]);
            $steps = array_values(array_filter(array_slice(explode("\n", $downstream), 1), fn (string $step): bool => trim($step) !== '' && ! str_starts_with($step, 'Triggers')));
            if ($steps !== []) {
                $lines[] = 'Did not happen for these messages, because this handler failed:';
                foreach (array_slice($steps, 0, 12) as $step) {
                    $lines[] = '  ' . (mb_strlen($step) > 260 ? mb_substr($step, 0, 260) . '…' : $step);
                }
            }
        }

        return $lines;
    }

    /**
     * @return list<array{0: string, 1: string, 2: string}>
     */
    private static function framesOf(string $stackTrace): array
    {
        preg_match_all('/^#\\d+ (\\S+?)\\((\\d+)\\): (.*)$/m', $stackTrace, $frames, PREG_SET_ORDER);

        return array_map(fn (array $frame): array => [$frame[1], $frame[2], $frame[3]], $frames);
    }

    /**
     * @return array{0: class-string, 1: string}|null
     */
    private static function methodOf(string $call): ?array
    {
        if (preg_match('/^([\\w\\\\]+)(?:->|::)(\\w+)\\(/', $call, $match) !== 1 || ! method_exists($match[1], $match[2])) {
            return null;
        }

        return [$match[1], $match[2]];
    }

    private static function isApplicationCall(string $call): bool
    {
        $method = self::methodOf($call);
        if ($method === null) {
            return false;
        }
        $file = (new ReflectionMethod(...$method))->getFileName();

        return $file !== false && self::isApplicationFile($file);
    }

    private static function shortClass(string $class): string
    {
        $position = strrpos($class, '\\');

        return $position === false ? $class : substr($class, $position + 1);
    }

    private static function isApplicationFile(string $file): bool
    {
        return ! str_contains($file, '/vendor/') && ! str_contains($file, '/packages/');
    }

    private static function firstApplicationFrame(string $stackTrace): ?string
    {
        preg_match_all('/^#\\d+ (\\S+?)\\((\\d+)\\): (.*)$/m', $stackTrace, $frames, PREG_SET_ORDER);
        foreach ($frames as [, $file, $line, $call]) {
            if (! str_contains($file, '/vendor/') && ! str_contains($file, '/packages/')) {
                return McpFlowGraph::relative($file) . ':' . $line . ' (' . self::oneLine($call) . ')';
            }
        }

        return null;
    }

    private static function oneLine(string $text): string
    {
        $text = preg_replace('/\s+/', ' ', $text) ?? $text;

        return mb_strlen($text) > 300 ? mb_substr($text, 0, 300) . '…' : $text;
    }
}
