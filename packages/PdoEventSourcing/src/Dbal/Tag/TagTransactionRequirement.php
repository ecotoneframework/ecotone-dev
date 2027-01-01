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
        $connectionInPhp = self::inPhp($connectionReferenceName);

        throw ConfigurationException::create(
            'Appending tagged events (or events with an AppendCondition), or saving an aggregate while Dynamic Consistency Boundary is enabled, '
            . "requires an active database transaction on the connection `{$connectionReferenceName}`, so the tag versions and the events or the aggregate commit or roll back together. "
            . ($this->opensTransactionOn($connectionReferenceName)
                ? 'Ecotone opened none for this handler: in your DbalConfiguration set withTransactionOnCommandBus(true) for command handlers, withTransactionOnConsoleCommands(true) for console commands '
                . 'or withTransactionOnAsynchronousEndpoints(true) for asynchronous handlers and take its channel out of withoutTransactionOnAsynchronousEndpoints([...]); '
                . "on the handler remove #[WithoutDatabaseTransaction], and add {$connectionInPhp} to #[DbalTransaction([...])] if it carries one. "
                : $this->openTransactionsOnItToo($connectionReferenceName) . 'and name the connection of the dead letters and the deduplication, ' . $this->namedForDeadLettersAndDeduplication() . '. '
                . 'The handler then needs a transaction too: keep withTransactionOnCommandBus(true) for command handlers, withTransactionOnConsoleCommands(true) for console commands '
                . 'or withTransactionOnAsynchronousEndpoints(true) for asynchronous handlers and its channel out of withoutTransactionOnAsynchronousEndpoints([...]), '
                . "remove #[WithoutDatabaseTransaction], and add {$connectionInPhp} to #[DbalTransaction([...])] if it carries one. ")
            . 'Or begin a transaction on that connection yourself around EventStore::appendTo().',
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
            . ($this->opensTransactionOn($connectionReferenceName)
                ? 'Enable it in your DbalConfiguration with withTransactionOnConsoleCommands(true).'
                : $this->openTransactionsOnItToo($connectionReferenceName) . 'name the connection of the dead letters and the deduplication, ' . $this->namedForDeadLettersAndDeduplication() . ', '
                . 'and keep withTransactionOnConsoleCommands(true).'),
            DbalEventSourcingErrorCode::TagBackfillWithoutTransaction
        );
    }

    private function opensTransactionOn(string $connectionReferenceName): bool
    {
        return in_array($connectionReferenceName, $this->connectionsInTransaction, true);
    }

    private function openTransactionsOnItToo(string $connectionReferenceName): string
    {
        return sprintf(
            'Ecotone opens transactions only on `%s`: in your DbalConfiguration add withDefaultConnectionReferenceNames([%s]), ',
            implode('`, `', $this->connectionsInTransaction),
            implode(', ', array_map(self::inPhp(...), [...$this->connectionsInTransaction, $connectionReferenceName])),
        );
    }

    private function namedForDeadLettersAndDeduplication(): string
    {
        $connection = self::inPhp($this->connectionsInTransaction[0]);

        return "withDeadLetter(true, {$connection}) and withDeduplication(true, {$connection})";
    }

    private static function inPhp(string $connectionReferenceName): string
    {
        return $connectionReferenceName === DbalConnectionReference::DEFAULT ? 'DbalConnectionFactory::class' : "'{$connectionReferenceName}'";
    }
}
