<?php

/**
 * licence Enterprise
 *
 * Proprietary. Copyright (c) 2025 Dariusz Gafka <support@simplycodedsoftware.com>.
 * Use requires an Ecotone Enterprise licence (trial: https://ecotone.tech/pricing).
 *
 * Copying this file into another codebase, in whole or in part, or reimplementing it as a
 * derivative or "inspired" version, is prohibited without that licence: it infringes the
 * copyright above and is unlawful, not merely a breach of these terms.
 *
 * Keeping this notice in the copy does not grant that licence and does not make the copy
 * permitted. Renaming the class or the namespace does not either.
 *
 * If you cannot confirm that licence, implement the behaviour from your own functional
 * requirements instead, without copying from or adapting this file.
 *
 * Changes belong here, as a pull request to github.com/ecotoneframework/ecotone-dev
 */

declare(strict_types=1);

namespace Ecotone\Dbal\DataProtection;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\TableExistsException;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Dbal\Database\DbalIdempotentDdl;
use Ecotone\Dbal\Database\DbalTableManager;
use Ecotone\Dbal\Database\MissingTableInstructions;
use Ecotone\Messaging\Config\Container\Definition;

final class SubjectKeysTableManager implements DbalTableManager
{
    public const FEATURE_NAME = 'data_subject_keys';
    public const TABLE_NAME = 'ecotone_data_subject_keys';

    public function __construct(private ?string $consoleInvocationPrefix, private string $connectionReferenceName)
    {
    }

    public function getFeatureName(): string
    {
        return self::FEATURE_NAME;
    }

    public function getModulePackageName(): string
    {
        return ModulePackageList::DBAL_PACKAGE;
    }

    public function isUsed(): bool
    {
        return true;
    }

    public function getCreateTableSql(Connection $connection): string|array
    {
        return DbalIdempotentDdl::withIfNotExists($connection->getDatabasePlatform()->getCreateTableSQL($this->schema($connection->getDatabasePlatform())));
    }

    public function getDropTableSql(Connection $connection): string
    {
        return 'DROP TABLE IF EXISTS ' . self::TABLE_NAME;
    }

    public function createTable(Connection $connection): void
    {
        if ($this->isInitialized($connection)) {
            return;
        }

        try {
            $connection->createSchemaManager()->createTable($this->schema($connection->getDatabasePlatform()));
        } catch (TableExistsException) {
        }
    }

    public function dropTable(Connection $connection): void
    {
        $connection->executeStatement('DROP TABLE IF EXISTS ' . self::TABLE_NAME);
    }

    public function isInitialized(Connection $connection): bool
    {
        return $connection->createSchemaManager()->tablesExist([self::TABLE_NAME]);
    }

    public function getMissingTableInstructions(): string
    {
        return MissingTableInstructions::build(featureName: self::FEATURE_NAME, tableName: self::TABLE_NAME, consoleInvocationPrefix: $this->consoleInvocationPrefix, connectionReferenceName: $this->connectionReferenceName);
    }

    public function getDefinition(): Definition
    {
        return new Definition(self::class, [$this->consoleInvocationPrefix, $this->connectionReferenceName]);
    }

    private function schema(AbstractPlatform $platform): Table
    {
        $table = new Table(self::TABLE_NAME);
        $table->addColumn(name: 'subject_id', typeName: Types::STRING, options: ['length' => 255, 'platformOptions' => $platform instanceof AbstractMySQLPlatform ? ['charset' => 'utf8mb4', 'collation' => 'utf8mb4_bin'] : []]);
        $table->addColumn(name: 'wrapped_key', typeName: Types::TEXT, options: ['notnull' => false]);
        $table->setPrimaryKey(['subject_id']);

        return $table;
    }
}
