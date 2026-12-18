<?php

declare(strict_types=1);

namespace App\Home;

use App\Projection\ProjectionOverview;
use App\Projection\ProjectionState;
use App\Projection\RebuildReport;
use App\Projection\RebuildTrackings;
use App\Settings\PulseSettings;
use App\Setup\SetupStatus;
use App\Snapshot\ChannelDepth;
use App\Snapshot\ServiceSnapshot;
use App\Snapshot\ServiceStatus;
use App\Snapshot\SnapshotRequester;
use App\Ui\LicenceExpiry;
use App\Ui\ProjectionList;
use App\Ui\Status;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final readonly class ScopeProblems
{
    public function __construct(
        private PulseSettings $settings,
        private RebuildTrackings $trackings,
        private UrlGeneratorInterface $urls,
        #[Autowire(service: 'pulse.clock')] private ClockInterface $clock,
    ) {
    }

    /**
     * @return list<Problem>
     */
    public function of(ServiceSnapshot $scope, ?string $newestVersion): array
    {
        $problems = match ($scope->connection()) {
            ServiceStatus::Unreachable => [new Problem(Severity::Critical, 'unreachable', 'Not answering the snapshot request' . ($scope->requestFailure === null ? '' : ': ' . $scope->requestFailure), $this->hub($scope)), ...$this->fromLastAnswer($scope, $newestVersion)],
            ServiceStatus::ChannelMissing => [new Problem(Severity::Critical, 'channel-missing', sprintf('Request channel "%s" does not exist on the broker', $scope->channel), $this->hub($scope)), ...$this->fromLastAnswer($scope, $newestVersion)],
            ServiceStatus::Waiting => $this->fromLastAnswer($scope, $newestVersion),
            ServiceStatus::Connected => $scope->hasSnapshot() ? $this->measured($scope, $newestVersion) : [],
        };
        $refusal = $scope->refusalOf(SnapshotRequester::ROUTING_KEY);
        if ($refusal !== null) {
            $problems[] = new Problem(Severity::Critical, 'snapshot-refused', sprintf('Refused the snapshot request: %s', $refusal), $this->hub($scope));
        }
        usort($problems, static fn (Problem $first, Problem $second): int => $second->severity->weight() <=> $first->severity->weight());

        return $problems;
    }

    /**
     * @return list<Problem>
     */
    private function fromLastAnswer(ServiceSnapshot $scope, ?string $newestVersion): array
    {
        return $scope->hasSnapshot() ? array_map(static fn (Problem $problem): Problem => $problem->fromLastAnswer(), $this->measured($scope, $newestVersion)) : [];
    }

    /**
     * @return list<Problem>
     */
    private function measured(ServiceSnapshot $scope, ?string $newestVersion): array
    {
        $rebuilds = $this->hasProjections($scope) ? $this->trackings->askAndReadLastKnownOf($scope) : RebuildReport::none();

        return [
            ...$this->versionDrift($scope, $newestVersion),
            ...$this->licence($scope),
            ...$this->setup($scope),
            ...$this->channels($scope),
            ...$this->projections($scope, $rebuilds),
            ...$this->rebuilds($scope, $rebuilds),
            ...$this->deadLetters($scope),
        ];
    }

    /**
     * @return list<Problem>
     */
    private function versionDrift(ServiceSnapshot $scope, ?string $newestVersion): array
    {
        $version = $scope->ecotoneVersion();
        if ($newestVersion === null || $version === null || version_compare($version, $newestVersion, '>=')) {
            return [];
        }

        return [new Problem(Severity::Warning, 'version-drift', sprintf('Runs Ecotone %s while another service runs %s', $version, $newestVersion), $this->urls->generate('services'))];
    }

    /**
     * @return list<Problem>
     */
    private function licence(ServiceSnapshot $scope): array
    {
        $expiry = LicenceExpiry::of($scope->snapshot, $this->clock->now());

        return match ($expiry?->status()) {
            Status::Critical => [new Problem(severity: Severity::Critical, kind: 'licence-expiring', text: $expiry->sentence(), href: $this->hub($scope))],
            Status::Warning => [new Problem(severity: Severity::Warning, kind: 'licence-expiring', text: $expiry->sentence(), href: $this->hub($scope))],
            default => [],
        };
    }

    /**
     * @return list<Problem>
     */
    private function setup(ServiceSnapshot $scope): array
    {
        $href = $this->urls->generate('service_configuration', array_filter(['service' => $scope->service, 'tenant' => $scope->tenant])) . '#setup';
        $status = SetupStatus::of($scope);
        $problems = [];
        foreach ($status->missing() as $item) {
            $problems[] = new Problem(Severity::Critical, $item->kind === 'table' ? 'table-missing' : 'channel-not-set-up', $item->kind === 'table' ? sprintf('Table for %s missing on %s', $item->key, $item->connection) : sprintf('Channel %s not set up', $item->key), $href);
        }
        foreach ($status->unknown() as $item) {
            $problems[] = new Problem(Severity::Warning, 'setup-unknown', sprintf('Setup of %s could not be checked: %s', $item->connection ?? 'channel ' . $item->key, strtok((string) $item->error, "\n")), $href);
        }
        foreach ($status->sectionErrors as $section => $reason) {
            $problems[] = new Problem(Severity::Warning, 'section-failed', sprintf('%s could not be read: %s', $section, strtok($reason, "\n")), $href);
        }

        return $problems;
    }

    /**
     * @return list<Problem>
     */
    private function channels(ServiceSnapshot $scope): array
    {
        $problems = [];
        foreach (ChannelDepth::of($scope, $this->settings->queueThresholds, $this->settings->channelStalledAfterSeconds) as $depth) {
            if ($depth->notDrainingSeconds !== null) {
                $problems[] = new Problem(
                    Severity::Warning,
                    'channel-not-draining',
                    sprintf('%s: %s ready, count not falling for %d min. %s%s', $depth->name, self::number((int) $depth->ready), intdiv($depth->notDrainingSeconds, 60), $depth->runCommand() === null ? 'No polling consumer runs this channel' : sprintf('Start `%s`', $depth->runCommand()), $depth->handlers === [] ? '' : sprintf(' (handles %s)', implode(', ', $depth->handlers))),
                    $this->channelsOf($scope),
                    $depth->name,
                );
            }
            if (! in_array($depth->level, ['warning', 'critical'], true)) {
                continue;
            }
            $problems[] = new Problem(
                $depth->level === 'critical' ? Severity::Critical : Severity::Warning,
                'queue-' . $depth->level,
                sprintf('%s: %s ready (%s)', $depth->name, self::number((int) $depth->ready), $depth->level),
                $this->channelsOf($scope),
                $depth->name,
            );
        }

        return $problems;
    }

    /**
     * @return list<Problem>
     */
    private function projections(ServiceSnapshot $scope, RebuildReport $rebuilds): array
    {
        $problems = [];
        foreach (ProjectionOverview::of($scope, $this->settings->projectionStalledAfterSeconds, $rebuilds) as $projection) {
            $href = $this->projectionHref($scope, $projection->name);
            $problem = match ($projection->state) {
                ProjectionState::Failed => new Problem(Severity::Error, 'projection-failed', sprintf('%s failed: its channel has dead letters', $projection->name), $href, $projection->name),
                ProjectionState::Stalled => new Problem(Severity::Warning, 'projection-stalled', sprintf('%s stalled %d min', $projection->name, intdiv((int) $projection->changedSecondsAgo, 60)), $href, $projection->name),
                ProjectionState::CatchingUp => new Problem(Severity::Warning, 'projection-behind', sprintf('%s behind: %s', $projection->name, $projection->gap), $href, $projection->name),
                ProjectionState::RebuildIncomplete => new Problem(Severity::Warning, 'projection-rebuild-incomplete', sprintf('%s: its latest rebuild ended before projecting every batch; rebuild it again', $projection->name), $href, $projection->name),
                default => null,
            };
            if ($problem !== null) {
                $problems[] = $problem;
            }
        }

        return $problems;
    }

    /**
     * @return list<Problem>
     */
    private function rebuilds(ServiceSnapshot $scope, RebuildReport $report): array
    {
        $problems = [];
        $seen = [];
        foreach ($report->rebuilds as $rebuild) {
            if (isset($seen[$rebuild->projection])) {
                continue;
            }
            $seen[$rebuild->projection] = true;
            $href = $this->projectionHref($scope, $rebuild->projection);
            if ($rebuild->isRunning()) {
                $problems[] = new Problem(Severity::Info, $rebuild->kind . '-running', sprintf('%s %s%s', $rebuild->projection, $rebuild->gerund(), $rebuild->elapsed() === null ? '' : ' for ' . $rebuild->elapsed()), $href);
            } elseif ($rebuild->state === 'failed') {
                $problems[] = new Problem(Severity::Warning, $rebuild->kind . '-failed', sprintf('%s %s waits for a failed batch to be replayed', $rebuild->projection, $rebuild->noun()), $href);
            }
        }

        return $problems;
    }

    /**
     * @return list<Problem>
     */
    private function deadLetters(ServiceSnapshot $scope): array
    {
        $problems = [];
        if ($scope->deadLettersGrewBy > 0) {
            $problems[] = new Problem(Severity::Error, 'dead-letters-growing', sprintf('Dead letters growing: %d new since the last snapshot', $scope->deadLettersGrewBy), $this->urls->generate('dead_letters', ['service' => $scope->scope()]));
        }
        foreach ($scope->snapshot['deadLetters']['groups'] ?? [] as $group) {
            if (! is_array($group)) {
                continue;
            }
            $count = (int) ($group['count'] ?? 0);
            $name = ($group['messageName'] ?? '') ?: '(unnamed)';
            $problems[] = new Problem(
                Severity::Error,
                'dead-letters',
                sprintf('%d %s in %s', $count, $count === 1 ? 'failure' : 'failures', $name),
                $this->urls->generate('dead_letters', ['service' => $scope->scope(), 'failureId' => (string) ($group['failureId'] ?? '')]),
                (string) ($group['failureId'] ?? ''),
            );
        }

        return $problems;
    }

    private function hasProjections(ServiceSnapshot $scope): bool
    {
        return is_array($scope->snapshot['projections'] ?? null) && $scope->snapshot['projections'] !== [];
    }

    private function projectionHref(ServiceSnapshot $scope, string $projection): string
    {
        return $this->urls->generate('service_projections', ['service' => $scope->scope()]) . '#' . ProjectionList::anchorFor($scope, $projection);
    }

    private function channelsOf(ServiceSnapshot $scope): string
    {
        return $this->urls->generate('service_channels', array_filter(['service' => $scope->service, 'tenant' => $scope->tenant]));
    }

    private function hub(ServiceSnapshot $scope): string
    {
        return $this->urls->generate('service_hub', array_filter(['service' => $scope->service, 'tenant' => $scope->tenant]));
    }

    private static function number(int $value): string
    {
        return number_format($value, 0, '', ' ');
    }
}
