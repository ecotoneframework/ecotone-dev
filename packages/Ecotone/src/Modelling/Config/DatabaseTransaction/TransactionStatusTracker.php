<?php

declare(strict_types=1);

namespace Ecotone\Modelling\Config\DatabaseTransaction;

use Ecotone\Messaging\Execution\ExecutionCount;
use Ecotone\Messaging\Execution\ExecutionScope;

/**
 * licence Apache-2.0
 */
final class TransactionStatusTracker
{
    public function markAsInsideTransaction(): void
    {
        $this->transactionsOfExecution()->count++;
    }

    public function markAsOutsideTransaction(): void
    {
        $this->transactionsOfExecution()->count--;
    }

    public function isInsideTransaction(): bool
    {
        return $this->transactionsOfExecution()->count > 0;
    }

    private function transactionsOfExecution(): ExecutionCount
    {
        return ExecutionScope::stateOf($this, static fn () => new ExecutionCount());
    }
}
