<?php

declare(strict_types=1);

namespace Test\Ecotone\EventSourcing\Integration\Tagging;

use Closure;
use Ecotone\Api\Attribute\Aggregate;
use Ecotone\Api\Attribute\AggregateType;
use Ecotone\Api\Attribute\Apply;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Converter;
use Ecotone\Api\Attribute\DecisionBoundary;
use Ecotone\Api\Attribute\DecisionModel;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\EventSourcingAggregate;
use Ecotone\Api\Attribute\EventSourcingSaga;
use Ecotone\Api\Attribute\EventTag;
use Ecotone\Api\Attribute\Fetch;
use Ecotone\Api\Attribute\Identifier;
use Ecotone\Api\Attribute\MediaTypeConverter;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\Dbal\ExtensionObject\DbalBackedMessageChannelBuilder;
use Ecotone\Api\Dbal\ExtensionObject\DbalConfiguration;
use Ecotone\Api\Dbal\ExtensionObject\DbalConnectionReference;
use Ecotone\Api\Dbal\ExtensionObject\MultiTenantConfiguration;
use Ecotone\Api\ErrorCode\DecisionModelErrorCode;
use Ecotone\Api\ErrorCode\EventSourcingErrorCode;
use Ecotone\Api\EventSourcing\AppendCondition;
use Ecotone\Api\EventSourcing\DecisionModelConcurrencyException;
use Ecotone\Api\EventSourcing\DynamicConsistencyBoundaryConfiguration;
use Ecotone\Api\EventSourcing\ErrorCode\DbalEventSourcingErrorCode;
use Ecotone\Api\EventSourcing\EventCriteria;
use Ecotone\Api\EventSourcing\EventSourcingConfiguration;
use Ecotone\Api\EventSourcing\EventStore;
use Ecotone\Api\EventSourcing\Stream;
use Ecotone\Api\EventSourcing\StreamConfiguration;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\InstantRetryConfiguration;
use Ecotone\Api\ExtensionObject\MediaType;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\TestConfiguration;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Messaging\ConfiguredMessagingSystem;
use Ecotone\Api\Messaging\InMemoryDocumentStore;
use Ecotone\Api\Modelling\WithAggregateVersioning;
use Ecotone\Api\Projecting\FromStream;
use Ecotone\Api\Projecting\Partitioned;
use Ecotone\Api\Projecting\Projection;
use Ecotone\Api\Tracing\InMemorySpanRecorder;
use Ecotone\Api\Tracing\Span;
use Ecotone\Api\Tracing\TracingConfiguration;
use Ecotone\Messaging\Conversion\Converter as MediaTypeAwareConverter;
use Ecotone\Messaging\Handler\Type;
use Ecotone\Test\LicenceTesting;
use PHPUnit\Framework\Attributes\DataProvider;
use Test\Ecotone\EventSourcing\EventSourcingMessagingTestCase;
use Throwable;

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
final class DecisionFollowsConnectionOfItsStreamTest extends EventSourcingMessagingTestCase
{
    public static function storages(): iterable
    {
        yield 'database' => [false];
        yield 'in memory' => [true];
    }

    #[DataProvider('storages')]
    public function test_a_decision_on_a_stream_of_another_connection_sees_its_earlier_events(bool $inMemory): void
    {
        $handler = $this->handlerAppendingOnTheSecondConnection();
        $ecotone = $this->bootstrap([$handler], $inMemory);

        foreach (['first', 'second', 'third'] as $note) {
            $ecotone->sendCommandWithRouting('use', new UseVoucherOnAnotherConnection('voucher-1', $note));
        }

        self::assertSame([[], ['first'], ['first', 'second']], $handler->seen);
    }

    #[DataProvider('storages')]
    public function test_two_decisions_on_one_tag_on_another_connection_cannot_both_pass(bool $inMemory): void
    {
        $handler = $this->handlerAppendingOnTheSecondConnection();
        $ecotone = $this->bootstrap([$handler], $inMemory);
        $ecotone->sendCommandWithRouting('use', new UseVoucherOnAnotherConnection('voucher-1', 'first'));
        $handler->whileDeciding = fn () => $ecotone->getGateway(EventStore::class)->appendTo('second_stream', [new VoucherUsedOnAnotherConnection('voucher-1', 'meanwhile')]);

        $this->expectException(DecisionModelConcurrencyException::class);

        $ecotone->sendCommandWithRouting('use', new UseVoucherOnAnotherConnection('voucher-1', 'second'));
    }

    public function test_an_event_handler_appending_on_another_connection_decides_on_its_earlier_events(): void
    {
        $handler = new class () {
            public array $seen = [];

            #[EventHandler(endpointId: 'voucher.on_requested')]
            #[Stream('second_stream')]
            public function on(VoucherRequestedOnAnotherConnection $event, VoucherUsesOnAnotherConnection $uses): array
            {
                $this->seen[] = $uses->notes;

                return [new VoucherUsedOnAnotherConnection($event->voucherId, $event->note)];
            }
        };
        $ecotone = $this->bootstrap([$handler]);

        $ecotone->publishEvent(new VoucherRequestedOnAnotherConnection('voucher-1', 'first'));
        $ecotone->publishEvent(new VoucherRequestedOnAnotherConnection('voucher-1', 'second'));

        self::assertSame([[], ['first']], $handler->seen);
    }

    public function test_a_query_handler_reads_a_decision_model_on_the_connection_of_the_stream_its_method_or_class_declares(): void
    {
        $byMethod = new class () {
            #[QueryHandler('uses.by_method')]
            #[Stream('second_stream')]
            public function uses(UseVoucherOnAnotherConnection $query, VoucherUsesOnAnotherConnection $uses): array
            {
                return $uses->notes;
            }
        };
        $byClass = new #[Stream('second_stream')] class () {
            #[QueryHandler('uses.by_class')]
            public function uses(UseVoucherOnAnotherConnection $query, VoucherUsesOnAnotherConnection $uses): array
            {
                return $uses->notes;
            }
        };
        $withoutStream = new class () {
            #[QueryHandler('uses.without_stream')]
            public function uses(UseVoucherOnAnotherConnection $query, VoucherUsesOnAnotherConnection $uses): array
            {
                return $uses->notes;
            }
        };
        $ecotone = $this->bootstrap([$byMethod, $byClass, $withoutStream]);
        $ecotone->getGateway(EventStore::class)->appendTo('ecotone_event_stream', [new VoucherUsedOnAnotherConnection('voucher-1', 'default')]);
        $ecotone->getGateway(EventStore::class)->appendTo('second_stream', [new VoucherUsedOnAnotherConnection('voucher-1', 'second')]);
        $query = new UseVoucherOnAnotherConnection('voucher-1', '');

