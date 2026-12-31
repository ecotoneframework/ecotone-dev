<?php

declare(strict_types=1);

namespace Test\Ecotone\EventSourcing\Integration\Tagging;

use Doctrine\DBAL\Connection;
use Ecotone\Api\Attribute\Aggregate;
use Ecotone\Api\Attribute\AggregateType;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\ConsoleCommand;
use Ecotone\Api\Attribute\Converter;
use Ecotone\Api\Attribute\EventTag;
use Ecotone\Api\Attribute\Identifier;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\Attribute\Reference;
use Ecotone\Api\Attribute\Repository;
use Ecotone\Api\Attribute\WithoutDatabaseTransaction;
use Ecotone\Api\Dbal\Attribute\CurrentConnection;
use Ecotone\Api\Dbal\Attribute\DbalTransaction;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\Dbal\ExtensionObject\DbalConfiguration;
use Ecotone\Api\EventSourcing\DynamicConsistencyBoundaryConfiguration;
use Ecotone\Api\EventSourcing\ErrorCode\DbalEventSourcingErrorCode;
use Ecotone\Api\EventSourcing\Event;
use Ecotone\Api\EventSourcing\EventCriteria;
use Ecotone\Api\EventSourcing\EventSourcingConfiguration;
use Ecotone\Api\EventSourcing\EventStore;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\ExtensionObject\TestConfiguration;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Messaging\ConfiguredMessagingSystem;
use Ecotone\Api\Modelling\StateStoredRepository;
use Ecotone\Test\LicenceTesting;
use Exception;
use PHPUnit\Framework\Attributes\DataProvider;
use Test\Ecotone\EventSourcing\EventSourcingMessagingTestCase;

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
 *
 * @internal
 */
final class TaggedWriteWithoutTransactionWaysOutTest extends EventSourcingMessagingTestCase
{
    private const APPEND_ON_DEFAULT_CONNECTION = 'Appending tagged events (or events with an AppendCondition), or saving an aggregate while Dynamic Consistency Boundary is enabled, requires an active database transaction on the connection `Ecotone\Api\Dbal\DbalConnectionFactory`, so the tag versions and the events or the aggregate commit or roll back together. Ecotone opened none for this handler: in your DbalConfiguration set withTransactionOnCommandBus(true) for command handlers, withTransactionOnConsoleCommands(true) for console commands or withTransactionOnAsynchronousEndpoints(true) for asynchronous handlers and take its channel out of withoutTransactionOnAsynchronousEndpoints([...]); on the handler remove #[WithoutDatabaseTransaction], and add DbalConnectionFactory::class to #[DbalTransaction([...])] if it carries one. Or begin a transaction on that connection yourself around EventStore::appendTo().';

    private const APPEND_ON_SECOND_CONNECTION = "Appending tagged events (or events with an AppendCondition), or saving an aggregate while Dynamic Consistency Boundary is enabled, requires an active database transaction on the connection `second_connection`, so the tag versions and the events or the aggregate commit or roll back together. Ecotone opened none for this handler: in your DbalConfiguration set withTransactionOnCommandBus(true) for command handlers, withTransactionOnConsoleCommands(true) for console commands or withTransactionOnAsynchronousEndpoints(true) for asynchronous handlers and take its channel out of withoutTransactionOnAsynchronousEndpoints([...]); on the handler remove #[WithoutDatabaseTransaction], and add 'second_connection' to #[DbalTransaction([...])] if it carries one. Or begin a transaction on that connection yourself around EventStore::appendTo().";

    private const APPEND_ON_CONNECTION_WITHOUT_TRANSACTIONS = "Appending tagged events (or events with an AppendCondition), or saving an aggregate while Dynamic Consistency Boundary is enabled, requires an active database transaction on the connection `second_connection`, so the tag versions and the events or the aggregate commit or roll back together. Ecotone opens transactions only on `Ecotone\Api\Dbal\DbalConnectionFactory`: in your DbalConfiguration add withDefaultConnectionReferenceNames([DbalConnectionFactory::class, 'second_connection']), and name the connection of the dead letters and the deduplication, withDeadLetter(true, DbalConnectionFactory::class) and withDeduplication(true, DbalConnectionFactory::class). The handler then needs a transaction too: keep withTransactionOnCommandBus(true) for command handlers, withTransactionOnConsoleCommands(true) for console commands or withTransactionOnAsynchronousEndpoints(true) for asynchronous handlers and its channel out of withoutTransactionOnAsynchronousEndpoints([...]), remove #[WithoutDatabaseTransaction], and add 'second_connection' to #[DbalTransaction([...])] if it carries one. Or begin a transaction on that connection yourself around EventStore::appendTo().";

