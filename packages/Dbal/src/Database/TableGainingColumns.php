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
     * @return string[] Statements adding the required columns an existing table does not have yet; none for a table that does not exist
     */
    public function getMissingColumnsSql(Connection $connection): array;
}
