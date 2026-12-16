<?php

declare(strict_types=1);

namespace Ecotone\EventSourcing\Dbal;

use Doctrine\DBAL\Connection;
use Ecotone\Api\EventSourcing\Operator;

/**
 * licence Apache-2.0
 */
interface EventStreamSchema
{
    /**
     * @return array<string>
     */
    public function createTableSql(string $tableName): array;

    /**
     * @return string[] Statements adding the columns loading an aggregate reads, when the existing table does not have them
     */
    public function missingAggregateColumnsSql(Connection $connection, string $tableName): array;

    public function dropTableSql(string $tableName): string;

    public function tableExists(Connection $connection, string $tableName): bool;

    public function quoteIdentifier(string $identifier): string;

    public function metadataFieldExpression(string $field, bool $comparedWithInteger): string;

    public function operatorSql(Operator $operator): string;

    public function booleanLiteral(bool $value): string;
}