    private const BACKFILL_ON_DEFAULT_CONNECTION = 'Backfilling tag indexes (ecotone:event-store:backfill-tags) requires an active database transaction on the connection `Ecotone\Api\Dbal\DbalConnectionFactory`, so the tag versions and the index rows commit or roll back together. Enable it in your DbalConfiguration with withTransactionOnConsoleCommands(true).';

    private const BACKFILL_ON_SECOND_CONNECTION = 'Backfilling tag indexes (ecotone:event-store:backfill-tags) requires an active database transaction on the connection `second_connection`, so the tag versions and the index rows commit or roll back together. Enable it in your DbalConfiguration with withTransactionOnConsoleCommands(true).';

    private const BACKFILL_ON_CONNECTION_WITHOUT_TRANSACTIONS = "Backfilling tag indexes (ecotone:event-store:backfill-tags) requires an active database transaction on the connection `second_connection`, so the tag versions and the index rows commit or roll back together. Ecotone opens transactions only on `Ecotone\Api\Dbal\DbalConnectionFactory`: in your DbalConfiguration add withDefaultConnectionReferenceNames([DbalConnectionFactory::class, 'second_connection']), name the connection of the dead letters and the deduplication, withDeadLetter(true, DbalConnectionFactory::class) and withDeduplication(true, DbalConnectionFactory::class), and keep withTransactionOnConsoleCommands(true).";

    public static function appendsWithTransactionsSwitchedOff(): iterable
    {
        yield 'default connection' => [EventSourcingConfiguration::createWithDefaults(), DbalConfiguration::createWithDefaults(), self::APPEND_ON_DEFAULT_CONNECTION];
        yield 'second connection Ecotone opens transactions on' => [EventSourcingConfiguration::create('second_connection'), self::transactionsOnBothConnections(), self::APPEND_ON_SECOND_CONNECTION];
    }

    #[DataProvider('appendsWithTransactionsSwitchedOff')]
    public function test_a_command_handler_appends_after_transactions_on_the_command_bus_are_enabled(EventSourcingConfiguration $eventStore, DbalConfiguration $dbal, string $text): void
    {
        $refused = $this->application($eventStore, $dbal->withTransactionOnCommandBus(false));
        $this->assertAppendRefused($text, fn () => $refused->getCommandBus()->sendWithRouting('voucher.use', 'voucher-1'));

        $ecotone = $this->application($eventStore, $dbal->withTransactionOnCommandBus(true));
        $ecotone->getCommandBus()->sendWithRouting('voucher.use', 'voucher-1');

        self::assertSame(['voucher-1'], $this->vouchersFoundByTag($ecotone));
    }

    #[DataProvider('appendsWithTransactionsSwitchedOff')]
    public function test_an_asynchronous_handler_appends_after_transactions_on_asynchronous_endpoints_are_enabled(EventSourcingConfiguration $eventStore, DbalConfiguration $dbal, string $text): void
    {
        $refused = $this->application($eventStore, $dbal->withTransactionOnAsynchronousEndpoints(false));
        $this->assertAppendRefused($text, fn () => $this->useLater($refused));

        $ecotone = $this->application($eventStore, $dbal->withTransactionOnAsynchronousEndpoints(true));
        $this->useLater($ecotone);

        self::assertSame(['voucher-1'], $this->vouchersFoundByTag($ecotone));
    }

    public static function appendsWithTransactionsSwitchedOn(): iterable
    {
        yield from self::appendsWithTransactionsSwitchedOff();
        yield 'second connection Ecotone opens no transaction on' => [EventSourcingConfiguration::create('second_connection'), DbalConfiguration::createWithDefaults(), self::APPEND_ON_CONNECTION_WITHOUT_TRANSACTIONS];
    }

