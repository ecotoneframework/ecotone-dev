<?php

declare(strict_types=1);

namespace Ecotone\Messaging\Endpoint\PollingConsumer;

/**
 * licence Apache-2.0
 */
final class EmptyPollsInARow
{
    private int $emptyPolls = 0;
    private int $restarts = 0;

    public function __construct(private readonly int $pollsInCycle)
    {
    }

    public function restarts(): int
    {
        return $this->restarts;
    }

    public function startAgain(): void
    {
        $this->emptyPolls = 0;
        $this->restarts++;
    }

    public function countPollStartedAfter(int $restarts): void
    {
        if ($restarts === $this->restarts) {
            $this->emptyPolls++;
        }
    }

    public function coverWholeCycle(): bool
    {
        return $this->emptyPolls >= $this->pollsInCycle;
    }
}
