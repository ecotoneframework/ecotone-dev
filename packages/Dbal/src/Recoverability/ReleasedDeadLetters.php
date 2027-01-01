<?php

declare(strict_types=1);

namespace Ecotone\Dbal\Recoverability;

use Closure;
use Ecotone\Messaging\Execution\ExecutionList;
use Ecotone\Messaging\Execution\ExecutionScope;

/**
 * licence Apache-2.0
 */
final class ReleasedDeadLetters
{
    public function replayThenDelete(string $deadLetterId, DeadLetterStore $deadLetterStore, Closure $replay): void
    {
        $released = $this->released();
        $releasedBefore = $released->items[$deadLetterId] ?? null;
        $released->items[$deadLetterId] = $deadLetterStore;
        try {
            $replay();
            $this->deleteOnce($deadLetterId);
        } finally {
            if ($releasedBefore === null) {
                unset($released->items[$deadLetterId]);
            } else {
                $released->items[$deadLetterId] = $releasedBefore;
            }
        }
    }

    public function deleteOnce(string $deadLetterId): void
    {
        $deadLetterStore = $this->released()->items[$deadLetterId] ?? null;
        if ($deadLetterStore === null) {
            return;
        }

        $deadLetterStore->delete($deadLetterId);
        unset($this->released()->items[$deadLetterId]);
    }

    private function released(): ExecutionList
    {
        return ExecutionScope::stateOf($this, static fn () => new ExecutionList());
    }
}
