<?php

declare(strict_types=1);

namespace Ecotone\Dbal\Database;

use Doctrine\DBAL\Connection;

/**
 * licence Apache-2.0
 */
interface TableGainingColumns
{
    /**
     * @return string[]
     */
    public function getMissingColumnsSql(Connection $connection): array;
}
