<?php

declare(strict_types=1);

namespace Ecotone\EventSourcing\Dbal\Tag;

use Doctrine\DBAL\Connection;
use Ecotone\Api\Dbal\ExtensionObject\DbalConnectionReference;
use Ecotone\Api\EventSourcing\ErrorCode\DbalEventSourcingErrorCode;
use Ecotone\EventSourcing\StreamTableRegistry;
use Ecotone\Messaging\Config\ConfigurationException;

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
final class TagTransactionRequirement
{
    /**
     * @param string[] $connectionsInTransaction
     */
    public function __construct(
        private readonly StreamTableRegistry $streamTableRegistry,
        private readonly array $connectionsInTransaction,
    ) {
    }

    public function assertActiveForTaggedAppend(Connection $connection, string $streamName): void
    {
        if ($connection->isTransactionActive()) {
            return;
        }

        $connectionReferenceName = $this->streamTableRegistry->connectionReferenceFor($streamName);

        throw ConfigurationException::create(
            'Appending tagged events (or events with an AppendCondition), or saving an aggregate while Dynamic Consistency Boundary is enabled, '
            . "requires an active database transaction on the connection `{$connectionReferenceName}`, so the tag versions and the events or the aggregate commit or roll back together. "
            . ($this->transactionsOnItToo($connectionReferenceName)
                ?? 'Enable transactions with DbalConfiguration::createWithDefaults()->withTransactionOnCommandBus(true) for command handlers, '
                . 'DbalConfiguration::createWithDefaults()->withTransactionOnAsynchronousEndpoints(true) for asynchronous handlers, '
                . 'remove #[WithoutDatabaseTransaction] from the handler if it carries one, '
                . 'or begin a transaction yourself around EventStore::appendTo().'),
            DbalEventSourcingErrorCode::TaggedAppendWithoutTransaction
        );
    }

    public function assertActiveForTagBackfill(Connection $connection, string $streamName): void
    {
        if ($connection->isTransactionActive()) {
            return;
        }

        $connectionReferenceName = $this->streamTableRegistry->connectionReferenceFor($streamName);

        throw ConfigurationException::create(
            "Backfilling tag indexes (ecotone:event-store:backfill-tags) requires an active database transaction on the connection `{$connectionReferenceName}`, "
            . 'so the tag versions and the index rows commit or roll back together. '
            . ($this->transactionsOnItToo($connectionReferenceName)
                ?? 'Enable it with DbalConfiguration::createWithDefaults()->withTransactionOnConsoleCommands(true).'),
            DbalEventSourcingErrorCode::TagBackfillWithoutTransaction
        );
    }

    private function transactionsOnItToo(string $connectionReferenceName): ?string
    {
        if (in_array($connectionReferenceName, $this->connectionsInTransaction, true)) {
            return null;
        }

        $names = array_map(
            static fn (string $name): string => $name === DbalConnectionReference::DEFAULT ? 'DbalConnectionFactory::class' : "'{$name}'",
            [...$this->connectionsInTransaction, $connectionReferenceName],
        );

        return sprintf(
            'Ecotone opens no transaction on that connection: DbalConfiguration opens the transaction of a message on `%s`. '
            . 'Open transactions on it too: DbalConfiguration::createWithDefaults()->withDefaultConnectionReferenceNames([%s]), '
            . 'and name one of them for the dead letters and the deduplication, which cannot tell among several: withDeadLetter(true, %s) and withDeduplication(true, %s).',
            implode('`, `', $this->connectionsInTransaction),
            implode(', ', $names),
            $names[0],
            $names[0],
        );
    }
}
