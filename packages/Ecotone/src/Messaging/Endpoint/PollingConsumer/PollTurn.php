<?php

declare(strict_types=1);

namespace Ecotone\Messaging\Endpoint\PollingConsumer;

use Ecotone\Messaging\Execution\ExecutionScope;

/**
 * licence Apache-2.0
 */
final class PollTurn
{
    public function begin(string $turn): void
    {
        $this->turnOfExecution()->turn = $turn;
    }

    public function end(): void
    {
        $this->turnOfExecution()->turn = null;
    }

    public function running(): ?string
    {
        return $this->turnOfExecution()->turn;
    }

    private function turnOfExecution(): PollTurnOfExecution
    {
        return ExecutionScope::stateOf($this, static fn () => new PollTurnOfExecution());
    }
}
