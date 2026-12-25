<?php

/*
 * licence Apache-2.0
 */
declare(strict_types=1);

namespace Ecotone\Projecting;

use Ecotone\Api\ErrorCode\ProjectingErrorCode;
use Ecotone\Messaging\MessagingException;

class NoOpTransaction implements Transaction
{
    private bool $isTransactionClosed = false;
    public function commit(): void
    {
        if ($this->isTransactionClosed) {
            throw MessagingException::create('Trying to commit transaction that is not active', ProjectingErrorCode::CommitOfInactiveTransaction);
        }
        $this->isTransactionClosed = true;
    }

    public function rollBack(): void
    {
        if ($this->isTransactionClosed) {
            throw MessagingException::create('Trying to rollback transaction that is not active', ProjectingErrorCode::RollbackOfInactiveTransaction);
        }
        $this->isTransactionClosed = true;
    }
}
