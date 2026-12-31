<?php

declare(strict_types=1);

namespace Ecotone\Messaging\Endpoint\PollingConsumer\MessagePoller;

use Ecotone\Api\ExtensionObject\PollingMetadata;
use Ecotone\Api\Gateway\EcotoneClockInterface;
use Ecotone\Api\Scheduling\DatePoint;
use Ecotone\Api\Scheduling\Duration;

/**
 * licence Apache-2.0
 */
final class WaitingAfterEmptyReceives implements PollerReportingLeftMessages
{
    private const GROWING_WAITS_IN_MILLISECONDS = [300, 900, 2700];
    private const SHORTEST_WAIT_IN_MILLISECONDS = [1];

    private int $emptyReceivesInARow = 0;
    private DatePoint $startedAt;

    /**
     * @param non-empty-list<int> $waitsInMilliseconds
     */
    private function __construct(private PollerReportingLeftMessages $messagePoller, private EcotoneClockInterface $clock, private array $waitsInMilliseconds)
    {
        $this->startedAt = $clock->now();
    }

    public static function growing(PollerReportingLeftMessages $messagePoller, EcotoneClockInterface $clock): self
    {
        return new self(messagePoller: $messagePoller, clock: $clock, waitsInMilliseconds: self::GROWING_WAITS_IN_MILLISECONDS);
    }

    public static function shortest(PollerReportingLeftMessages $messagePoller, EcotoneClockInterface $clock): self
    {
        return new self(messagePoller: $messagePoller, clock: $clock, waitsInMilliseconds: self::SHORTEST_WAIT_IN_MILLISECONDS);
    }

    public function poll(PollingMetadata $pollingMetadata): PollOutcome
    {
        $receiveStartedAt = $this->clock->now();
        $outcome = $this->messagePoller->poll($pollingMetadata);
        if ($outcome->message !== null || $outcome->mayHaveLeftMessages) {
            $this->emptyReceivesInARow = 0;

            return $outcome;
        }

        $wait = Duration::milliseconds($this->waitsInMilliseconds[min($this->emptyReceivesInARow, count($this->waitsInMilliseconds) - 1)]);
        $this->emptyReceivesInARow++;
        $nextReceiveAt = $receiveStartedAt->add($wait);
        if ($pollingMetadata->executionTimeLimitInMilliseconds > 0) {
            $nextReceiveAt = min($nextReceiveAt, max(
                $this->startedAt->add(Duration::milliseconds($pollingMetadata->executionTimeLimitInMilliseconds)),
                $receiveStartedAt->add(Duration::milliseconds(self::SHORTEST_WAIT_IN_MILLISECONDS[0])),
            ));
        }
        if ($nextReceiveAt > $this->clock->now()) {
            $this->clock->sleep($nextReceiveAt->durationSince($this->clock->now()));
        }

        return $outcome;
    }

    public function onConsumerStop(): void
    {
        $this->messagePoller->onConsumerStop();
    }
}
