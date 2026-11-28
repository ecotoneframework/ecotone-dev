<?php

declare(strict_types=1);

namespace App\Projection;

use App\Setup\SetupStatus;
use App\Snapshot\ServiceSnapshot;
use DateTimeImmutable;

final class ProjectionOverview
{
    private const PROJECTION_NAME_HEADER = 'ecotone_projection_name';
    private const GATHERING_CHANNEL_HEADER = 'ecotone_gathering_channel_name';

    /**
     * @return list<ProjectionStatus>
     */
    public static function of(ServiceSnapshot $service, int $stalledAfterSeconds, ?RebuildReport $rebuilds = null): array
    {
        $projections = $service->snapshot['projections'] ?? null;
        if (! is_array($projections)) {
            return [];
        }

        $deadLetterChannels = self::deadLetterChannels($service);

        return array_values(array_map(
            fn (array $projection): ProjectionStatus => self::statusOf($projection, $service, $stalledAfterSeconds, $deadLetterChannels, $rebuilds ?? RebuildReport::none()),
            array_filter($projections, static fn (mixed $projection): bool => is_array($projection) && is_string($projection['name'] ?? null)),
        ));
    }

    /**
     * @param list<ProjectionStatus> $statuses
     * @return array{total: int, behind: int, stalled: int, failed: int}
     */
    public static function counts(array $statuses): array
    {
        return [
            'total' => count($statuses),
            'behind' => count(array_filter($statuses, static fn (ProjectionStatus $status): bool => $status->behind)),
            'stalled' => count(array_filter($statuses, static fn (ProjectionStatus $status): bool => $status->state === ProjectionState::Stalled)),
            'failed' => count(array_filter($statuses, static fn (ProjectionStatus $status): bool => $status->state === ProjectionState::Failed)),
        ];
    }

    /**
     * @param array<string, mixed> $projection
     * @param list<array{channel: string, projection: ?string}> $deadLetterChannels
     */
    private static function statusOf(array $projection, ServiceSnapshot $service, int $stalledAfterSeconds, array $deadLetterChannels, RebuildReport $rebuilds): ProjectionStatus
    {
        $name = $projection['name'];
        $asyncChannel = is_string($projection['asyncChannel'] ?? null) ? $projection['asyncChannel'] : null;
        $unavailable = is_string($projection['unavailable'] ?? null) ? $projection['unavailable'] : null;
        $since = isset($service->projectionMovements[$name]['since']) ? new DateTimeImmutable($service->projectionMovements[$name]['since']) : null;
        $unmovedSeconds = $since !== null && $service->lastSeenAt !== null ? $service->lastSeenAt->getTimestamp() - $since->getTimestamp() : 0;
        [$gap, $behind] = self::gapOf($projection);
        $keepsOneState = ($projection['partitioned'] ?? false) !== true && ($projection['mode'] ?? null) !== 'streaming';
        $notInitialized = ($projection['initialization'] ?? null) === 'uninitialized' && $keepsOneState;
        $prepared = ($projection['initialization'] ?? null) === 'prepared' && $keepsOneState;
        $manualKickOff = ($projection['manualKickOff'] ?? false) === true;

        $state = match (true) {
            $rebuilds->isRunning($name) => $rebuilds->latestOf($name)->runningState(),
            $unavailable !== null => ProjectionState::Unknown,
            $asyncChannel !== null && self::failedOn($deadLetterChannels, $asyncChannel, $name) => ProjectionState::Failed,
            $notInitialized && $manualKickOff => ProjectionState::NotInitialized,
            $notInitialized => ProjectionState::WaitingForFirstEvent,
            $prepared => ProjectionState::Prepared,
            $behind && $unmovedSeconds >= $stalledAfterSeconds => ProjectionState::Stalled,
            $behind => ProjectionState::CatchingUp,
            $rebuilds->latestOf($name)?->leftBatchesUnprojected() === true => ProjectionState::RebuildIncomplete,
            default => ProjectionState::UpToDate,
        };

        return new ProjectionStatus(
            $name,
            is_string($projection['mode'] ?? null) ? $projection['mode'] : 'unknown',
            ($projection['partitioned'] ?? false) === true,
            is_string($projection['initialization'] ?? null) ? $projection['initialization'] : null,
            $unavailable === null ? $gap : '—',
            $unavailable === null && $behind,
            $state,
            $since !== null && $service->lastSeenAt !== null ? $unmovedSeconds : null,
            $unavailable,
            is_string($projection['rebuildAsyncChannel'] ?? null) ? $projection['rebuildAsyncChannel'] : null,
            is_string($projection['backfillAsyncChannel'] ?? null) ? $projection['backfillAsyncChannel'] : null,
            $rebuilds->latestOf($name),
            $manualKickOff,
            $notInitialized && $manualKickOff ? SetupStatus::projectionInit(self::frameworkOf($service), $name) : null,
            $asyncChannel,
            self::partitionsOf($projection),
            is_string($projection['rebuildBatchCompletionChannel'] ?? null) ? $projection['rebuildBatchCompletionChannel'] : null,
            is_string($projection['backfillBatchCompletionChannel'] ?? null) ? $projection['backfillBatchCompletionChannel'] : null,
        );
    }

