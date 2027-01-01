<?php

declare(strict_types=1);

namespace Ecotone\Modelling\Config\DatabaseTransaction;

/**
 * licence Apache-2.0
 */
interface OpenTransactions
{
    public function isAnyOpen(): bool;
}
