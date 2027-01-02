<?php

declare(strict_types=1);

namespace Ecotone\EventSourcing\Console;

use Ecotone\Api\Attribute\ConsoleCommand;
use Ecotone\Api\Console\ConsoleCommandResultSet;
use Ecotone\Api\EventSourcing\ErrorCode\DbalEventSourcingErrorCode;
use Ecotone\Dbal\DbalReconnectableConnectionFactory;
use Ecotone\EventSourcing\Dbal\Tag\DbalAggregateCounterMigration;
use Ecotone\EventSourcing\Tagging\AggregateCounterTag;
use Ecotone\EventSourcing\Tagging\AggregateCounterTags;
use Ecotone\Messaging\Config\ConfigurationException;
use Ecotone\Modelling\AggregateFlow\SaveAggregate\AggregateResolver\AggregateDefinitionRegistry;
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
        private readonly AggregateCounterTags $counterTags,
        private readonly AggregateDefinitionRegistry $aggregates,
        private readonly DbalAggregateCounterMigration $migration,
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

        $connection = DbalReconnectableConnectionFactory::getWrappedConnection($this->connectionFactory);
        if (! $connection->isTransactionActive()) {
            throw ConfigurationException::create(
                "Moving counters for '{$aggregateType}' requires a transaction on the event store connection. Include it in DbalConfiguration::withDefaultConnectionReferenceNames() and enable withTransactionOnConsoleCommands(true).",
                DbalEventSourcingErrorCode::CounterMigrationWithoutTransaction
            );
        }

        $changed = $this->migration->migrate(
            connection: $connection,
            aggregateType: $aggregateType,
            identifierNames: $this->aggregates->getFor($class)->getIdentifierNames(),
        );

        return ConsoleCommandResultSet::create(['Aggregate type', 'Counters migrated'], [[$aggregateType, (string) $changed]]);
    }
}