    /**
     * @param array<string, mixed> $projection
     * @return array{total: int, inspected: int, behind: int, atLeast: bool}|null
     */
    private static function partitionsOf(array $projection): ?array
    {
        $partitions = $projection['partitions'] ?? null;
        if (! is_array($partitions)) {
            return null;
        }

        return ['total' => (int) ($partitions['total'] ?? 0), 'inspected' => (int) ($partitions['inspected'] ?? 0), 'behind' => (int) ($partitions['behind'] ?? 0), 'atLeast' => ($partitions['atLeast'] ?? false) === true];
    }

    private static function frameworkOf(ServiceSnapshot $service): string
    {
        return is_string($service->snapshot['overview']['framework'] ?? null) ? $service->snapshot['overview']['framework'] : 'lite';
    }

    /**
     * @param array<string, mixed> $projection
     * @return array{string, bool}
     */
    private static function gapOf(array $projection): array
    {
        $partitions = $projection['partitions'] ?? null;
        if (is_array($partitions)) {
            $plus = ($partitions['atLeast'] ?? false) === true ? '+' : '';

            return [sprintf('%d%s of %d partitions behind', $partitions['behind'] ?? 0, $plus, $partitions['total'] ?? 0), ($partitions['behind'] ?? 0) > 0];
        }

        $eventsBehind = $projection['eventsBehind'] ?? null;
        if (! is_array($eventsBehind)) {
            return ['—', false];
        }
        $events = (int) ($eventsBehind['events'] ?? 0);
        if ($events === 0) {
            return ['0', false];
        }

        return [sprintf('%d%s events behind', $events, ($eventsBehind['atLeast'] ?? false) === true ? '+' : ''), true];
    }

    /**
     * @return list<array{channel: string, projection: ?string}>
     */
    private static function deadLetterChannels(ServiceSnapshot $service): array
    {
        $recent = $service->snapshot['deadLetters']['recent'] ?? null;
        if (! is_array($recent)) {
            return [];
        }

        $failures = [];
        foreach ($recent as $entry) {
            if (is_array($entry) && is_string($entry['channel'] ?? null)) {
                $failures[] = ['channel' => $entry['channel'], 'projection' => self::projectionOf(is_array($entry['headers'] ?? null) ? $entry['headers'] : [])];
            }
        }

        return $failures;
    }

    /**
     * @param array<mixed> $headers
     */
    private static function projectionOf(array $headers): ?string
    {
        if (is_string($headers[self::PROJECTION_NAME_HEADER] ?? null)) {
            return $headers[self::PROJECTION_NAME_HEADER];
        }
        $completion = $headers[self::GATHERING_CHANNEL_HEADER] ?? null;
        if (is_string($completion) && preg_match('/^ecotone\.projection\.(?:rebuild|backfill)\.completion:(.+)$/', $completion, $match) === 1) {
            return $match[1];
        }

        return null;
    }

    /**
     * @param list<array{channel: string, projection: ?string}> $deadLetterChannels
     */
    private static function failedOn(array $deadLetterChannels, string $asyncChannel, string $projection): bool
    {
        foreach ($deadLetterChannels as $failure) {
            if ($failure['channel'] === $asyncChannel && ($failure['projection'] === null || $failure['projection'] === $projection)) {
                return true;
            }
        }

        return false;
    }
}