    #[DataProvider('appendsWithTransactionsSwitchedOn')]
    public function test_a_handler_without_a_database_transaction_appends_in_a_transaction_it_begins_itself(EventSourcingConfiguration $eventStore, DbalConfiguration $dbal, string $text): void
    {
        $ecotone = $this->application($eventStore, $dbal);
        $this->assertAppendRefused($text, fn () => $ecotone->getCommandBus()->sendWithRouting('voucher.use_without_transaction', 'voucher-1'));

        $ecotone->getCommandBus()->sendWithRouting(
            $eventStore->getConnectionReferenceName() === 'second_connection' ? 'voucher.use_in_own_transaction_on_second_connection' : 'voucher.use_in_own_transaction',
            'voucher-1',
        );

        self::assertSame(['voucher-1'], $this->vouchersFoundByTag($ecotone));
    }

    #[DataProvider('appendsWithTransactionsSwitchedOff')]
    public function test_a_handler_appends_after_the_attribute_opting_out_of_the_transaction_is_removed(EventSourcingConfiguration $eventStore, DbalConfiguration $dbal, string $text): void
    {
        $ecotone = $this->application($eventStore, $dbal);
        $this->assertAppendRefused($text, fn () => $ecotone->getCommandBus()->sendWithRouting('voucher.use_without_transaction', 'voucher-1'));

        $ecotone->getCommandBus()->sendWithRouting('voucher.use', 'voucher-1');

        self::assertSame(['voucher-1'], $this->vouchersFoundByTag($ecotone));
    }

    public static function settingsWithoutTransactionOnTheSecondConnection(): iterable
    {
        yield 'transactions switched on' => [DbalConfiguration::createWithDefaults()];
        yield 'transactions switched off' => [DbalConfiguration::createWithDefaults()->withTransactionOnCommandBus(false)->withTransactionOnAsynchronousEndpoints(false)->withTransactionOnConsoleCommands(false)];
    }

    #[DataProvider('settingsWithoutTransactionOnTheSecondConnection')]
    public function test_a_command_handler_appends_after_transactions_are_opened_on_the_second_connection_too(DbalConfiguration $dbal): void
    {
        $eventStore = EventSourcingConfiguration::create('second_connection');
        $refused = $this->application($eventStore, $dbal);
        $this->assertAppendRefused(self::APPEND_ON_CONNECTION_WITHOUT_TRANSACTIONS, fn () => $refused->getCommandBus()->sendWithRouting('voucher.use', 'voucher-1'));

        $ecotone = $this->application($eventStore, self::transactionsOnBothConnections()->withTransactionOnCommandBus(true));
        $ecotone->getCommandBus()->sendWithRouting('voucher.use', 'voucher-1');

        self::assertSame(['voucher-1'], $this->vouchersFoundByTag($ecotone));
    }

    #[DataProvider('settingsWithoutTransactionOnTheSecondConnection')]
    public function test_an_asynchronous_handler_appends_after_transactions_are_opened_on_the_second_connection_too(DbalConfiguration $dbal): void
    {
        $eventStore = EventSourcingConfiguration::create('second_connection');
        $refused = $this->application($eventStore, $dbal);
        $this->assertAppendRefused(self::APPEND_ON_CONNECTION_WITHOUT_TRANSACTIONS, fn () => $this->useLater($refused));

        $ecotone = $this->application($eventStore, self::transactionsOnBothConnections()->withTransactionOnAsynchronousEndpoints(true));
        $this->useLater($ecotone);

        self::assertSame(['voucher-1'], $this->vouchersFoundByTag($ecotone));
    }

