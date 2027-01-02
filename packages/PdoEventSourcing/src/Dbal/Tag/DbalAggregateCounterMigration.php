<?php

declare(strict_types=1);

namespace Ecotone\EventSourcing\Dbal\Tag;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Ecotone\Api\EventSourcing\ErrorCode\DbalEventSourcingErrorCode;
use Ecotone\Api\Messaging\ConcurrencyException;
use Ecotone\EventSourcing\Database\TagTableManager;
use Ecotone\EventSourcing\StreamTableRegistry;
use Ecotone\EventSourcing\Tagging\AggregateCounterTag;
use Ecotone\Messaging\Config\ConfigurationException;
use Ecotone\Modelling\AggregateIdString;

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
final class DbalAggregateCounterMigration
{
    public function __construct(private readonly DbalTagTables $tables)
    {
    }

    /**
     * @param string[] $identifierNames
     */
    public function migrate(Connection $connection, string $aggregateType, array $identifierNames): int
    {
        return $this->tables->raisingMissingTablesInstruction(
            StreamTableRegistry::DEFAULT_STREAM,
            fn () => $this->moveCounters(connection: $connection, aggregateType: $aggregateType, identifierNames: $identifierNames)
        );
    }

    /**
     * @param string[] $identifierNames
     */
    private function moveCounters(Connection $connection, string $aggregateType, array $identifierNames): int
    {
        $name = AggregateCounterTag::nameFor($aggregateType);
        $table = TaggedEventSchemaFactory::for($connection)->quoteIdentifier(TagTableManager::TAG_VERSIONS_TABLE);
        $groups = $this->groupCounters(connection: $connection, table: $table, name: $name, identifierNames: $identifierNames);
        $changed = 0;
        foreach ($groups as $ordered => $versions) {
            if (count($versions) === 1 && isset($versions[$ordered])) {
                continue;
            }

            $this->moveCounter(connection: $connection, table: $table, name: $name, ordered: $ordered, versions: $versions);
            ++$changed;
        }

        return $changed;
    }

    /**
     * @param string[] $identifierNames
     * @return array<string, array<string, int>>
     */
    private function groupCounters(Connection $connection, string $table, string $name, array $identifierNames): array
    {
        $groups = [];
        foreach ($connection->iterateAssociative("SELECT tag_value, version FROM {$table} WHERE tag_name = ? ORDER BY tag_value", [$name]) as $row) {
            $value = $row['tag_value'];
            $identifiers = AggregateIdString::identifiersIn($value);
            if ($identifiers === null
                || count($identifiers) !== count($identifierNames)
                || array_diff($identifierNames, array_keys($identifiers)) !== []
                || array_filter($identifiers, 'is_string') !== $identifiers
            ) {
                throw ConfigurationException::create(
                    "Counter {$name}={$value} in ecotone_tag_versions does not match the aggregate. Restore its identifier names and string values before retrying the migration.",
                    DbalEventSourcingErrorCode::InvalidCompositeCounter
                );
            }

            $ordered = AggregateIdString::from($identifiers);
            if ($row['version'] > 0 && array_filter($groups[$ordered] ?? [])) {
                throw ConfigurationException::create(
                    "Several nonzero counters in ecotone_tag_versions identify {$name}={$ordered}. Reconcile the saves against your records, retain one authoritative counter and rerun the migration before restarting writers.",
                    DbalEventSourcingErrorCode::ConflictingAggregateCounters
                );
            }
            $groups[$ordered][$value] = (int) $row['version'];
        }

        return $groups;
    }

    /**
     * @param array<string, int> $versions
     */
    private function moveCounter(Connection $connection, string $table, string $name, string $ordered, array $versions): void
    {
        $source = array_key_first(array_filter($versions)) ?? $ordered;
        if (! isset($versions[$source])) {
            $source = array_key_first($versions);
        }

        foreach (array_keys($versions) as $value) {
            if ($value !== $source) {
                $this->write(connection: $connection, sql: "DELETE FROM {$table} WHERE tag_name = ? AND tag_value = ? AND version = 0", parameters: [$name, $value], name: $name);
            }
        }

        if ($source !== $ordered) {
            $this->write(connection: $connection, sql: "UPDATE {$table} SET tag_value = ? WHERE tag_name = ? AND tag_value = ? AND version = ?", parameters: [$ordered, $name, $source, $versions[$source]], name: $name);
        }
    }

    /**
     * @param list<string|int> $parameters
     */
    private function write(Connection $connection, string $sql, array $parameters, string $name): void
    {
        try {
            if (TagConcurrencyGuard::run(fn () => $connection->executeStatement($sql, $parameters)) === 1) {
                return;
            }
        } catch (UniqueConstraintViolationException) {
        }

        $aggregateType = substr($name, strlen(AggregateCounterTag::NAME_PREFIX));
        throw new ConcurrencyException(
            "A counter for {$name} changed during migration. Stop all writers and rerun ecotone:event-store:migrate-aggregate-counters {$aggregateType}.",
            DbalEventSourcingErrorCode::AggregateCounterChangedDuringMigration
        );
    }
}
