<?php

declare(strict_types=1);

namespace Ecotone\Dbal\Connection;

use Doctrine\DBAL\Connection;

/**
 * licence Apache-2.0
 */
interface ConnectionInUse
{
    public function connectionInUse(): ?Connection;
}