    #[DataProvider('settingsWithoutTransactionOnTheSecondConnection')]
    public function test_an_aggregate_is_saved_after_transactions_are_opened_on_the_second_connection_too(DbalConfiguration $dbal): void
    {
        $card = new #[Aggregate(), AggregateType('voucher_card')] class ('') {
            public function __construct(#[Identifier] public string $cardId)
            {
            }

            #[CommandHandler('voucher_card.open')]
            public static function open(string $cardId): self
            {
                return new self($cardId);
            }

            #[QueryHandler('voucher_card.id')]
            public function id(): string
            {
                return $this->cardId;
            }
        };
        $cards = new #[Repository] class ($card::class) implements StateStoredRepository {
            private array $cards = [];

            public function __construct(private string $cardClass)
            {
            }

            public function canHandle(string $aggregateClassName): bool
            {
                return $aggregateClassName === $this->cardClass;
            }

            public function findBy(string $aggregateClassName, array $identifiers): ?object
            {
                return $this->cards[$identifiers['cardId']] ?? null;
            }

            public function save(array $identifiers, object $aggregate, array $metadata, ?int $versionBeforeHandling): void
            {
                $this->cards[$identifiers['cardId']] = $aggregate;
            }
        };
        $eventStore = EventSourcingConfiguration::create('second_connection');
        $refused = $this->application($eventStore, $dbal, $card, clone $cards);
        $this->assertAppendRefused(self::APPEND_ON_CONNECTION_WITHOUT_TRANSACTIONS, fn () => $refused->getCommandBus()->sendWithRouting('voucher_card.open', 'card-1'));

        $ecotone = $this->application($eventStore, self::transactionsOnBothConnections(), $card, $cards);
        $ecotone->getCommandBus()->sendWithRouting('voucher_card.open', 'card-1');

