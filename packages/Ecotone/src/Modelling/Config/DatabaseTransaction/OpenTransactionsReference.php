<?php

declare(strict_types=1);

namespace Ecotone\Modelling\Config\DatabaseTransaction;

/**
 * licence Apache-2.0
 */
final class OpenTransactionsReference
{
    public function __construct(public readonly string $referenceName)
    {
    }
}
