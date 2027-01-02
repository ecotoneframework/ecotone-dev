<?php

declare(strict_types=1);

namespace Ecotone\Dbal\DbalTransaction;

use Ecotone\Api\Interceptor\MethodInvocation;
use Ecotone\Modelling\Config\DatabaseTransaction\TransactionStatusTracker;

/**
 * licence Apache-2.0
 */
final class AlreadyOpenTransactionInterceptor
{
    public function __construct(
        private readonly TransactionsOnConnections $transactionsOnConnections,
        private readonly TransactionStatusTracker $transactionStatusTracker,
    ) {
    }

    public function markWhenOpen(MethodInvocation $methodInvocation): mixed
    {
        if (! $this->transactionsOnConnections->mayHaveOpenTransaction()) {
            return $methodInvocation->proceed();
        }

        $this->transactionStatusTracker->markAsInsideTransaction();
        try {
            return $methodInvocation->proceed();
        } finally {
            $this->transactionStatusTracker->markAsOutsideTransaction();
        }
    }
}
