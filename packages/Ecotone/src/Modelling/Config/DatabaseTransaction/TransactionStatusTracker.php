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
    /**
     * @param OpenTransactions[] $openTransactions
     */
    public function __construct(
        private readonly array $openTransactions
    ) {
    }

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
        if ($this->transactionsOfExecution()->count > 0) {
            return true;
        }

        foreach ($this->openTransactions as $openTransactions) {
            if ($openTransactions->isAnyOpen()) {
                return true;
            }
        }

        return false;
    }

    private function transactionsOfExecution(): ExecutionCount
    {
        return ExecutionScope::stateOf($this, static fn () => new ExecutionCount());
    }
}
