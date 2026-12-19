<?php

declare(strict_types=1);

namespace App\Snapshot;

use App\Settings\QueueThresholds;
use App\Settings\Transport;
use App\Ui\Status;
use DateTimeImmutable;

final readonly class ChannelDepth
{
    public function __construct(
        public string $name,
        public string $kind,
        public ?int $ready,
        public ?int $delayed,
        public ?int $inFlight,
        public ?int $consumers,
        public ?string $probeError,
        public string $level,
        public bool $perTenant,
        public ?string $consumerToRun = null,
        public array $handlers = [],
        public ?bool $setUp = null,
        public ?int $notDrainingSeconds = null,
        public ?string $transport = null,
        public ?string $answersPulseFor = null,
    ) {
    }

    /**
     * @return list<self>
     */
    public static function of(ServiceSnapshot $snapshot, QueueThresholds $thresholds, int $stalledAfterSeconds): array
    {
        $channels = $snapshot->snapshot['channels'] ?? [];
        if (! is_array($channels)) {
            return [];
        }

        $pulseReplyChannels = $snapshot->pulseReplyChannels();
        $depths = [];
        foreach ($channels as $channel) {
            if (! is_array($channel) || ! is_string($channel['name'] ?? null)) {
                continue;
            }
            $ready = self::count($channel, 'ready');
            $depth = new self(
                name: $channel['name'],
                kind: is_string($channel['kind'] ?? null) ? $channel['kind'] : 'queue',
                ready: $ready,
                delayed: self::count($channel, 'delayed'),
                inFlight: self::count($channel, 'inFlight'),
                consumers: self::count($channel, 'consumers'),
                probeError: is_string($channel['probeError'] ?? null) ? $channel['probeError'] : null,
                level: $thresholds->levelOf($snapshot->service, $channel['name'], $ready),
                perTenant: ($channel['perTenant'] ?? false) === true,
                consumerToRun: is_string($channel['consumerToRun'] ?? null) ? $channel['consumerToRun'] : null,
                handlers: is_array($channel['handlers'] ?? null) ? array_values(array_filter($channel['handlers'], is_string(...))) : [],
                setUp: is_bool($channel['setUp'] ?? null) ? $channel['setUp'] : null,
                notDrainingSeconds: self::notDrainingSeconds($snapshot, $channel['name'], $ready, $stalledAfterSeconds),
                transport: is_string($channel['transport'] ?? null) ? $channel['transport'] : null,
                answersPulseFor: in_array($channel['name'], $pulseReplyChannels, true) ? $snapshot->service : null,
            );
            if ($depth->answersPulseFor === null || $depth->pulseDoesNotReadIt()) {
                $depths[] = $depth;
            }
        }

        return $depths;
    }

    private const IN_MEMORY = 'in_memory';
    private const DATABASE = 'dbal';

    public function transportLabel(): string
    {
        return $this->transport === null ? 'not reported' : Transport::labelOf($this->transport);
    }

    public function listsDelayedMessages(): bool
    {
        return $this->transport === self::DATABASE;
    }

    public function transportIsReported(): bool
    {
        return $this->transport !== null;
    }

    /**
     * @param list<self> $depths
     * @return list<string>
     */
    public static function unreportedByTransport(array $depths): array
    {
        $byTransport = [];
        foreach ($depths as $depth) {
            if ($depth->isListedByItsTransport()) {
                $byTransport[$depth->transport][] = $depth;
            }
        }
        $sentences = [];
        foreach ($byTransport as $channels) {
            $reported = [];
            $unreported = [];
            $waiting = $channels[0]->transport === 'kafka' ? "waiting (the consumer group's lag)" : 'waiting';
            foreach ([$waiting => 'ready', 'scheduled' => 'delayed', 'being handled' => 'inFlight', 'running consumers' => 'consumers'] as $label => $count) {
                if (array_filter($channels, static fn (self $depth): bool => $depth->{$count} !== null) === []) {
                    $unreported[] = $label;
                } else {
                    $reported[] = $label;
                }
            }
            $sentences[] = sprintf('%s reports %s%s.', ucfirst($channels[0]->transportLabel()), $reported === [] ? 'nothing' : self::listed($reported, 'and'), $unreported === [] ? '' : '; not ' . self::listed($unreported, 'or'));
        }

        return $sentences;
    }

    public function isListedByItsTransport(): bool
    {
        return $this->transport !== null && $this->transport !== self::IN_MEMORY && $this->probeError === null;
    }

    /**
     * @param non-empty-list<string> $items
     */
    private static function listed(array $items, string $conjunction): string
    {
        return count($items) === 1 ? $items[0] : implode(', ', array_slice($items, 0, -1)) . ' ' . $conjunction . ' ' . $items[count($items) - 1];
    }

    public function pulseDoesNotReadIt(): bool
    {
        return $this->answersPulseFor !== null && ($this->consumers === 0 || $this->needsAttention());
    }

    public function pulseReplyWarning(): ?string
    {
        return match (true) {
            ! $this->pulseDoesNotReadIt() => null,
            $this->consumers === 0 => sprintf('%1$s answers Pulse through this channel, and no consumer reads it, so Pulse stops hearing from %1$s. Start the consumer of %2$s in Pulse: bin/console ecotone:run %2$s.', $this->answersPulseFor, $this->name),
            default => sprintf('%1$s answers Pulse through this channel, and its answers pile up here, so Pulse shows %1$s late or not at all. Check that the consumer of %2$s runs in Pulse: bin/console ecotone:run %2$s.', $this->answersPulseFor, $this->name),
        };
    }

    public function needsAttention(): bool
    {
        return in_array($this->level, ['warning', 'critical'], true) || $this->notDrainingSeconds !== null || $this->setUp === false;
    }

    public function status(): Status
    {
        return match (true) {
            $this->level === 'critical' || $this->setUp === false => Status::Critical,
            $this->level === 'warning' || $this->notDrainingSeconds !== null => Status::Warning,
            default => Status::Ok,
        };
    }

    public function depthReason(bool $measuredPerTenant): ?string
    {
        return match (true) {
            $this->ready !== null => null,
            $this->probeError !== null => sprintf('Pulse could not read the depth of %s: %s', $this->name, $this->probeError),
            $measuredPerTenant => sprintf('%s is on the tenant connection, so its depth is measured per tenant. Pick a tenant to see it.', $this->name),
            default => sprintf('The transport of %s does not report how many messages wait on it. That is normal for this kind of channel and not a fault: Pulse just cannot show its depth.', $this->name),
        };
    }

    public function depthShortReason(bool $measuredPerTenant): ?string
    {
        return match (true) {
            $this->ready !== null => null,
            $this->probeError !== null => 'depth could not be read',
            $measuredPerTenant => 'depth measured per tenant',
            default => 'its transport does not report queue size, so Pulse cannot tell whether messages pile up there; that is a limit of the transport, not a fault',
        };
    }

    /**
     * @param list<self> $depths
     * @return list<self>
     */
    public static function byUrgency(array $depths): array
    {
        $ranked = array_map(static fn (self $depth, int $position): array => [$depth, $position], $depths, array_keys($depths));
        usort($ranked, static fn (array $first, array $second): int => [-$first[0]->urgency(), $first[1]] <=> [-$second[0]->urgency(), $second[1]]);

        return array_column($ranked, 0);
    }

    /**
     * @param list<self> $depths
     */
    public static function stateOf(array $depths): string
    {
        $over = count(array_filter($depths, static fn (self $depth): bool => in_array($depth->level, ['warning', 'critical'], true)));
        $notDraining = count(array_filter($depths, static fn (self $depth): bool => $depth->notDrainingSeconds !== null));
        $notSetUp = count(array_filter($depths, static fn (self $depth): bool => $depth->setUp === false));
        $sized = array_map(static fn (self $depth): string => $depth->name, array_filter($depths, static fn (self $depth): bool => $depth->ready !== null));
        $unknown = count(array_filter($depths, static fn (self $depth): bool => $depth->ready === null && $depth->setUp !== false && ! in_array($depth->name, $sized, true)));
        $parts = array_filter([
            $over > 0 ? sprintf('%d over %s threshold', $over, $over === 1 ? 'its' : 'their') : null,
            $notDraining > 0 ? sprintf('%d not draining', $notDraining) : null,
            $notSetUp > 0 ? sprintf('%d not set up', $notSetUp) : null,
        ]);

        if ($unknown === 0) {
            return $parts === [] ? 'none stuck' : implode(' · ', $parts);
        }
        $notStuck = count(array_filter($depths, static fn (self $depth): bool => $depth->ready !== null && ! $depth->needsAttention()));

        return implode(' · ', [...$parts, ...($notStuck > 0 ? [sprintf('%d not stuck', $notStuck)] : []), sprintf('%d size unknown', $unknown)]);
    }

    /**
     * @param list<self> $depths
     */
    public static function statusOf(array $depths): Status
    {
        return Status::worstOf(...array_map(static fn (self $depth): Status => $depth->status(), $depths));
    }

    private function urgency(): int
    {
        return match (true) {
            $this->status() === Status::Critical => 4,
            $this->status() === Status::Warning => 3,
            $this->ready === null => 2,
            ($this->ready ?? 0) > 0 => 1,
            default => 0,
        };
    }

    public function runCommand(): ?string
    {
        return $this->consumerToRun === null ? null : 'ecotone:run ' . $this->consumerToRun;
    }

    /**
     * @param list<self> $depths
     */
    public static function overThreshold(array $depths): int
    {
        return count(array_filter($depths, static fn (self $depth) => in_array($depth->level, ['warning', 'critical'], true)));
    }

    private static function notDrainingSeconds(ServiceSnapshot $snapshot, string $name, ?int $ready, int $stalledAfterSeconds): ?int
    {
        $since = $snapshot->channelMovements[$name]['since'] ?? null;
        if ($ready === null || $ready <= 0 || $since === null || $snapshot->lastSeenAt === null) {
            return null;
        }

        $seconds = $snapshot->lastSeenAt->getTimestamp() - (new DateTimeImmutable($since))->getTimestamp();

        return $seconds > $stalledAfterSeconds ? $seconds : null;
    }

    /**
     * @param array<mixed> $channel
     */
    private static function count(array $channel, string $field): ?int
    {
        return is_int($channel[$field] ?? null) ? $channel[$field] : null;
    }
}
