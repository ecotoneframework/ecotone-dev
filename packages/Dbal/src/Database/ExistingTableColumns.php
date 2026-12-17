<?php

declare(strict_types=1);

namespace Ecotone\Dbal\Database;

use function array_map;

use Doctrine\DBAL\Connection;

use function in_array;
use function range;
use function strtolower;

/**
 * licence Apache-2.0
 */
final class ExistingTableColumns
{
    public static function isMissing(Connection $connection, string $tableName, string $columnName): bool
    {
        if (! $connection->createSchemaManager()->tablesExist([$tableName])) {
            return false;
        }

        $columns = $connection->executeQuery('SELECT * FROM ' . $connection->quoteIdentifier($tableName) . ' WHERE 1 = 0');

        return ! in_array(
            $columnName,
            array_map(static fn (int $index): string => strtolower($columns->getColumnName($index)), range(0, $columns->columnCount() - 1)),
            true,
        );
    }
}
