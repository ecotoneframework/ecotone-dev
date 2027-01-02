<?php

declare(strict_types=1);

namespace Ecotone\EventSourcing\Console;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Ecotone\Api\Attribute\ConsoleCommand;
use Ecotone\Api\Console\ConsoleCommandResultSet;
use Ecotone\Api\EventSourcing\ErrorCode\DbalEventSourcingErrorCode;
use Ecotone\Api\Gateway\EcotoneClockInterface;
use Ecotone\Api\Messaging\ConcurrencyException;
use Ecotone\Dbal\Connection\DbalContext;
use Ecotone\Dbal\DbalReconnectableConnectionFactory;
use Ecotone\EventSourcing\Database\TagTableManager;
use Ecotone\EventSourcing\Dbal\Tag\TagConcurrencyGuard;
use Ecotone\EventSourcing\Dbal\Tag\TaggedEventSchemaFactory;
use Ecotone\EventSourcing\Tagging\AggregateCounterTag;
use Ecotone\EventSourcing\Tagging\AggregateCounterTags;
use Ecotone\Messaging\Config\ConfigurationException;
use Ecotone\Modelling\AggregateFlow\SaveAggregate\AggregateResolver\AggregateDefinitionRegistry;
use Ecotone\Modelling\AggregateIdString;
use Interop\Queue\ConnectionFactory;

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
final class MigrateAggregateCounters
{
    public function __construct(
        private readonly ConnectionFactory $connectionFactory,
        private readonly EcotoneClockInterface $clock,
        private readonly AggregateCounterTags $counterTags,
        private readonly AggregateDefinitionRegistry $aggregates,
    ) {
    }

    #[ConsoleCommand('ecotone:event-store:migrate-aggregate-counters', 'After stopping all writers, move the counters of a composite aggregate type to alphabetical identifier order')]
    public function migrate(string $aggregateType): ConsoleCommandResultSet
    {
        $name = AggregateCounterTag::nameFor($aggregateType);
        $class = $this->counterTags->aggregateClassCountedBy($name);
        if ($class === null || ! $this->aggregates->getFor($class)->hasSeveralIdentifiers()) {
            throw ConfigurationException::create(
                "Cannot migrate counters for '{$aggregateType}'. Give the #[AggregateType] of a registered aggregate with several identifiers and a counter tag.",
                DbalEventSourcingErrorCode::CounterMigrationWithoutCompositeAggregate
            );
        }

        /** @var DbalContext $context */
        $context = (new DbalReconnectableConnectionFactory($this->connectionFactory, $this->clock))->createContext();
        $connection = $context->getDbalConnection();
        if (! $connection->isTransactionActive()) {
            throw ConfigurationException::create(
                "Moving counters for '{$aggregateType}' requires a transaction on the event store connection. Include it in DbalConfiguration::withDefaultConnectionReferenceNames() and enable withTransactionOnConsoleCommands(true).",
                DbalEventSourcingErrorCode::CounterMigrationWithoutTransaction
            );
        }

        $table = TaggedEventSchemaFactory::for($connection)->quoteIdentifier(TagTableManager::TAG_VERSIONS_TABLE);
        $groups = $this->groupCounters(connection: $connection, table: $table, name: $name, identifierNames: $this->aggregates->getFor($class)->getIdentifierNames());
        $changed = 0;
        foreach ($groups as $ordered => $versions) {
            if (count($versions) === 1 && isset($versions[$ordered])) {
                continue;
            }

            $this->moveCounter(connection: $connection, table: $table, name: $name, ordered: $ordered, versions: $versions);
            ++$changed;
        }

        return ConsoleCommandResultSet::create(['Aggregate type', 'Counters migrated'], [[$aggregateType, (string) $changed]]);
    }

    /**
     * @param string[] $identifierNames
     * @return array<string, array<string, int>>
     */
    private function groupCounters(Connection $connection, string $table, string $name, array $identifierNames): array
    {
        $groups = [];
        foreach ($connection->iterateAssociative("SELECT tag_value, version FROM {$table} WHERE tag_name = ?", [$name]) as $row) {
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

        throw new ConcurrencyException(
            "A counter for {$name} changed during migration. Stop all writers and rerun ecotone:event-store:migrate-aggregate-counters.",
            DbalEventSourcingErrorCode::AggregateCounterChangedDuringMigration
        );
    }
}
