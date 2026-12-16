<?php

declare(strict_types=1);

namespace Ecotone\Dbal\Database;

use function array_map;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Column;

use function in_array;
use function strtolower;

/**
 * licence Apache-2.0
 */
final class ExistingTableColumns
{
    public static function isMissing(Connection $connection, string $tableName, string $columnName): bool
    {
        $columns = $connection->createSchemaManager()->listTableColumns($tableName);

        return $columns !== [] && ! in_array(
            $columnName,
            array_map(static fn (Column $column): string => strtolower($column->getName()), $columns),
            true,
        );
    }
}
