<?php

declare(strict_types=1);

namespace App\Trace;

use App\Snapshot\ServiceScope;
use App\Snapshot\ServiceSnapshot;
use App\Snapshot\ServiceStatus;

final readonly class TraceLoader
{
    public function __construct(private TraceQueries $queries)
    {
    }

    /**
     * @param list<ServiceSnapshot> $snapshots
     */
    public function load(string $traceId, array $snapshots, ?string $chosenRun = null): TraceView
    {
        $asked = [];
        foreach ($snapshots as $snapshot) {
            if ($snapshot->connection() === ServiceStatus::Connected && is_array($snapshot->snapshot['tracing'] ?? null)) {
                $asked[] = ServiceScope::fromKey($snapshot->scope());
            }
        }
        $answers = [];
        foreach ($this->queries->askAll($asked, TraceQuery::trace($traceId)) as $answer) {
            $answers[$answer->service] = $answer;
        }

        $states = [];
        $spans = [];
        $deadLetters = [];
        foreach ($snapshots as $snapshot) {
            $answer = $answers[$snapshot->scope()] ?? null;
            $states[] = [
                'service' => $snapshot->service,
                'tenant' => $snapshot->tenant,
                'state' => match (true) {
                    $answer !== null => $answer->state->value,
                    $snapshot->connection() !== ServiceStatus::Connected => 'not_connected',
                    default => 'tracing_disabled',
                },
                'status' => $snapshot->connection()->name,
                'failure' => $answer?->failure,
                'truncated' => (bool) ($answer?->result['truncated'] ?? false),
                'totalSpans' => (int) ($answer?->result['totalSpans'] ?? 0),
                'sentSpans' => count($answer?->result['spans'] ?? []),
            ];
            $spans[$snapshot->service] = [...($spans[$snapshot->service] ?? []), ...($answer?->result['spans'] ?? [])];
            foreach ($snapshot->snapshot['deadLetters']['recent'] ?? [] as $entry) {
                if (is_string($entry['messageId'] ?? null)) {
                    $deadLetters[$snapshot->service][$entry['messageId']] = $entry;
                }
            }
        }

        return new TraceView($traceId, CrossServiceTrace::merge($spans, $deadLetters, $chosenRun), $states, TraceQueries::anyWaiting(array_values($answers)));
    }
}