        self::assertSame(['second'], $ecotone->sendQueryWithRouting('uses.by_method', $query));
        self::assertSame(['second'], $ecotone->sendQueryWithRouting('uses.by_class', $query));
        self::assertSame(['default'], $ecotone->sendQueryWithRouting('uses.without_stream', $query));
    }

    #[DataProvider('storages')]
    public function test_a_query_handler_declaring_no_stream_reads_a_model_backed_by_an_aggregate_of_another_connection(bool $inMemory): void
    {
        $handler = new class () {
            #[QueryHandler('book.notes')]
            public function notes(UseVoucherOnAnotherConnection $query, NotesOfBookOnAnotherConnection $notes): array
            {
                return $notes->notes;
            }
        };
        $ecotone = $this->bootstrap([$handler], $inMemory, classes: [VoucherBookOnAnotherConnection::class, NotesOfBookOnAnotherConnection::class]);
        $ecotone->sendCommandWithRouting('book.open', new UseVoucherOnAnotherConnection('voucher-1', 'opened'));

        self::assertSame(['opened'], $ecotone->sendQueryWithRouting('book.notes', new UseVoucherOnAnotherConnection('voucher-1', '')));
    }

    #[DataProvider('storages')]
    public function test_a_query_handler_reads_the_counter_of_the_aggregate_behind_its_model_when_both_are_on_one_connection(bool $inMemory): void
    {
        $handler = new class () {
            #[QueryHandler('home_book.notes')]
            public function notes(UseVoucherOnAnotherConnection $query, NotesOfBookOnDefaultConnection $notes): array
            {
                return $notes->notes;
            }
        };
        $recorder = new InMemorySpanRecorder();
        $ecotone = $this->bootstrap([$handler, $recorder], $inMemory, classes: [VoucherBookOnDefaultConnection::class, NotesOfBookOnDefaultConnection::class], extensionObjects: [TracingConfiguration::createWithDefaults()->withSpanRecorder(InMemorySpanRecorder::class)]);
        $ecotone->sendCommandWithRouting('home_book.open', new UseVoucherOnAnotherConnection('voucher-1', 'opened'));

        self::assertSame(['opened'], $ecotone->sendQueryWithRouting('home_book.notes', new UseVoucherOnAnotherConnection('voucher-1', '')));
        self::assertSame(['aggregate_voucher_home_book:voucher-1=1'], $this->capturedVersionsIn($recorder));
    }

    #[DataProvider('storages')]
    public function test_a_query_handler_reads_a_model_of_an_aggregate_on_another_connection_without_its_counter(bool $inMemory): void
    {
        $onHome = new class () {
            #[QueryHandler('book.notes')]
            public function notes(UseVoucherOnAnotherConnection $query, NotesOfBookOnAnotherConnection $notes): array
            {
                return $notes->notes;
            }
        };
        $besideTheAggregate = new class () {
            #[QueryHandler('book.notes_beside_it')]
            #[Stream('second_stream')]
            public function notes(UseVoucherOnAnotherConnection $query, NotesOfBookOnAnotherConnection $notes): array
            {
                return $notes->notes;
            }
        };
        $recorder = new InMemorySpanRecorder();
        $ecotone = $this->bootstrap([$onHome, $besideTheAggregate, $recorder], $inMemory, classes: [VoucherBookOnAnotherConnection::class, NotesOfBookOnAnotherConnection::class], extensionObjects: [TracingConfiguration::createWithDefaults()->withSpanRecorder(InMemorySpanRecorder::class)]);
        $ecotone->sendCommandWithRouting('book.open', new UseVoucherOnAnotherConnection('voucher-1', 'opened'));
        $query = new UseVoucherOnAnotherConnection('voucher-1', '');

        self::assertSame(['opened'], $ecotone->sendQueryWithRouting('book.notes', $query));
        self::assertSame(['opened'], $ecotone->sendQueryWithRouting('book.notes_beside_it', $query));
        self::assertSame(['', 'aggregate_voucher_book:voucher-1=1'], $this->capturedVersionsIn($recorder));
    }

    public function test_an_aggregate_stored_on_another_connection_decides_on_the_events_of_that_connection(): void
    {
        $ecotone = $this->bootstrap([], classes: [VoucherBookOnAnotherConnection::class]);

        $ecotone->sendCommandWithRouting('book.open', new UseVoucherOnAnotherConnection('voucher-1', 'opened'));
        $ecotone->sendCommandWithRouting('book.use', new UseVoucherOnAnotherConnection('voucher-1', 'first'));
        $ecotone->sendCommandWithRouting('book.use', new UseVoucherOnAnotherConnection('voucher-1', 'second'));

        self::assertSame(['opened', 'seen 1', 'seen 2'], $this->notesIn($ecotone, 'second_books'));
    }

    #[DataProvider('storages')]
    public function test_a_decision_boundary_on_another_connection_guards_the_append_there(bool $inMemory): void
    {
        $handler = new class () {
            public ?Closure $whileDeciding = null;

            #[DecisionBoundary]
            public static function boundary(UseVoucherOnAnotherConnection $command): EventCriteria
            {
                return EventCriteria::tag('voucher', $command->voucherId);
            }

            #[CommandHandler('use')]
            #[Stream('second_stream')]
            public function use(UseVoucherOnAnotherConnection $command): array
            {
                $this->whileDeciding?->__invoke();

                return [new VoucherUsedOnAnotherConnection($command->voucherId, $command->note)];
            }
        };
        $ecotone = $this->bootstrap([$handler], $inMemory);
        $ecotone->sendCommandWithRouting('use', new UseVoucherOnAnotherConnection('voucher-1', 'first'));
        $ecotone->sendCommandWithRouting('use', new UseVoucherOnAnotherConnection('voucher-1', 'second'));
        self::assertSame(['first', 'second'], $this->notesIn($ecotone, 'second_stream'));
        $handler->whileDeciding = fn () => $ecotone->getGateway(EventStore::class)->appendTo('second_stream', [new VoucherUsedOnAnotherConnection('voucher-1', 'meanwhile')]);

        $this->expectException(DecisionModelConcurrencyException::class);

        $ecotone->sendCommandWithRouting('use', new UseVoucherOnAnotherConnection('voucher-1', 'third'));
    }

    public function test_an_aggregate_fetched_into_a_decision_on_its_own_connection_guards_that_decision(): void
    {
        $handler = new class () {
            public ?Closure $whileDeciding = null;

            #[CommandHandler('use')]
            #[Stream('second_stream')]
            public function use(UseVoucherOnAnotherConnection $command, #[Fetch('payload.voucherId')] VoucherBookOnAnotherConnection $book, VoucherUsesOnAnotherConnection $uses): array
            {
                $this->whileDeciding?->__invoke();

                return [new VoucherUsedOnAnotherConnection('of-the-book', $command->note)];
            }
        };
        $ecotone = $this->bootstrap([$handler], classes: [VoucherBookOnAnotherConnection::class]);
        $ecotone->sendCommandWithRouting('book.open', new UseVoucherOnAnotherConnection('voucher-1', 'opened'));
        $ecotone->sendCommandWithRouting('use', new UseVoucherOnAnotherConnection('voucher-1', 'accepted'));
        self::assertSame(['accepted'], $this->notesIn($ecotone, 'second_stream'));
        $handler->whileDeciding = fn () => $ecotone->sendCommandWithRouting('book.rename', new UseVoucherOnAnotherConnection('voucher-1', 'renamed'));

        $this->expectException(DecisionModelConcurrencyException::class);

        $ecotone->sendCommandWithRouting('use', new UseVoucherOnAnotherConnection('voucher-1', 'refused'));
    }

    #[DataProvider('storages')]
    public function test_a_decision_fetching_an_aggregate_of_another_connection_is_refused_at_start(bool $inMemory): void
    {
        $handler = new class () {
            #[CommandHandler('use')]
            public function use(UseVoucherOnAnotherConnection $command, #[Fetch('payload.voucherId')] PlainVoucherBookOnAnotherConnection $book, VoucherUsesOnAnotherConnection $uses): array
            {
                return [];
            }
        };

        $exception = $this->refusalOf(fn () => $this->bootstrap([$handler], $inMemory, classes: [PlainVoucherBookOnAnotherConnection::class]));

        self::assertSame(DecisionModelErrorCode::FetchedAggregateOnOtherConnection->value, $exception->getCode());
        self::assertStringContainsString(PlainVoucherBookOnAnotherConnection::class . ' is fetched into ' . $handler::class . '::use, which appends to stream \'ecotone_event_stream\' on connection \'' . DbalConnectionFactory::class . '\' (the event store\'s connection), but changes of ' . PlainVoucherBookOnAnotherConnection::class . ' are tracked with its stream \'second_books\' on connection \'second_connection\'', $exception->getMessage());
        self::assertStringContainsString('Let ' . $handler::class . '::use append on the connection of the aggregate, with #[Stream(\'<stream>\')] on it and StreamConfiguration::create(\'<stream>\')->withConnection(\'second_connection\'), or store the aggregate on the connection of the handler, with #[Stream(\'<stream>\')] on ' . PlainVoucherBookOnAnotherConnection::class . ' and StreamConfiguration::create(\'<stream>\')->withConnection(\'' . DbalConnectionFactory::class . '\'), or fetch the aggregate in a separate handler', $exception->getMessage());
        self::assertStringContainsString('Changing the connection of a stream leaves the events it already holds on the old connection: move them first, otherwise the next decision reads an empty history.', $exception->getMessage());
        self::assertStringContainsString('Two reference names count as two connections, also when they lead to one database', $exception->getMessage());
    }

    public function test_a_boundary_decision_fetching_an_aggregate_of_another_connection_is_refused_without_any_decision_model(): void
    {
        $handler = new class () {
            #[DecisionBoundary]
            public static function boundary(UseVoucherOnAnotherConnection $command): EventCriteria
            {
                return EventCriteria::tag('voucher', $command->voucherId);
            }

            #[CommandHandler('use')]
            public function use(UseVoucherOnAnotherConnection $command, #[Fetch('payload.voucherId')] PlainVoucherBookOnAnotherConnection $book): array
            {
                return [];
            }
        };

        $exception = $this->refusalOf(fn () => $this->bootstrap([$handler], classes: [PlainVoucherBookOnAnotherConnection::class], withModel: false));

        self::assertSame(DecisionModelErrorCode::FetchedAggregateOnOtherConnection->value, $exception->getCode());
    }

    public function test_a_state_based_aggregate_fetched_into_a_decision_on_another_connection_is_refused_at_start(): void
    {
        $handler = new class () {
            #[CommandHandler('use')]
            #[Stream('second_stream')]
            public function use(UseVoucherOnAnotherConnection $command, #[Fetch('payload.voucherId')] VoucherCardOnDefaultConnection $card, VoucherUsesOnAnotherConnection $uses): array
            {
                return [];
            }
        };

        $exception = $this->refusalOf(fn () => $this->bootstrap([$handler], classes: [VoucherCardOnDefaultConnection::class]));

        self::assertSame(DecisionModelErrorCode::FetchedAggregateOnOtherConnection->value, $exception->getCode());
        self::assertStringContainsString('which appends to stream \'second_stream\' on connection \'second_connection\', but changes of ' . VoucherCardOnDefaultConnection::class . ' are tracked as every state-based aggregate on connection \'' . DbalConnectionFactory::class . '\' (the event store\'s connection)', $exception->getMessage());
        self::assertStringContainsString('with #[Stream(\'<stream>\')] on it and StreamConfiguration::create(\'<stream>\')->withConnection(\'' . DbalConnectionFactory::class . '\'), or fetch the aggregate in a separate handler', $exception->getMessage());
        self::assertStringNotContainsString('store the aggregate on the connection of the handler', $exception->getMessage());
    }

    #[DataProvider('storages')]
    public function test_an_event_sourced_aggregate_without_a_stream_fetched_into_a_decision_on_another_connection_is_refused_at_start(bool $inMemory): void
    {
        $handler = new class () {
            #[CommandHandler('use')]
            #[Stream('second_stream')]
            public function use(UseVoucherOnAnotherConnection $command, #[Fetch('payload.voucherId')] PlainVoucherBookOnDefaultConnection $book, VoucherUsesOnAnotherConnection $uses): array
            {
                return [];
            }
        };

        $exception = $this->refusalOf(fn () => $this->bootstrap([$handler], $inMemory, classes: [PlainVoucherBookOnDefaultConnection::class]));

        self::assertSame(DecisionModelErrorCode::FetchedAggregateOnOtherConnection->value, $exception->getCode());
        self::assertSame(
            PlainVoucherBookOnDefaultConnection::class . ' is fetched into ' . $handler::class . '::use, which appends to stream \'second_stream\' on connection \'second_connection\', '
            . 'but changes of ' . PlainVoucherBookOnDefaultConnection::class . ' are tracked with its stream \'ecotone_event_stream\' on connection \'' . DbalConnectionFactory::class . '\' (the event store\'s connection), so a change saved while the handler decides would not be noticed. '
            . 'Let ' . $handler::class . '::use append on the connection of the aggregate, with #[Stream(\'<stream>\')] on it and StreamConfiguration::create(\'<stream>\')->withConnection(\'' . DbalConnectionFactory::class . '\'), '
            . 'or store the aggregate on the connection of the handler, with #[Stream(\'<stream>\')] on ' . PlainVoucherBookOnDefaultConnection::class . ' and StreamConfiguration::create(\'<stream>\')->withConnection(\'second_connection\'), or fetch the aggregate in a separate handler. '
            . 'Changing the connection of a stream leaves the events it already holds on the old connection: move them first, otherwise the next decision reads an empty history. '
            . 'Two reference names count as two connections, also when they lead to one database.',
            $exception->getMessage(),
        );
    }

    #[DataProvider('storages')]
    public function test_criteria_of_an_aggregate_naming_another_connection_than_its_stream_are_refused(bool $inMemory): void
    {
        $ecotone = $this->bootstrap([], $inMemory, classes: [VoucherBookOnAnotherConnection::class]);
        $criteria = EventCriteria::aggregate(VoucherBookOnAnotherConnection::class, 'voucher-1');

        $ecotone->getGateway(EventStore::class)->loadByCriteria($criteria->onConnection('second_connection'));
        $exception = $this->refusalOf(fn () => $ecotone->getGateway(EventStore::class)->loadByCriteria($criteria->onConnection(DbalConnectionFactory::class)));

        self::assertSame(EventSourcingErrorCode::EventCriteriaOverSeveralConnections->value, $exception->getCode());
        self::assertStringContainsString("EventCriteria::onConnection() names connection '" . DbalConnectionFactory::class . "'", $exception->getMessage());
    }

    #[DataProvider('storages')]
    public function test_a_boundary_naming_an_aggregate_of_another_connection_is_refused(bool $inMemory): void
    {
        $handler = new class () {
            #[DecisionBoundary]
            public static function boundary(UseVoucherOnAnotherConnection $command): EventCriteria
            {
                return EventCriteria::tag('voucher', $command->voucherId)->or(EventCriteria::aggregate(VoucherBookOnAnotherConnection::class, $command->voucherId));
            }

            #[CommandHandler('use')]
            public function use(UseVoucherOnAnotherConnection $command): array
            {
                return [new VoucherUsedOnAnotherConnection($command->voucherId, $command->note)];
            }
        };
        $ecotone = $this->bootstrap([$handler], $inMemory, classes: [VoucherBookOnAnotherConnection::class]);

        $exception = $this->refusalOf(fn () => $ecotone->sendCommandWithRouting('use', new UseVoucherOnAnotherConnection('voucher-1', 'first')));

        self::assertSame(EventSourcingErrorCode::EventCriteriaOverSeveralConnections->value, $exception->getCode());
        self::assertStringContainsString($handler::class . '::use appends to stream \'ecotone_event_stream\' on connection \'' . DbalConnectionFactory::class . '\' (the event store\'s connection), but the criteria it decides on reach over another connection: tag \'voucher\' is read on connection \'' . DbalConnectionFactory::class . '\' (the event store\'s connection), changes of ' . VoucherBookOnAnotherConnection::class . ' are tracked with its stream \'second_books\' on connection \'second_connection\'', $exception->getMessage());
        self::assertStringContainsString('Split the decision into two separate handlers, one for each connection, or bring them to one connection with StreamConfiguration::create(\'<stream>\')->withConnection(\'<connection>\') for the stream of ' . $handler::class . '::use and of ' . VoucherBookOnAnotherConnection::class, $exception->getMessage());
        self::assertStringContainsString('Changing the connection of a stream leaves the events it already holds on the old connection: move them first, otherwise the next decision reads an empty history.', $exception->getMessage());
        self::assertStringContainsString('Two reference names count as two connections, also when they lead to one database', $exception->getMessage());
        self::assertSame([], $this->notesIn($ecotone, 'ecotone_event_stream'));
    }

    #[DataProvider('storages')]
    public function test_a_boundary_naming_only_an_aggregate_of_another_connection_is_refused(bool $inMemory): void
    {
        $handler = new class () {
            #[DecisionBoundary]
            public static function boundary(UseVoucherOnAnotherConnection $command): EventCriteria
            {
                return EventCriteria::aggregate(VoucherBookOnAnotherConnection::class, $command->voucherId);
            }

            #[CommandHandler('use')]
            public function use(UseVoucherOnAnotherConnection $command): array
            {
                return [new VoucherUsedOnAnotherConnection($command->voucherId, $command->note)];
            }
        };
        $ecotone = $this->bootstrap([$handler], $inMemory, classes: [VoucherBookOnAnotherConnection::class]);

        $exception = $this->refusalOf(fn () => $ecotone->sendCommandWithRouting('use', new UseVoucherOnAnotherConnection('voucher-1', 'first')));

        self::assertSame(EventSourcingErrorCode::EventCriteriaOverSeveralConnections->value, $exception->getCode());
        self::assertStringContainsString($handler::class . '::use appends to stream \'ecotone_event_stream\'', $exception->getMessage());
        self::assertStringContainsString('reach over another connection: changes of ' . VoucherBookOnAnotherConnection::class . ' are tracked with its stream \'second_books\' on connection \'second_connection\'', $exception->getMessage());
    }

    #[DataProvider('storages')]
    public function test_a_load_of_an_aggregate_boundary_uses_the_connection_of_the_aggregate(bool $inMemory): void
    {
        $ecotone = $this->bootstrap([], $inMemory, classes: [VoucherBookOnAnotherConnection::class]);
        $ecotone->sendCommandWithRouting('book.open', new UseVoucherOnAnotherConnection('voucher-1', 'opened'));
        $eventStore = $ecotone->getGateway(EventStore::class);
        $condition = $eventStore->loadByCriteria(EventCriteria::aggregate(VoucherBookOnAnotherConnection::class, 'voucher-1'))->appendCondition;

        $eventStore->appendTo('second_stream', [new VoucherUsedOnAnotherConnection('voucher-1', 'guarded')], $condition);
        self::assertSame(['guarded'], $this->notesIn($ecotone, 'second_stream'));
        $ecotone->sendCommandWithRouting('book.rename', new UseVoucherOnAnotherConnection('voucher-1', 'renamed'));

        $this->expectException(DecisionModelConcurrencyException::class);

        $eventStore->appendTo('second_stream', [new VoucherUsedOnAnotherConnection('voucher-1', 'stale')], $condition);
    }

    #[DataProvider('storages')]
    public function test_a_load_whose_parts_name_two_connections_is_refused(bool $inMemory): void
    {
        $ecotone = $this->bootstrap([], $inMemory, classes: [VoucherBookOnAnotherConnection::class, VoucherCardOnDefaultConnection::class]);
        $criteria = EventCriteria::aggregate(VoucherBookOnAnotherConnection::class, 'voucher-1')->or(EventCriteria::aggregate(VoucherCardOnDefaultConnection::class, 'voucher-1'));

        $exception = $this->refusalOf(fn () => $ecotone->getGateway(EventStore::class)->loadByCriteria($criteria));

        self::assertSame(EventSourcingErrorCode::EventCriteriaOverSeveralConnections->value, $exception->getCode());
        self::assertStringContainsString('The criteria given to EventStore::loadByCriteria() reach over more than one connection: changes of ' . VoucherBookOnAnotherConnection::class . ' are tracked with its stream \'second_books\' on connection \'second_connection\', changes of ' . VoucherCardOnDefaultConnection::class . ' are tracked as every state-based aggregate on connection \'' . DbalConnectionFactory::class . '\' (the event store\'s connection)', $exception->getMessage());
        self::assertStringContainsString('Load the criteria of each connection with a loadByCriteria() of its own and guard an append of its own with each condition, or bring them to one connection with StreamConfiguration::create(\'<stream>\')->withConnection(\'<connection>\') for the stream of ' . VoucherBookOnAnotherConnection::class . '.', $exception->getMessage());
        self::assertStringContainsString('Changing the connection of a stream leaves the events it already holds on the old connection: move them first, otherwise the next decision reads an empty history.', $exception->getMessage());
        self::assertStringContainsString('Two reference names count as two connections, also when they lead to one database', $exception->getMessage());
    }

    #[DataProvider('storages')]
    public function test_a_load_over_two_connections_names_the_default_stream_of_an_event_sourced_aggregate_without_a_stream(bool $inMemory): void
    {
        $ecotone = $this->bootstrap([], $inMemory, classes: [PlainVoucherBookOnAnotherConnection::class, PlainVoucherBookOnDefaultConnection::class]);
        $criteria = EventCriteria::aggregate(PlainVoucherBookOnAnotherConnection::class, 'voucher-1')->or(EventCriteria::aggregate(PlainVoucherBookOnDefaultConnection::class, 'voucher-1'));

        $exception = $this->refusalOf(fn () => $ecotone->getGateway(EventStore::class)->loadByCriteria($criteria));

        self::assertSame(EventSourcingErrorCode::EventCriteriaOverSeveralConnections->value, $exception->getCode());
        self::assertSame(
            'The criteria given to EventStore::loadByCriteria() reach over more than one connection: changes of ' . PlainVoucherBookOnAnotherConnection::class . ' are tracked with its stream \'second_books\' on connection \'second_connection\', '
            . 'changes of ' . PlainVoucherBookOnDefaultConnection::class . ' are tracked with its stream \'ecotone_event_stream\' on connection \'' . DbalConnectionFactory::class . '\' (the event store\'s connection). '
            . 'Each connection counts its tags on its own and commits on its own, so no append could be guarded by all of them. '
            . 'Load the criteria of each connection with a loadByCriteria() of its own and guard an append of its own with each condition, '
            . 'or bring them to one connection with StreamConfiguration::create(\'<stream>\')->withConnection(\'<connection>\') for the stream of ' . PlainVoucherBookOnAnotherConnection::class . ' and of ' . PlainVoucherBookOnDefaultConnection::class . '. '
            . '' . PlainVoucherBookOnDefaultConnection::class . ' has no #[Stream], so it is in the default stream: to bring it to connection \'second_connection\', give it a stream of its own with #[Stream(\'<stream>\')] and configure it with StreamConfiguration::create(\'<stream>\')->withConnection(\'second_connection\'). '
            . 'Changing the connection of a stream leaves the events it already holds on the old connection: move them first, otherwise the next decision reads an empty history. '
            . 'Two reference names count as two connections, also when they lead to one database.',
            $exception->getMessage(),
        );
    }

    #[DataProvider('storages')]
    public function test_a_boundary_naming_an_event_sourced_aggregate_without_a_stream_tells_the_stream_to_add(bool $inMemory): void
    {
        $handler = new class () {
            #[DecisionBoundary]
            public static function boundary(UseVoucherOnAnotherConnection $command): EventCriteria
            {
                return EventCriteria::aggregate(PlainVoucherBookOnDefaultConnection::class, $command->voucherId);
            }

            #[CommandHandler('use')]
            #[Stream('second_stream')]
            public function use(UseVoucherOnAnotherConnection $command): array
            {
                return [new VoucherUsedOnAnotherConnection($command->voucherId, $command->note)];
            }
        };
        $ecotone = $this->bootstrap([$handler], $inMemory, classes: [PlainVoucherBookOnDefaultConnection::class]);

        $exception = $this->refusalOf(fn () => $ecotone->sendCommandWithRouting('use', new UseVoucherOnAnotherConnection('voucher-1', 'first')));

        self::assertSame(EventSourcingErrorCode::EventCriteriaOverSeveralConnections->value, $exception->getCode());
        self::assertSame(
            $handler::class . '::use appends to stream \'second_stream\' on connection \'second_connection\', but the criteria it decides on reach over another connection: '
            . 'changes of ' . PlainVoucherBookOnDefaultConnection::class . ' are tracked with its stream \'ecotone_event_stream\' on connection \'' . DbalConnectionFactory::class . '\' (the event store\'s connection). '
            . 'Each connection counts its tags on its own and commits on its own, so no append could be guarded by all of them. '
            . 'Split the decision into two separate handlers, one for each connection, '
            . 'or bring them to one connection with StreamConfiguration::create(\'<stream>\')->withConnection(\'<connection>\') for the stream of ' . $handler::class . '::use and of ' . PlainVoucherBookOnDefaultConnection::class . '. '
            . '' . PlainVoucherBookOnDefaultConnection::class . ' has no #[Stream], so it is in the default stream: to bring it to connection \'second_connection\', give it a stream of its own with #[Stream(\'<stream>\')] and configure it with StreamConfiguration::create(\'<stream>\')->withConnection(\'second_connection\'). '
            . 'Changing the connection of a stream leaves the events it already holds on the old connection: move them first, otherwise the next decision reads an empty history. '
            . 'Two reference names count as two connections, also when they lead to one database.',
            $exception->getMessage(),
        );
    }

    public static function seatsInBothOrdersOfTheirIdentifiers(): iterable
    {
        foreach (self::storages() as $storage => [$inMemory]) {
            yield "{$storage}, declared order" => [$inMemory, ['venue' => 'hall/1', 'number' => 'b,c']];
            yield "{$storage}, another order" => [$inMemory, ['number' => 'b,c', 'venue' => 'hall/1']];
        }
    }

    #[DataProvider('seatsInBothOrdersOfTheirIdentifiers')]
    public function test_a_boundary_naming_an_aggregate_with_several_identifiers_guards_the_append(bool $inMemory, array $seat): void
    {
        $handler = new class () {
            public ?Closure $whileDeciding = null;

            #[DecisionBoundary]
            public static function boundary(SellSeatWithSeveralIdentifiers $command): EventCriteria
            {
                return EventCriteria::tag('voucher', $command->voucherId)->or(EventCriteria::aggregate(SeatWithSeveralIdentifiersOnDefaultConnection::class, $command->seat));
            }

            #[CommandHandler('sell')]
            public function sell(SellSeatWithSeveralIdentifiers $command): array
            {
                $this->whileDeciding?->__invoke();

                return [new VoucherUsedOnAnotherConnection($command->voucherId, $command->note)];
            }
        };

        $this->assertASaleIsRefusedOnlyWhenTheSeatChangesMeanwhile($handler, $inMemory, $seat);
    }

    #[DataProvider('seatsInBothOrdersOfTheirIdentifiers')]
    public function test_a_fetched_aggregate_with_several_identifiers_guards_the_decision_it_is_fetched_into(bool $inMemory, array $seat): void
    {
        $handler = new class () {
            public ?Closure $whileDeciding = null;

            #[CommandHandler('sell')]
            public function sell(SellSeatWithSeveralIdentifiers $command, #[Fetch('payload.seat')] SeatWithSeveralIdentifiersOnDefaultConnection $seat, VoucherUsesOnAnotherConnection $uses): array
            {
                $this->whileDeciding?->__invoke();

                return [new VoucherUsedOnAnotherConnection($command->voucherId, $command->note)];
            }
        };

        $this->assertASaleIsRefusedOnlyWhenTheSeatChangesMeanwhile($handler, $inMemory, $seat);
    }

    #[DataProvider('seatsInBothOrdersOfTheirIdentifiers')]
    public function test_a_condition_loaded_for_an_aggregate_with_several_identifiers_guards_an_append(bool $inMemory, array $seat): void
    {
        $ecotone = $this->bootstrap([], $inMemory, classes: [SeatWithSeveralIdentifiersOnDefaultConnection::class]);
        $ecotone->sendCommandWithRouting('seat.add', ['venue' => 'hall/1', 'number' => 'b,c']);
        $eventStore = $ecotone->getGateway(EventStore::class);
        $condition = $eventStore->loadByCriteria(EventCriteria::aggregate(SeatWithSeveralIdentifiersOnDefaultConnection::class, $seat))->appendCondition;
        $ecotone->sendCommandWithRouting('seat.reserve', metadata: ['aggregate.id' => ['venue' => 'hall/1', 'number' => 'b,c']]);

        $this->expectException(DecisionModelConcurrencyException::class);

        $eventStore->appendTo('ecotone_event_stream', [new VoucherUsedOnAnotherConnection('voucher-1', 'refused')], $condition);
    }

    #[DataProvider('storages')]
    public function test_a_load_over_two_connections_is_refused_before_a_missing_identifier_is_looked_for(bool $inMemory): void
    {
        $ecotone = $this->bootstrap([], $inMemory, classes: [VoucherBookOnAnotherConnection::class, SeatWithSeveralIdentifiersOnDefaultConnection::class]);

        $exception = $this->refusalOf(fn () => $ecotone->getGateway(EventStore::class)->loadByCriteria(
            EventCriteria::aggregate(VoucherBookOnAnotherConnection::class, 'voucher-1')->or(EventCriteria::aggregate(SeatWithSeveralIdentifiersOnDefaultConnection::class, ['venue' => 'hall/1'])),
        ));

        self::assertSame(EventSourcingErrorCode::EventCriteriaOverSeveralConnections->value, $exception->getCode());
    }

    #[DataProvider('storages')]
    public function test_an_append_guarded_by_a_condition_of_another_connection_is_refused(bool $inMemory): void
    {
        $ecotone = $this->bootstrap([], $inMemory);
        $eventStore = $ecotone->getGateway(EventStore::class);
        $condition = $eventStore->loadByCriteria(EventCriteria::tag('voucher', 'voucher-1'))->appendCondition;

        $exception = $this->refusalOf(fn () => $eventStore->appendTo('second_stream', [new VoucherUsedOnAnotherConnection('voucher-1', 'first')], $condition));

        self::assertSame(EventSourcingErrorCode::AppendConditionOfOtherConnection->value, $exception->getCode());
        self::assertStringContainsString('An append condition read on connection \'' . DbalConnectionFactory::class . '\' cannot guard an append to stream \'second_stream\' on connection \'second_connection\'', $exception->getMessage());
        self::assertStringContainsString('configure this one with StreamConfiguration::create(\'second_stream\')->withConnection(\'' . DbalConnectionFactory::class . '\')', $exception->getMessage());
        self::assertStringContainsString('Changing the connection of a stream leaves the events it already holds on the old connection: move them first, otherwise the next decision reads an empty history.', $exception->getMessage());
        self::assertStringContainsString('Two reference names count as two connections, also when they lead to one database', $exception->getMessage());
        self::assertSame([], $this->notesIn($ecotone, 'second_stream'));
    }

    #[DataProvider('storages')]
    public function test_a_condition_joined_with_an_empty_one_still_belongs_to_the_connection_it_was_read_on(bool $inMemory): void
    {
        $eventStore = $this->bootstrap([], $inMemory)->getGateway(EventStore::class);
        $condition = $eventStore->loadByCriteria(EventCriteria::tag('voucher', 'voucher-1'))->appendCondition;

        foreach ([AppendCondition::empty()->mergeWith($condition), $condition->mergeWith(AppendCondition::empty())] as $joined) {
            $exception = $this->refusalOf(fn () => $eventStore->appendTo('second_stream', [new VoucherUsedOnAnotherConnection('voucher-1', 'first')], $joined));

            self::assertSame(EventSourcingErrorCode::AppendConditionOfOtherConnection->value, $exception->getCode());
        }
    }

    #[DataProvider('storages')]
    public function test_joining_conditions_of_two_connections_is_refused(bool $inMemory): void
    {
        $ecotone = $this->bootstrap([], $inMemory, classes: [VoucherBookOnAnotherConnection::class]);
        $eventStore = $ecotone->getGateway(EventStore::class);
        $onDefault = $eventStore->loadByCriteria(EventCriteria::tag('voucher', 'voucher-1'))->appendCondition;
        $onSecond = $eventStore->loadByCriteria(EventCriteria::aggregate(VoucherBookOnAnotherConnection::class, 'voucher-1'))->appendCondition;

        $exception = $this->refusalOf(fn () => $onDefault->mergeWith($onSecond));

        self::assertSame(EventSourcingErrorCode::AppendConditionOfOtherConnection->value, $exception->getCode());
        self::assertStringContainsString('Append conditions read on connection \'' . DbalConnectionFactory::class . '\' and on connection \'second_connection\' cannot be joined', $exception->getMessage());
        self::assertStringContainsString('give the streams of the aggregates and events you load one and the same connection, with StreamConfiguration::create(\'<stream>\')->withConnection(\'<connection>\')', $exception->getMessage());
        self::assertStringNotContainsString('cannot guard an append to stream', $exception->getMessage());
        self::assertStringContainsString('Changing the connection of a stream leaves the events it already holds on the old connection: move them first, otherwise the next decision reads an empty history.', $exception->getMessage());
        self::assertStringContainsString('Two reference names count as two connections, also when they lead to one database', $exception->getMessage());
    }

    public function test_a_snapshot_of_a_decision_model_is_not_shared_between_two_connections(): void
    {
        $onDefault = new class () {
            public array $seen = [];

            #[CommandHandler('use_on_default')]
            public function use(UseVoucherOnAnotherConnection $command, VoucherUsesOnAnotherConnection $uses): array
            {
                $this->seen[] = $uses->notes;

                return [new VoucherUsedOnAnotherConnection($command->voucherId, $command->note)];
            }
        };
        $onSecond = $this->handlerAppendingOnTheSecondConnection();
        $documents = InMemoryDocumentStore::createEmpty();
        $ecotone = $this->bootstrap([$onDefault, $onSecond], snapshots: $documents);

        foreach (['default-1', 'default-2', 'default-3'] as $note) {
            $ecotone->sendCommandWithRouting('use_on_default', new UseVoucherOnAnotherConnection('voucher-1', $note));
        }
        foreach (['second-1', 'second-2', 'second-3'] as $note) {
            $ecotone->sendCommandWithRouting('use', new UseVoucherOnAnotherConnection('voucher-1', $note));
        }
        $ecotone->sendCommandWithRouting('use_on_default', new UseVoucherOnAnotherConnection('voucher-1', 'default-4'));
        $ecotone->sendCommandWithRouting('use', new UseVoucherOnAnotherConnection('voucher-1', 'second-4'));

        self::assertSame(['default-1', 'default-2', 'default-3'], $onDefault->seen[3]);
        self::assertSame(['second-1', 'second-2', 'second-3'], $onSecond->seen[3]);
        self::assertSame(2, $documents->countDocuments('decision_model_snapshots_' . VoucherUsesOnAnotherConnection::class));
        self::assertNotNull($documents->findDocument('decision_model_snapshots_' . VoucherUsesOnAnotherConnection::class, 'voucher|voucher-1'));
        self::assertNotNull($documents->findDocument('decision_model_snapshots_' . VoucherUsesOnAnotherConnection::class, 'connection=second_connection&voucher|voucher-1'));
    }

    public function test_a_decision_on_the_connection_of_the_tenants_sees_the_events_of_the_active_tenant_only(): void
    {
        $handler = new class () {
            public array $seen = [];

            #[CommandHandler('use')]
            #[Stream('tenant_stream')]
            public function use(UseVoucherOnAnotherConnection $command, VoucherUsesOnAnotherConnection $uses): array
            {
                $this->seen[] = $uses->notes;

                return [new VoucherUsedOnAnotherConnection($command->voucherId, $command->note)];
            }
        };
        $home = new DbalConnectionFactory('sqlite:///' . sys_get_temp_dir() . '/ecotone_home_' . uniqid('', true) . '.db');
        foreach ([$this->connectionForTenantA(), $this->connectionForTenantB()] as $tenant) {
            $this->setUpStreamAndTagTablesOn($tenant);
        }
        $ecotone = $this->flowTestOf(
            handlers: [$handler],
            classes: [],
            connections: [DbalConnectionFactory::class => $home, 'tenant_a_connection' => $this->connectionForTenantA(), 'tenant_b_connection' => $this->connectionForTenantB()],
            extensionObjects: [
                EventSourcingConfiguration::createWithDefaults(),
                $this->dbalConfiguration(),
                MultiTenantConfiguration::create('tenant', ['tenant_a' => 'tenant_a_connection', 'tenant_b' => 'tenant_b_connection'], 'tenants'),
                StreamConfiguration::create('tenant_stream')->withConnection('tenants'),
            ],
            setUpTables: false,
        );

        foreach ([['tenant_a', 'a-1'], ['tenant_b', 'b-1'], ['tenant_a', 'a-2'], ['tenant_b', 'b-2']] as [$tenant, $note]) {
            $ecotone->sendCommandWithRouting('use', new UseVoucherOnAnotherConnection('voucher-1', $note), metadata: ['tenant' => $tenant]);
        }

        self::assertSame([[], [], ['a-1'], ['b-1']], $handler->seen);
    }

    public function test_a_handler_appends_to_a_stream_of_ecotone_1x_on_another_connection(): void
    {
        $handler = new class () {
            public array $seen = [];

            #[CommandHandler('use')]
            #[Stream('App\Vouchers')]
            public function use(UseVoucherOnAnotherConnection $command, VoucherUsesOnAnotherConnection $uses): array
            {
                $this->seen[] = $uses->notes;

                return [new VoucherUsedOnAnotherConnection($command->voucherId, $command->note)];
            }
        };
        $ecotone = $this->bootstrap([$handler], extensionObjects: [StreamConfiguration::createdByEcotone1('App\Vouchers')->withConnection('second_connection')]);

        $ecotone->sendCommandWithRouting('use', new UseVoucherOnAnotherConnection('voucher-1', 'first'));
        $ecotone->sendCommandWithRouting('use', new UseVoucherOnAnotherConnection('voucher-1', 'second'));

        self::assertSame([[], ['first']], $handler->seen);
        self::assertSame(['first', 'second'], $this->notesIn($ecotone, 'App\Vouchers'));
    }

    public function test_a_handler_appending_to_a_stream_of_ecotone_1x_is_refused_an_event_a_partitioned_projection_would_skip(): void
    {
        $handler = new class () {
            #[CommandHandler('use')]
            #[Stream('App\Vouchers')]
            public function use(UseVoucherOnAnotherConnection $command, VoucherUsesOnAnotherConnection $uses): array
            {
                return [new VoucherUsedOnAnotherConnection($command->voucherId, $command->note)];
            }
        };
        $projection = new #[Projection('voucher_uses'), Partitioned, FromStream('App\Vouchers', aggregateType: 'voucher')] class () {
            #[EventHandler]
            public function when(VoucherUsedOnAnotherConnection $event): void
            {
            }
        };
        $ecotone = $this->bootstrap([$handler, $projection], extensionObjects: [StreamConfiguration::createdByEcotone1('App\Vouchers')]);

        $exception = $this->refusalOf(fn () => $ecotone->sendCommandWithRouting('use', new UseVoucherOnAnotherConnection('voucher-1', 'first')));

        self::assertSame(DbalEventSourcingErrorCode::AggregatelessEventInPartitionedStream->value, $exception->getCode());
        self::assertSame([], $this->notesIn($ecotone, 'App\Vouchers'));
    }

    public function test_an_asynchronous_handler_on_another_connection_than_its_messages_decides_on_its_earlier_events(): void
    {
        $handler = $this->asynchronousHandlerAppendingOnTheSecondConnection();
        $ecotone = $this->bootstrap([$handler], extensionObjects: [DbalBackedMessageChannelBuilder::create('async')]);
        $ecotone->sendCommandWithRouting('use', new UseVoucherOnAnotherConnection('voucher-1', 'first'));
        $ecotone->sendCommandWithRouting('use', new UseVoucherOnAnotherConnection('voucher-1', 'second'));
        self::assertSame([], $this->notesIn($ecotone, 'second_stream'));

        $ecotone->run('async', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 2, executionTimeLimitInMilliseconds: 5000));

        self::assertSame([[], ['first']], $handler->seen);
        self::assertSame(['first', 'second'], $this->notesIn($ecotone, 'second_stream'));
    }

    public function test_an_asynchronous_handler_on_another_connection_than_its_messages_fails_when_its_decision_is_outdated(): void
    {
        $handler = $this->asynchronousHandlerAppendingOnTheSecondConnection();
        $ecotone = $this->bootstrap([$handler], extensionObjects: [DbalBackedMessageChannelBuilder::create('async')]);
        $ecotone->sendCommandWithRouting('use', new UseVoucherOnAnotherConnection('voucher-1', 'refused'));
        $handler->whileDeciding = fn () => $ecotone->getGateway(EventStore::class)->appendTo('second_stream', [new VoucherUsedOnAnotherConnection('voucher-1', 'meanwhile')]);

        $exception = $this->refusalOf(fn () => $ecotone->run('async', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1, executionTimeLimitInMilliseconds: 5000)));

        self::assertInstanceOf(DecisionModelConcurrencyException::class, $exception);
        self::assertSame(['meanwhile'], $this->notesIn($ecotone, 'second_stream'));
    }

    #[DataProvider('storages')]
    public function test_a_decision_on_another_connection_interrupted_once_passes_on_the_instant_retry(bool $inMemory): void
    {
        $handler = $this->handlerAppendingOnTheSecondConnection();
        $ecotone = $this->bootstrap([$handler], $inMemory, extensionObjects: [InstantRetryConfiguration::createWithDefaults()->withCommandBusRetry(true, 3, [DecisionModelConcurrencyException::class])]);
        $ecotone->sendCommandWithRouting('use', new UseVoucherOnAnotherConnection('voucher-1', 'first'));
        $handler->whileDeciding = function () use ($handler, $ecotone): void {
            $handler->whileDeciding = null;
            $ecotone->getGateway(EventStore::class)->appendTo('second_stream', [new VoucherUsedOnAnotherConnection('voucher-1', 'meanwhile')]);
        };

        $ecotone->sendCommandWithRouting('use', new UseVoucherOnAnotherConnection('voucher-1', 'second'));

        self::assertSame([[], ['first'], ['first', 'meanwhile']], $handler->seen);
        self::assertSame(['first', 'meanwhile', 'second'], $this->notesIn($ecotone, 'second_stream'));
    }

    public function test_a_saga_stored_on_another_connection_decides_on_the_events_of_that_connection(): void
    {
        $saga = new
        #[EventSourcingSaga]
        #[AggregateType('voucher_saga')]
        #[Stream('second_sagas')]
        class () {
            use WithAggregateVersioning;

            #[Identifier]
            private string $voucherId;

            #[EventHandler]
            public static function start(VoucherRequestedOnAnotherConnection $event): array
            {
                return [new VoucherUsedOnAnotherConnection($event->voucherId, $event->note)];
            }

            #[CommandHandler('saga.use')]
            public function use(UseVoucherOnAnotherConnection $command, VoucherUsesOnAnotherConnection $uses): array
            {
                return [new VoucherUsedOnAnotherConnection($command->voucherId, 'seen ' . count($uses->notes))];
            }

            #[Apply]
            public function used(VoucherUsedOnAnotherConnection $event): void
            {
                $this->voucherId = $event->voucherId;
            }
        };
        $ecotone = $this->bootstrap([], classes: [$saga::class]);

        $ecotone->publishEvent(new VoucherRequestedOnAnotherConnection('voucher-1', 'started'));
        $ecotone->sendCommandWithRouting('saga.use', new UseVoucherOnAnotherConnection('voucher-1', 'first'));
        $ecotone->sendCommandWithRouting('saga.use', new UseVoucherOnAnotherConnection('voucher-1', 'second'));

        self::assertSame(['started', 'seen 1', 'seen 2'], $this->notesIn($ecotone, 'second_sagas'));
    }

    public function test_an_aggregate_inheriting_its_stream_decides_on_the_connection_of_that_stream(): void
    {
        $book = new
        #[EventSourcingAggregate]
        #[AggregateType('inheriting_voucher_book')]
        class () extends VoucherBookDeclaringAStreamOnAnotherConnection {
            use WithAggregateVersioning;

            #[Identifier]
            private string $voucherId;

            #[CommandHandler('inheriting_book.open')]
            public static function open(UseVoucherOnAnotherConnection $command): array
            {
                return [new VoucherUsedOnAnotherConnection($command->voucherId, $command->note)];
            }

            #[CommandHandler('inheriting_book.use')]
            public function use(UseVoucherOnAnotherConnection $command, VoucherUsesOnAnotherConnection $uses): array
            {
                return [new VoucherUsedOnAnotherConnection($command->voucherId, 'seen ' . count($uses->notes))];
            }

            #[Apply]
            public function used(VoucherUsedOnAnotherConnection $event): void
            {
                $this->voucherId = $event->voucherId;
            }
        };
        $ecotone = $this->bootstrap([], classes: [$book::class]);

        $ecotone->sendCommandWithRouting('inheriting_book.open', new UseVoucherOnAnotherConnection('voucher-1', 'opened'));
        $ecotone->sendCommandWithRouting('inheriting_book.use', new UseVoucherOnAnotherConnection('voucher-1', 'first'));
        $ecotone->sendCommandWithRouting('inheriting_book.use', new UseVoucherOnAnotherConnection('voucher-1', 'second'));

        self::assertSame(['opened', 'seen 1', 'seen 2'], $this->notesIn($ecotone, 'second_books'));
    }

    #[DataProvider('storages')]
    public function test_a_handler_whose_parent_class_declares_a_stream_decides_where_it_appends(bool $inMemory): void
    {
        $handler = new class () extends VoucherHandlerDeclaringAStreamOnAnotherConnection {
            public array $seen = [];

            #[CommandHandler('use')]
            public function use(UseVoucherOnAnotherConnection $command, VoucherUsesOnAnotherConnection $uses): array
            {
                $this->seen[] = $uses->notes;

                return [new VoucherUsedOnAnotherConnection($command->voucherId, $command->note)];
            }
        };
        $ecotone = $this->bootstrap([$handler], $inMemory);

        $ecotone->sendCommandWithRouting('use', new UseVoucherOnAnotherConnection('voucher-1', 'first'));
        $ecotone->sendCommandWithRouting('use', new UseVoucherOnAnotherConnection('voucher-1', 'second'));

        self::assertSame([[], ['first']], $handler->seen);
        self::assertSame(['first', 'second'], $this->notesIn($ecotone, 'ecotone_event_stream'));
    }

    #[DataProvider('storages')]
    public function test_a_copy_of_an_append_condition_keeps_everything_else(bool $inMemory): void
    {
        $ecotone = $this->bootstrap([], $inMemory, classes: [VoucherBookOnAnotherConnection::class]);
        $eventStore = $ecotone->getGateway(EventStore::class);
        $condition = $eventStore->loadByCriteria(EventCriteria::aggregate(VoucherBookOnAnotherConnection::class, 'voucher-1'))->appendCondition
            ->mergeWith(AppendCondition::forAggregate('voucher_book', 'voucher-1', 7));
        $tag = $condition->expectedTagVersions()[0];
        $tagKey = $tag['name'] . "\0" . $tag['value'];

        self::assertEquals($condition, $condition->withDecidingScopes([])->withTagsBumpedOnAppend([]));
        foreach ([
            [$condition->withDecidingScopes([$tagKey => ['Uses']]), ['decidedBy' => ['Uses']]],
            [$condition->withTagsBumpedOnAppend([$tagKey]), ['bumpedOnAppend' => true]],
        ] as [$copy, $changed]) {
            self::assertSame([[...$tag, ...$changed]], $copy->expectedTagVersions());
            self::assertSame(['voucher_book', 'voucher-1', 7], [$copy->aggregateType(), $copy->aggregateId(), $copy->expectedAggregateVersion()]);
            $onDefault = $eventStore->loadByCriteria(EventCriteria::tag('voucher', 'voucher-1'))->appendCondition;
            self::assertSame(EventSourcingErrorCode::AppendConditionOfOtherConnection->value, $this->refusalOf(fn () => $copy->mergeWith($onDefault))->getCode());
        }
    }

    #[DataProvider('storages')]
    public function test_without_a_licence_criteria_of_two_connections_are_refused_like_any_other_and_a_stream_on_another_connection_is_stored(bool $inMemory): void
    {
        $book = new
        #[EventSourcingAggregate]
        #[AggregateType('unlicensed_voucher_book')]
        #[Stream('second_books')]
        class () {
            use WithAggregateVersioning;

            #[Identifier]
            private string $voucherId;

            #[Apply]
            public function used(UntaggedVoucherUsedOnAnotherConnection $event): void
            {
                $this->voucherId = $event->voucherId;
            }
        };
        $stream = $this->secondStream();
        $converters = $this->voucherConverters();
        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$stream::class, $converters::class, $book::class, VoucherCardOnDefaultConnection::class],
            containerOrAvailableServices: [$stream, $converters, ...($inMemory ? [] : $this->bothConnections())],
            extensionObjects: [...$this->streamsOnTheSecondConnection(), ...($inMemory ? [] : [$this->dbalConfiguration()])],
            enabledModules: [ModulePackageList::DBAL_PACKAGE, ModulePackageList::EVENT_SOURCING_PACKAGE],
            testConfiguration: TestConfiguration::createWithDefaults()->withDatabaseTablesSetUpOnBootstrap(! $inMemory),
        );
        $eventStore = $ecotone->getGateway(EventStore::class);
        $onSecond = EventCriteria::aggregate($book::class, 'voucher-1');

        $eventStore->appendTo('second_stream', [new UntaggedVoucherUsedOnAnotherConnection('voucher-1', 'stored')]);

        self::assertSame(['stored'], $this->notesIn($ecotone, 'second_stream'));
        foreach ([$onSecond, $onSecond->or(EventCriteria::aggregate(VoucherCardOnDefaultConnection::class, 'voucher-1'))] as $criteria) {
            self::assertSame(EventSourcingErrorCode::DynamicConsistencyBoundaryDisabled->value, $this->refusalOf(fn () => $eventStore->loadByCriteria($criteria))->getCode());
        }
    }

    public function test_a_decision_with_transactions_on_both_connections_is_stored_and_seen_by_the_next_one(): void
    {
        $handler = $this->handlerAppendingOnTheSecondConnection();
        $ecotone = $this->bootstrapWhereATaggedAppendRequiresATransaction($handler, $this->dbalConfiguration()->withDefaultConnectionReferenceNames([DbalConnectionReference::DEFAULT, 'second_connection']));

        $ecotone->getCommandBus()->sendWithRouting('use', new UseVoucherOnAnotherConnection('voucher-1', 'first'));
        $ecotone->getCommandBus()->sendWithRouting('use', new UseVoucherOnAnotherConnection('voucher-1', 'second'));

        self::assertSame([[], ['first']], $handler->seen);
    }

    private function handlerAppendingOnTheSecondConnection(): object
    {
        return new class () {
            public array $seen = [];
            public ?Closure $whileDeciding = null;

            #[CommandHandler('use')]
            #[Stream('second_stream')]
            public function use(UseVoucherOnAnotherConnection $command, VoucherUsesOnAnotherConnection $uses): array
            {
                $this->seen[] = $uses->notes;
                $this->whileDeciding?->__invoke();

                return [new VoucherUsedOnAnotherConnection($command->voucherId, $command->note)];
            }
        };
    }

    private function asynchronousHandlerAppendingOnTheSecondConnection(): object
    {
        return new class () {
            public array $seen = [];
            public ?Closure $whileDeciding = null;

            #[Asynchronous('async')]
            #[CommandHandler('use', endpointId: 'voucher.use')]
            #[Stream('second_stream')]
            public function use(UseVoucherOnAnotherConnection $command, VoucherUsesOnAnotherConnection $uses): array
            {
                $this->seen[] = $uses->notes;
                $this->whileDeciding?->__invoke();

                return [new VoucherUsedOnAnotherConnection($command->voucherId, $command->note)];
            }
        };
    }

    private function refusalOf(callable $operation): Throwable
    {
        try {
            $operation();
        } catch (Throwable $exception) {
            return $exception;
        }

        self::fail('Nothing was refused');
    }

    private function assertASaleIsRefusedOnlyWhenTheSeatChangesMeanwhile(object $handler, bool $inMemory, array $seat): void
    {
        $ecotone = $this->bootstrap([$handler], $inMemory, classes: [SeatWithSeveralIdentifiersOnDefaultConnection::class]);
        $ecotone->sendCommandWithRouting('seat.add', ['venue' => 'hall/1', 'number' => 'b,c']);
        $ecotone->sendCommandWithRouting('sell', new SellSeatWithSeveralIdentifiers('voucher-1', 'accepted', $seat));
        self::assertSame(['accepted'], $this->notesIn($ecotone, 'ecotone_event_stream'));
        $handler->whileDeciding = fn () => $ecotone->sendCommandWithRouting('seat.reserve', metadata: ['aggregate.id' => ['venue' => 'hall/1', 'number' => 'b,c']]);

        $exception = $this->refusalOf(fn () => $ecotone->sendCommandWithRouting('sell', new SellSeatWithSeveralIdentifiers('voucher-1', 'refused', $seat)));

        self::assertInstanceOf(DecisionModelConcurrencyException::class, $exception);
        self::assertSame(['accepted'], $this->notesIn($ecotone, 'ecotone_event_stream'));
    }

    private function capturedVersionsIn(InMemorySpanRecorder $recorder): array
    {
        $loads = array_filter($recorder->recordedSpans(), static fn (Span $span): bool => str_starts_with($span->name, 'Decision Models: '));

        return array_values(array_map(static fn (Span $span): string => $span->attributes['ecotone.dcb.captured_versions'], $loads));
    }

    private function notesIn(FlowTestSupport $ecotone, string $stream): array
    {
        $notes = [];
        foreach ($ecotone->getGateway(EventStore::class)->load($stream) as $event) {
            $notes[] = $event->getPayload()->note;
        }

        return $notes;
    }

    private function bootstrap(array $handlers, bool $inMemory = false, array $classes = [], bool $withModel = true, ?InMemoryDocumentStore $snapshots = null, array $extensionObjects = []): FlowTestSupport
    {
        if ($inMemory) {
            return $this->flowTestOf(handlers: $handlers, classes: $classes, connections: [], extensionObjects: $extensionObjects, setUpTables: false, withModel: $withModel, snapshots: $snapshots);
        }

        return $this->flowTestOf(
            handlers: $handlers,
            classes: $classes,
            connections: $this->bothConnections(),
            extensionObjects: [EventSourcingConfiguration::createWithDefaults(), $this->dbalConfiguration(), ...$extensionObjects],
            setUpTables: true,
            withModel: $withModel,
            snapshots: $snapshots,
        );
    }

    private function bootstrapWhereATaggedAppendRequiresATransaction(object $handler, DbalConfiguration $dbalConfiguration): ConfiguredMessagingSystem
    {
        $this->bootstrap([$handler]);
        $stream = $this->secondStream();
        $converters = $this->voucherConverters();

        return EcotoneLite::bootstrap(
            classesToResolve: [$stream::class, $handler::class, $converters::class, VoucherUsedOnAnotherConnection::class, VoucherUsesOnAnotherConnection::class],
            containerOrAvailableServices: [$stream, $handler, $converters, ...$this->bothConnections()],
            extensionObjects: [EventSourcingConfiguration::createWithDefaults(), DynamicConsistencyBoundaryConfiguration::createWithDefaults(), $dbalConfiguration, ...$this->streamsOnTheSecondConnection()],
            enabledModules: [ModulePackageList::DBAL_PACKAGE, ModulePackageList::EVENT_SOURCING_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }

    private function setUpStreamAndTagTablesOn(object $connection): void
    {
        $stream = new #[Stream('tenant_stream')] class () {
        };

        $this->flowTestOf(
            handlers: [$stream],
            classes: [],
            connections: [DbalConnectionFactory::class => $connection, 'second_connection' => $connection],
            extensionObjects: [EventSourcingConfiguration::createWithDefaults(), $this->dbalConfiguration()],
            setUpTables: true,
        );
    }

    private function secondStream(): object
    {
        return new #[Stream('second_stream')] class () {
        };
    }

    private function streamsOnTheSecondConnection(): array
    {
        return array_map(static fn (string $stream): StreamConfiguration => StreamConfiguration::create($stream)->withConnection('second_connection'), ['second_stream', 'second_books', 'second_sagas']);
    }

    private function bothConnections(): array
    {
        return [DbalConnectionFactory::class => $this->connectionForTenantA(), 'second_connection' => $this->connectionForTenantB()];
    }

    private function dbalConfiguration(): DbalConfiguration
    {
        return DbalConfiguration::createWithDefaults()->withDeduplication(false)->withDeadLetter(false);
    }

    private function flowTestOf(array $handlers, array $classes, array $connections, array $extensionObjects, bool $setUpTables, bool $withModel = true, ?InMemoryDocumentStore $snapshots = null): FlowTestSupport
    {
        $services = [...$handlers, $this->voucherConverters(), ...($snapshots !== null ? [$this->voucherUsesConverter()] : [])];
        if (! isset($connections['tenant_a_connection'])) {
            $services[] = $this->secondStream();
        }
        $boundary = DynamicConsistencyBoundaryConfiguration::createWithDefaults();

        return EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [
                ...array_map(static fn (object $service): string => $service::class, $services),
                ...$classes,
                VoucherUsedOnAnotherConnection::class,
                ...($withModel ? [VoucherUsesOnAnotherConnection::class] : []),
            ],
            containerOrAvailableServices: [...$services, ...$connections, ...($snapshots === null ? [] : ['snapshot_documents' => $snapshots])],
            extensionObjects: [
                $snapshots === null ? $boundary : $boundary->withSnapshotsFor(VoucherUsesOnAnotherConnection::class, 1, 'snapshot_documents'),
                ...(isset($connections['tenant_a_connection']) ? [] : $this->streamsOnTheSecondConnection()),
                ...$extensionObjects,
            ],
            enabledModules: [ModulePackageList::DBAL_PACKAGE, ModulePackageList::EVENT_SOURCING_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
            testConfiguration: TestConfiguration::createWithDefaults()->withDatabaseTablesSetUpOnBootstrap($setUpTables)->withDefaultInstantRetries(false),
        );
    }

    private function voucherConverters(): object
    {
        return new class () {
            #[Converter]
            public function fromEvent(VoucherUsedOnAnotherConnection $event): array
            {
                return ['voucherId' => $event->voucherId, 'note' => $event->note];
            }

            #[Converter]
            public function fromUntaggedEvent(UntaggedVoucherUsedOnAnotherConnection $event): array
            {
                return ['voucherId' => $event->voucherId, 'note' => $event->note];
            }

            #[Converter]
            public function toUntaggedEvent(array $event): UntaggedVoucherUsedOnAnotherConnection
            {
                return new UntaggedVoucherUsedOnAnotherConnection($event['voucherId'], $event['note']);
            }

            #[Converter]
            public function toEvent(array $event): VoucherUsedOnAnotherConnection
            {
                return new VoucherUsedOnAnotherConnection($event['voucherId'], $event['note']);
            }
        };
    }

    private function voucherUsesConverter(): object
    {
        return new #[MediaTypeConverter] class () implements MediaTypeAwareConverter {
            public function convert($source, Type $sourceType, MediaType $sourceMediaType, Type $targetType, MediaType $targetMediaType)
            {
                if ($targetMediaType->isCompatibleWith(MediaType::createApplicationJson())) {
                    return json_encode($source->notes, JSON_THROW_ON_ERROR);
                }

                $uses = new VoucherUsesOnAnotherConnection();
                $uses->notes = json_decode($source, true, 512, JSON_THROW_ON_ERROR);

                return $uses;
            }

            public function matches(Type $sourceType, MediaType $sourceMediaType, Type $targetType, MediaType $targetMediaType): bool
            {
                return $sourceType->getTypeHint() === VoucherUsesOnAnotherConnection::class || $targetType->getTypeHint() === VoucherUsesOnAnotherConnection::class;
            }
        };
    }
}