        self::assertSame('card-1', $ecotone->getQueryBus()->sendWithRouting('voucher_card.id', metadata: ['aggregate.id' => 'card-1']));
    }

    #[DataProvider('appendsWithTransactionsSwitchedOff')]
    public function test_a_console_command_appends_after_transactions_on_console_commands_are_enabled(EventSourcingConfiguration $eventStore, DbalConfiguration $dbal, string $text): void
    {
        $refused = $this->application($eventStore, $dbal->withTransactionOnConsoleCommands(false));
        $this->assertAppendRefused($text, fn () => $refused->runConsoleCommand('voucher:use', ['voucherId' => 'voucher-1']));

        $ecotone = $this->application($eventStore, $dbal->withTransactionOnConsoleCommands(true));
        $ecotone->runConsoleCommand('voucher:use', ['voucherId' => 'voucher-1']);

        self::assertSame(['voucher-1'], $this->vouchersFoundByTag($ecotone));
    }

    #[DataProvider('settingsWithoutTransactionOnTheSecondConnection')]
    public function test_a_console_command_appends_after_transactions_are_opened_on_the_second_connection_too(DbalConfiguration $dbal): void
    {
        $eventStore = EventSourcingConfiguration::create('second_connection');
        $refused = $this->application($eventStore, $dbal);
        $this->assertAppendRefused(self::APPEND_ON_CONNECTION_WITHOUT_TRANSACTIONS, fn () => $refused->runConsoleCommand('voucher:use', ['voucherId' => 'voucher-1']));

        $ecotone = $this->application($eventStore, self::transactionsOnBothConnections()->withTransactionOnConsoleCommands(true));
        $ecotone->runConsoleCommand('voucher:use', ['voucherId' => 'voucher-1']);

        self::assertSame(['voucher-1'], $this->vouchersFoundByTag($ecotone));
    }

    public static function appendsOfAnEndpointWithoutTransaction(): iterable
    {
        foreach (self::appendsWithTransactionsSwitchedOff() as $name => [$eventStore, $dbal, $text]) {
            yield $name => [$eventStore, $dbal, $dbal, $text];
        }
        yield 'second connection Ecotone opens no transaction on' => [EventSourcingConfiguration::create('second_connection'), DbalConfiguration::createWithDefaults(), self::transactionsOnBothConnections(), self::APPEND_ON_CONNECTION_WITHOUT_TRANSACTIONS];
    }

    #[DataProvider('appendsOfAnEndpointWithoutTransaction')]
    public function test_an_asynchronous_handler_appends_after_its_channel_is_taken_out_of_the_ones_without_transaction(EventSourcingConfiguration $eventStore, DbalConfiguration $refusedDbal, DbalConfiguration $dbal, string $text): void
    {
        $refused = $this->application($eventStore, $refusedDbal->withoutTransactionOnAsynchronousEndpoints(['vouchers']));
        $this->assertAppendRefused($text, fn () => $this->useLater($refused));

        $ecotone = $this->application($eventStore, $dbal->withoutTransactionOnAsynchronousEndpoints([]));
        $this->useLater($ecotone);

        self::assertSame(['voucher-1'], $this->vouchersFoundByTag($ecotone));
    }

    public static function appendsInATransactionOnAnotherConnection(): iterable
    {
        $onDefaultConnection = new class () {
            #[DbalTransaction([DbalConnectionFactory::class])]
            #[ConsoleCommand('voucher:use_in_named_transaction')]
            #[CommandHandler('voucher.use_in_named_transaction')]
            public function use(string $voucherId, #[Reference] EventStore $eventStore): void
            {
                $eventStore->appendTo('ecotone_event_stream', [new VoucherUsedInWaysOutTest($voucherId)]);
            }
        };
        $onSecondConnection = new class () {
            #[DbalTransaction(['second_connection'])]
            #[ConsoleCommand('voucher:use_in_named_transaction')]
            #[CommandHandler('voucher.use_in_named_transaction')]
            public function use(string $voucherId, #[Reference] EventStore $eventStore): void
            {
                $eventStore->appendTo('ecotone_event_stream', [new VoucherUsedInWaysOutTest($voucherId)]);
            }
        };

        yield 'default connection' => [EventSourcingConfiguration::createWithDefaults(), self::transactionsOnBothConnections(), $onSecondConnection, self::APPEND_ON_DEFAULT_CONNECTION];
        yield 'second connection Ecotone opens transactions on' => [EventSourcingConfiguration::create('second_connection'), self::transactionsOnBothConnections(), $onDefaultConnection, self::APPEND_ON_SECOND_CONNECTION];
        yield 'second connection Ecotone opens no transaction on' => [EventSourcingConfiguration::create('second_connection'), DbalConfiguration::createWithDefaults(), $onDefaultConnection, self::APPEND_ON_CONNECTION_WITHOUT_TRANSACTIONS];
    }

    #[DataProvider('appendsInATransactionOnAnotherConnection')]
    public function test_a_console_command_appends_after_the_connection_is_added_to_its_dbal_transaction(EventSourcingConfiguration $eventStore, DbalConfiguration $refusedDbal, object $refusedHandler, string $text): void
    {
        $refused = $this->application($eventStore, $refusedDbal, $refusedHandler);
        $this->assertAppendRefused($text, fn () => $refused->runConsoleCommand('voucher:use_in_named_transaction', ['voucherId' => 'voucher-1']));

        $ecotone = $this->application($eventStore, self::transactionsOnBothConnections(), $this->handlerInTransactionOnBothConnections());
        $ecotone->runConsoleCommand('voucher:use_in_named_transaction', ['voucherId' => 'voucher-1']);

        self::assertSame(['voucher-1'], $this->vouchersFoundByTag($ecotone));
    }

    #[DataProvider('appendsInATransactionOnAnotherConnection')]
    public function test_a_command_handler_appends_after_the_connection_is_added_to_its_dbal_transaction(EventSourcingConfiguration $eventStore, DbalConfiguration $refusedDbal, object $refusedHandler, string $text): void
    {
        $refused = $this->application($eventStore, $refusedDbal->withTransactionOnCommandBus(false), $refusedHandler);
        $this->assertAppendRefused($text, fn () => $refused->getCommandBus()->sendWithRouting('voucher.use_in_named_transaction', 'voucher-1'));

        $ecotone = $this->application($eventStore, self::transactionsOnBothConnections()->withTransactionOnCommandBus(false), $this->handlerInTransactionOnBothConnections());
        $ecotone->getCommandBus()->sendWithRouting('voucher.use_in_named_transaction', 'voucher-1');

        self::assertSame(['voucher-1'], $this->vouchersFoundByTag($ecotone));
    }

    public static function backfillsWithTransactionsSwitchedOff(): iterable
    {
        yield 'default connection' => [EventSourcingConfiguration::createWithDefaults(), DbalConfiguration::createWithDefaults(), self::BACKFILL_ON_DEFAULT_CONNECTION];
        yield 'second connection Ecotone opens transactions on' => [EventSourcingConfiguration::create('second_connection'), self::transactionsOnBothConnections(), self::BACKFILL_ON_SECOND_CONNECTION];
    }

    #[DataProvider('backfillsWithTransactionsSwitchedOff')]
    public function test_the_backfill_works_after_transactions_on_console_commands_are_enabled(EventSourcingConfiguration $eventStore, DbalConfiguration $dbal, string $text): void
    {
        $refused = $this->application($eventStore, $dbal->withTransactionOnConsoleCommands(false));
        $this->storeEventWithoutTag($refused);
        $this->assertBackfillRefused($text, $refused);

        $ecotone = $this->application($eventStore, $dbal->withTransactionOnConsoleCommands(true));
        $ecotone->runConsoleCommand('ecotone:event-store:backfill-tags', []);

        self::assertSame(['voucher-1'], $this->vouchersFoundByTag($ecotone));
    }

    #[DataProvider('settingsWithoutTransactionOnTheSecondConnection')]
    public function test_the_backfill_works_after_transactions_are_opened_on_the_second_connection_too(DbalConfiguration $dbal): void
    {
        $eventStore = EventSourcingConfiguration::create('second_connection');
        $refused = $this->application($eventStore, $dbal);
        $this->storeEventWithoutTag($refused);
        $this->assertBackfillRefused(self::BACKFILL_ON_CONNECTION_WITHOUT_TRANSACTIONS, $refused);

        $ecotone = $this->application($eventStore, self::transactionsOnBothConnections()->withTransactionOnConsoleCommands(true));
        $ecotone->runConsoleCommand('ecotone:event-store:backfill-tags', []);

        self::assertSame(['voucher-1'], $this->vouchersFoundByTag($ecotone));
    }

    private function handlerInTransactionOnBothConnections(): object
    {
        return new class () {
            #[DbalTransaction([DbalConnectionFactory::class, 'second_connection'])]
            #[ConsoleCommand('voucher:use_in_named_transaction')]
            #[CommandHandler('voucher.use_in_named_transaction')]
            public function use(string $voucherId, #[Reference] EventStore $eventStore): void
            {
                $eventStore->appendTo('ecotone_event_stream', [new VoucherUsedInWaysOutTest($voucherId)]);
            }
        };
    }

    private static function transactionsOnBothConnections(): DbalConfiguration
    {
        return DbalConfiguration::createWithDefaults()->withDefaultConnectionReferenceNames([DbalConnectionFactory::class, 'second_connection'])
            ->withDeadLetter(true, DbalConnectionFactory::class)
            ->withDeduplication(true, DbalConnectionFactory::class);
    }

    private function assertAppendRefused(string $text, callable $append): void
    {
        $this->assertRefused(errorCode: DbalEventSourcingErrorCode::TaggedAppendWithoutTransaction, text: $text, operation: $append);
    }

    private function assertBackfillRefused(string $text, ConfiguredMessagingSystem $ecotone): void
    {
        $this->assertRefused(errorCode: DbalEventSourcingErrorCode::TagBackfillWithoutTransaction, text: $text, operation: fn () => $ecotone->runConsoleCommand('ecotone:event-store:backfill-tags', []));
        self::assertSame([], $this->vouchersFoundByTag($ecotone));
    }

    private function assertRefused(DbalEventSourcingErrorCode $errorCode, string $text, callable $operation): void
    {
        try {
            $operation();
        } catch (Exception $exception) {
            self::assertSame($text, $exception->getMessage());
            self::assertSame($errorCode->value, $exception->getCode());

            return;
        }

        self::fail();
    }

    private function useLater(ConfiguredMessagingSystem $ecotone): void
    {
        $ecotone->getCommandBus()->sendWithRouting('voucher.use_later', 'voucher-1');
        $ecotone->run('vouchers', ExecutionPollingMetadata::createWithTestingSetup());
    }

    private function storeEventWithoutTag(ConfiguredMessagingSystem $ecotone): void
    {
        $ecotone->getGatewayByName(EventStore::class)->appendTo('ecotone_event_stream', [Event::createWithType(VoucherUsedInWaysOutTest::class, ['voucherId' => 'voucher-1'])]);
    }

    private function vouchersFoundByTag(ConfiguredMessagingSystem $ecotone): array
    {
        return array_map(
            static fn (Event $event): string => $event->getPayload()->voucherId,
            $ecotone->getGatewayByName(EventStore::class)->loadByCriteria(EventCriteria::tag('voucher', 'voucher-1'))->events,
        );
    }

    private function application(EventSourcingConfiguration $eventStore, DbalConfiguration $dbal, object ...$services): ConfiguredMessagingSystem
    {
        $handler = new class () {
            #[CommandHandler('voucher.use')]
            public function use(string $voucherId, #[Reference] EventStore $eventStore): void
            {
                $eventStore->appendTo('ecotone_event_stream', [new VoucherUsedInWaysOutTest($voucherId)]);
            }

            #[ConsoleCommand('voucher:use')]
            public function useFromConsole(string $voucherId, #[Reference] EventStore $eventStore): void
            {
                $this->use($voucherId, $eventStore);
            }

            #[Asynchronous('vouchers')]
            #[CommandHandler('voucher.use_later', endpointId: 'voucher.use_later.endpoint')]
            public function useLater(string $voucherId, #[Reference] EventStore $eventStore): void
            {
                $this->use($voucherId, $eventStore);
            }

            #[WithoutDatabaseTransaction]
            #[CommandHandler('voucher.use_without_transaction')]
            public function useWithoutTransaction(string $voucherId, #[Reference] EventStore $eventStore): void
            {
                $this->use($voucherId, $eventStore);
            }

            #[WithoutDatabaseTransaction]
            #[CommandHandler('voucher.use_in_own_transaction')]
            public function useInOwnTransaction(string $voucherId, #[Reference] EventStore $eventStore, #[CurrentConnection(DbalConnectionFactory::class)] Connection $connection): void
            {
                $connection->transactional(fn () => $this->use($voucherId, $eventStore));
            }

            #[WithoutDatabaseTransaction]
            #[CommandHandler('voucher.use_in_own_transaction_on_second_connection')]
            public function useInOwnTransactionOnSecondConnection(string $voucherId, #[Reference] EventStore $eventStore, #[CurrentConnection('second_connection')] Connection $connection): void
            {
                $connection->transactional(fn () => $this->use($voucherId, $eventStore));
            }
        };
        $converter = new class () {
            #[Converter]
            public function toArray(VoucherUsedInWaysOutTest $event): array
            {
                return ['voucherId' => $event->voucherId];
            }

            #[Converter]
            public function fromArray(array $event): VoucherUsedInWaysOutTest
            {
                return new VoucherUsedInWaysOutTest($event['voucherId']);
            }
        };
        $setup = [
            'classesToResolve' => [$handler::class, $converter::class, VoucherUsedInWaysOutTest::class, ...array_map(static fn (object $service): string => $service::class, $services)],
            'containerOrAvailableServices' => [$handler, $converter, ...$services, DbalConnectionFactory::class => $this->connectionForTenantA(), 'second_connection' => $this->connectionForTenantB()],
            'extensionObjects' => [$eventStore, $dbal, DynamicConsistencyBoundaryConfiguration::createWithDefaults(), SimpleMessageChannelBuilder::createQueueChannel('vouchers')],
            'enabledModules' => [ModulePackageList::DBAL_PACKAGE, ModulePackageList::EVENT_SOURCING_PACKAGE],
            'licenceKey' => LicenceTesting::VALID_LICENCE,
        ];
        EcotoneLite::bootstrapFlowTesting(...$setup, testConfiguration: TestConfiguration::createWithDefaults()->withDatabaseTablesSetUpOnBootstrap(true));

        return EcotoneLite::bootstrap(...$setup);
    }
}

final readonly class VoucherUsedInWaysOutTest
{
    public function __construct(#[EventTag('voucher')] public string $voucherId)
    {
    }
}
