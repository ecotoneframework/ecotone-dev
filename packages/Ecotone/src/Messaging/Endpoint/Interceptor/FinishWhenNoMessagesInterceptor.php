<?php

declare(strict_types=1);

namespace Ecotone\Messaging\Endpoint\Interceptor;

use Ecotone\Messaging\Endpoint\ConsumerInterceptor;
use Ecotone\Messaging\Endpoint\ConsumerInterceptorTrait;
use Ecotone\Messaging\Endpoint\PollingConsumer\EmptyPollsInARow;
use Throwable;

/**
 * licence Apache-2.0
 */
class FinishWhenNoMessagesInterceptor implements ConsumerInterceptor
{
    use ConsumerInterceptorTrait;

    private int $restartsBeforePoll = 0;
    private bool $receivedMessage = false;

    public function __construct(private EmptyPollsInARow $emptyPollsInARow)
    {
    }

    public function shouldBeStopped(): bool
    {
        return $this->emptyPollsInARow->coverWholeCycle();
    }

    public function preRun(): void
    {
        $this->restartsBeforePoll = $this->emptyPollsInARow->restarts();
        $this->receivedMessage = false;
    }

    public function postReceive(bool $messageLeftWaiting): void
    {
        $this->receivedMessage = $messageLeftWaiting;
        if ($messageLeftWaiting) {
            $this->emptyPollsInARow->startAgain();

            return;
        }

        $this->emptyPollsInARow->countPollStartedAfter($this->restartsBeforePoll);
    }

    public function postRun(?Throwable $unhandledFailure): void
    {
        if ($this->receivedMessage || $unhandledFailure !== null) {
            $this->emptyPollsInARow->startAgain();
        }
    }
}