final readonly class UseVoucherOnAnotherConnection
{
    public function __construct(#[EventTag('voucher')] public string $voucherId, public string $note)
    {
    }
}

final readonly class VoucherRequestedOnAnotherConnection
{
    public function __construct(#[EventTag('voucher')] public string $voucherId, public string $note)
    {
    }
}

final readonly class PlainBookOpenedOnAnotherConnection
{
    public function __construct(public string $voucherId)
    {
    }
}

final readonly class VoucherUsedOnAnotherConnection
{
    public function __construct(#[EventTag('voucher')] public string $voucherId, public string $note)
    {
    }
}

#[DecisionModel]
final class VoucherUsesOnAnotherConnection
{
    public array $notes = [];

    #[Apply]
    public function used(VoucherUsedOnAnotherConnection $event): void
    {
        $this->notes[] = $event->note;
    }
}

#[DecisionModel(aggregate: VoucherBookOnAnotherConnection::class)]
final class NotesOfBookOnAnotherConnection
{
    public array $notes = [];

    #[Apply]
    public function used(VoucherUsedOnAnotherConnection $event): void
    {
        $this->notes[] = $event->note;
    }
}

#[EventSourcingAggregate]
#[AggregateType('voucher_book')]
#[Stream('second_books')]
final class VoucherBookOnAnotherConnection
{
    use WithAggregateVersioning;

    #[Identifier]
    private string $voucherId;

    #[CommandHandler('book.open')]
    public static function open(UseVoucherOnAnotherConnection $command): array
    {
        return [new VoucherUsedOnAnotherConnection($command->voucherId, $command->note)];
    }

    #[CommandHandler('book.rename')]
    public function rename(UseVoucherOnAnotherConnection $command): array
    {
        return [new VoucherUsedOnAnotherConnection($command->voucherId, $command->note)];
    }

    #[CommandHandler('book.use')]
    public function use(UseVoucherOnAnotherConnection $command, VoucherUsesOnAnotherConnection $uses): array
    {
        return [new VoucherUsedOnAnotherConnection($command->voucherId, 'seen ' . count($uses->notes))];
    }

    #[Apply]
    public function used(VoucherUsedOnAnotherConnection $event): void
    {
        $this->voucherId = $event->voucherId;
    }
}

#[EventSourcingAggregate]
#[AggregateType('plain_voucher_book')]
#[Stream('second_books')]
final class PlainVoucherBookOnAnotherConnection
{
    use WithAggregateVersioning;

    #[Identifier]
    private string $voucherId;

    #[Apply]
    public function opened(PlainBookOpenedOnAnotherConnection $event): void
    {
        $this->voucherId = $event->voucherId;
    }
}

#[EventSourcingAggregate]
#[AggregateType('plain_voucher_home_book')]
final class PlainVoucherBookOnDefaultConnection
{
    use WithAggregateVersioning;

    #[Identifier]
    private string $voucherId;

    #[Apply]
    public function opened(PlainBookOpenedOnAnotherConnection $event): void
    {
        $this->voucherId = $event->voucherId;
    }
}

#[Aggregate]
#[AggregateType('voucher_card')]
final class VoucherCardOnDefaultConnection
{
    #[Identifier]
    private string $voucherId;

    #[CommandHandler('card.open')]
    public static function open(UseVoucherOnAnotherConnection $command): self
    {
        $card = new self();
        $card->voucherId = $command->voucherId;

        return $card;
    }
}

#[Stream('second_books')]
abstract class VoucherBookDeclaringAStreamOnAnotherConnection
{
}

#[Stream('second_stream')]
abstract class VoucherHandlerDeclaringAStreamOnAnotherConnection
{
}

final readonly class UntaggedVoucherUsedOnAnotherConnection
{
    public function __construct(public string $voucherId, public string $note)
    {
    }
}

#[DecisionModel(aggregate: VoucherBookOnDefaultConnection::class)]
final class NotesOfBookOnDefaultConnection
{
    public array $notes = [];

    #[Apply]
    public function used(VoucherUsedOnAnotherConnection $event): void
    {
        $this->notes[] = $event->note;
    }
}

#[EventSourcingAggregate]
#[AggregateType('voucher_home_book')]
final class VoucherBookOnDefaultConnection
{
    use WithAggregateVersioning;

    #[Identifier]
    private string $voucherId;

    #[CommandHandler('home_book.open')]
    public static function open(UseVoucherOnAnotherConnection $command): array
    {
        return [new VoucherUsedOnAnotherConnection($command->voucherId, $command->note)];
    }

    #[Apply]
    public function used(VoucherUsedOnAnotherConnection $event): void
    {
        $this->voucherId = $event->voucherId;
    }
}

final readonly class SellSeatWithSeveralIdentifiers
{
    public function __construct(#[EventTag('voucher')] public string $voucherId, public string $note, public array $seat)
    {
    }
}

#[Aggregate]
#[AggregateType('seat')]
final class SeatWithSeveralIdentifiersOnDefaultConnection
{
    private bool $reserved = false;

    private function __construct(#[Identifier] private string $venue, #[Identifier] private string $number)
    {
    }

    #[CommandHandler('seat.add')]
    public static function add(array $command): self
    {
        return new self($command['venue'], $command['number']);
    }

    #[CommandHandler('seat.reserve')]
    public function reserve(): void
    {
        $this->reserved = true;
    }
}
