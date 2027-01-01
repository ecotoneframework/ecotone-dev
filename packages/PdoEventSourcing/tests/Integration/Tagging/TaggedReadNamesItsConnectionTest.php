<?php

declare(strict_types=1);

namespace Test\Ecotone\EventSourcing\Integration\Tagging;

use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Converter;
use Ecotone\Api\Attribute\DecisionBoundary;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\EventTag;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\Dbal\ExtensionObject\DbalConfiguration;
use Ecotone\Api\ErrorCode\EventSourcingErrorCode;
use Ecotone\Api\EventSourcing\DecisionModelConcurrencyException;
use Ecotone\Api\EventSourcing\DynamicConsistencyBoundaryConfiguration;
use Ecotone\Api\EventSourcing\EventCriteria;
use Ecotone\Api\EventSourcing\EventStore;
use Ecotone\Api\EventSourcing\Stream;
use Ecotone\Api\EventSourcing\StreamConfiguration;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\ExtensionObject\TestConfiguration;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Projecting\FromTaggedStream;
use Ecotone\Api\Projecting\Partitioned;
use Ecotone\Api\Projecting\Projection;
use Ecotone\Api\Projecting\ProjectionBackfill;
use Ecotone\Messaging\MessagingException;
use Ecotone\Test\LicenceTesting;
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
final class TaggedReadNamesItsConnectionTest extends EventSourcingMessagingTestCase
{
    public static function storages(): iterable
    {
        yield 'database' => [false];
        yield 'in memory' => [true];
    }

    #[DataProvider('storages')]
    public function test_a_projection_reads_a_tag_on_the_connection_it_names(bool $inMemory): void
    {
        $onDefault = $this->projectionOnTheConnectionOfTheDefaultStream();
        $onSecond = $this->projectionOnTheSecondConnection();
        $ecotone = $this->bootstrap([$onDefault, $onSecond], $inMemory);

        $this->useOnBothConnections($ecotone);
        $ecotone->triggerProjection('customers')->triggerProjection('second_customers');

        self::assertSame(['first on default', 'other on default'], $onDefault->notes);
        self::assertSame(['first on second'], $onSecond->notes);
    }

    #[DataProvider('storages')]
    public function test_a_rebuild_finds_the_values_of_the_tag_on_the_connection_the_projection_names(bool $inMemory): void
    {
        $projection = $this->projectionOnTheSecondConnection();
        $ecotone = $this->bootstrap([$projection], $inMemory);
        $this->useOnBothConnections($ecotone);
        $projection->notes = [];

        $ecotone->runConsoleCommand('ecotone:projection:rebuild', ['name' => 'second_customers']);

        self::assertSame(['first on second'], $projection->notes);
    }

    #[DataProvider('storages')]
    public function test_a_queued_backfill_reads_on_the_connection_the_projection_names(bool $inMemory): void
    {
        $projection = new #[Projection('second_customers'), Partitioned, FromTaggedStream('customer', connection: 'second_connection'), ProjectionBackfill(asyncChannelName: 'backfill')] class () {
            public array $notes = [];

            #[EventHandler]
            public function whenCalled(CustomerCalledForTaggedReadTest $event): void
            {
                $this->notes[] = $event->note;
            }
        };
        $this->useOnBothConnections($this->bootstrap([], $inMemory));
        $ecotone = $this->bootstrap([$projection], $inMemory, [SimpleMessageChannelBuilder::createQueueChannel('backfill')]);
        if ($inMemory) {
            $this->useOnBothConnections($ecotone);
            $projection->notes = [];
            $ecotone->deleteProjection('second_customers')->initializeProjection('second_customers');
        }

        $ecotone->runConsoleCommand('ecotone:projection:backfill', ['name' => 'second_customers']);
        $ecotone->run('backfill', ExecutionPollingMetadata::createWithTestingSetup());

        self::assertSame(['first on second'], $projection->notes);
    }

    #[DataProvider('storages')]
    public function test_criteria_read_on_the_connection_they_name_and_guard_an_append_there(bool $inMemory): void
    {
        $ecotone = $this->bootstrap([], $inMemory);
        $eventStore = $ecotone->getGateway(EventStore::class);
        $this->useOnBothConnections($ecotone);
        $criteria = EventCriteria::tag('customer', 'c-1');

        self::assertSame(['first on default'], $this->notesOf($eventStore, $criteria));
        self::assertSame(['first on second'], $this->notesOf($eventStore, $criteria->onConnection('second_connection')));

        $condition = $eventStore->loadByCriteria($criteria->onConnection('second_connection'))->appendCondition;
        $eventStore->appendTo('ecotone_event_stream', [new CustomerCalledForTaggedReadTest('c-1', 'again on default')]);
        $eventStore->appendTo('second_stream', [new CustomerCalledForTaggedReadTest('c-1', 'guarded on second')], $condition);
        self::assertSame(['first on second', 'guarded on second'], $this->notesOf($eventStore, $criteria->onConnection('second_connection')));

        $this->expectException(DecisionModelConcurrencyException::class);

        $eventStore->appendTo('second_stream', [new CustomerCalledForTaggedReadTest('c-1', 'stale')], $condition);
    }

    #[DataProvider('storages')]
    public function test_combined_criteria_keep_the_connection_each_of_them_names(bool $inMemory): void
    {
        $ecotone = $this->bootstrap([], $inMemory);
        $eventStore = $ecotone->getGateway(EventStore::class);
        $this->useOnBothConnections($ecotone);
        $first = EventCriteria::tag('customer', 'c-1');
        $other = EventCriteria::tag('customer', 'c-2');

        self::assertSame(['first on default'], $this->notesOf($eventStore, $first->onConnection(DbalConnectionFactory::class)));
        self::assertSame(['first on second'], $this->notesOf($eventStore, $first->or($other)->onConnection('second_connection')));
        self::assertSame(['first on second'], $this->notesOf($eventStore, $first->onConnection('second_connection')->or($other->onConnection('second_connection'))));
        $exception = $this->refusalOf(fn () => $eventStore->loadByCriteria($first->or($other->onConnection('second_connection'))));

        self::assertSame(EventSourcingErrorCode::EventCriteriaOverSeveralConnections->value, $exception->getCode());
        self::assertStringContainsString("The criteria given to EventStore::loadByCriteria() reach over more than one connection: tag 'customer' is read on connection '" . DbalConnectionFactory::class . "' (the event store's connection), tag 'customer' is read on connection 'second_connection'. ", $exception->getMessage());
        self::assertStringContainsString('guard an append of its own with each condition, or name one and the same connection with EventCriteria::onConnection(). ', $exception->getMessage());
    }

    #[DataProvider('storages')]
    public function test_a_projection_reading_a_tag_on_a_connection_without_a_stream_is_refused_at_start(bool $inMemory): void
    {
        $projection = new #[Projection('customers'), Partitioned, FromTaggedStream('customer', connection: 'third_connection')] class () {
            #[EventHandler]
            public function whenCalled(CustomerCalledForTaggedReadTest $event): void
            {
            }
        };

        $exception = $this->refusalOf(fn () => $this->bootstrap([$projection], $inMemory));

        self::assertSame(EventSourcingErrorCode::TaggedReadOfUnknownConnection->value, $exception->getCode());
        self::assertSame(
            "Projection 'customers' reads the tag 'customer' on connection 'third_connection', with #[FromTaggedStream('customer', connection: 'third_connection')], but no stream is on that connection, so no event there carries the tag. "
            . "Streams are on: '" . DbalConnectionFactory::class . "', 'second_connection'. Name one of these, or leave connection out to read on '" . DbalConnectionFactory::class . "', where the default stream is. "
            . "If a stream is on 'third_connection', configure it: StreamConfiguration::create('<stream>')->withConnection('third_connection').",
            $exception->getMessage(),
        );
    }

    #[DataProvider('storages')]
    public function test_criteria_naming_a_connection_without_a_stream_are_refused(bool $inMemory): void
    {
        $handler = new class () {
            #[DecisionBoundary]
            public static function boundary(CallCustomerForTaggedReadTest $command): EventCriteria
            {
                return EventCriteria::tag('customer', $command->customerId)->onConnection('third_connection');
            }

            #[CommandHandler('call')]
            public function call(CallCustomerForTaggedReadTest $command): array
            {
                return [];
            }
        };
        $ecotone = $this->bootstrap([$handler], $inMemory);

        $atLoad = $this->refusalOf(fn () => $ecotone->getGateway(EventStore::class)->loadByCriteria(EventCriteria::tag('customer', 'c-1')->onConnection('third_connection')));
        $atDecision = $this->refusalOf(fn () => $ecotone->sendCommandWithRouting('call', new CallCustomerForTaggedReadTest('c-1')));

        $rest = " on connection 'third_connection', with EventCriteria::onConnection('third_connection'), but no stream is on that connection, so no event there carries the tag. "
            . "Streams are on: '" . DbalConnectionFactory::class . "', 'second_connection'. Name one of these, or leave onConnection() out to read on '" . DbalConnectionFactory::class . "', where %s is. "
            . "If a stream is on 'third_connection', configure it: StreamConfiguration::create('<stream>')->withConnection('third_connection').";
        self::assertSame(EventSourcingErrorCode::TaggedReadOfUnknownConnection->value, $atLoad->getCode());
        self::assertSame('The criteria given to EventStore::loadByCriteria() read' . sprintf($rest, 'the default stream'), $atLoad->getMessage());
        self::assertSame('The criteria ' . $handler::class . '::call decides on read' . sprintf($rest, 'the stream it appends to'), $atDecision->getMessage());
    }

    #[DataProvider('storages')]
    public function test_a_decision_boundary_may_name_the_connection_its_handler_appends_to_and_no_other(bool $inMemory): void
    {
        $handler = new class () {
            #[DecisionBoundary]
            public static function boundary(CallCustomerForTaggedReadTest $command): EventCriteria
            {
                return EventCriteria::tag('customer', $command->customerId)->onConnection($command->connection);
            }

            #[CommandHandler('call')]
            #[Stream('second_stream')]
            public function call(CallCustomerForTaggedReadTest $command): array
            {
                return [new CustomerCalledForTaggedReadTest($command->customerId, 'called')];
            }
        };
        $ecotone = $this->bootstrap([$handler], $inMemory);

        $ecotone->sendCommandWithRouting('call', new CallCustomerForTaggedReadTest('c-1', 'second_connection'));
        $exception = $this->refusalOf(fn () => $ecotone->sendCommandWithRouting('call', new CallCustomerForTaggedReadTest('c-1', DbalConnectionFactory::class)));

        self::assertSame(EventSourcingErrorCode::EventCriteriaOverSeveralConnections->value, $exception->getCode());
        self::assertSame(['called'], $this->notesOf($ecotone->getGateway(EventStore::class), EventCriteria::tag('customer', 'c-1')->onConnection('second_connection')));
    }

    public function test_the_set_up_command_names_each_projection_that_reads_a_tag_without_naming_a_connection(): void
    {
        $ecotone = $this->bootstrap([$this->projectionOnTheConnectionOfTheDefaultStream(), $this->projectionOnTheSecondConnection()], false);

        $ecotone->runConsoleCommand('ecotone:migration:database:setup', []);

        $output = implode("\n", $ecotone->getInMemoryConsoleWriter()->getWarningLines());
        self::assertStringContainsString(
            "Projection 'customers' reads the tag 'customer' on connection '" . DbalConnectionFactory::class . "', where the default stream is, but streams are also on 'second_connection', and it does not see events with the tag there. "
            . "If it is to read those instead, use #[FromTaggedStream('customer', connection: 'second_connection')]. If not, #[FromTaggedStream('customer', connection: '" . DbalConnectionFactory::class . "')] ends this line.",
            $output,
        );
        self::assertStringNotContainsString('second_customers', $output);
    }

    private function useOnBothConnections(FlowTestSupport $ecotone): void
    {
        $eventStore = $ecotone->getGateway(EventStore::class);
        $eventStore->appendTo('ecotone_event_stream', [new CustomerCalledForTaggedReadTest('c-1', 'first on default'), new CustomerCalledForTaggedReadTest('c-2', 'other on default')]);
        $eventStore->appendTo('second_stream', [new CustomerCalledForTaggedReadTest('c-1', 'first on second')]);
    }

    private function notesOf(EventStore $eventStore, EventCriteria $criteria): array
    {
        return array_map(static fn ($event): string => $event->getPayload()->note, $eventStore->loadByCriteria($criteria)->events);
    }

    private function projectionOnTheConnectionOfTheDefaultStream(): object
    {
        return new #[Projection('customers'), Partitioned, FromTaggedStream('customer')] class () {
            public array $notes = [];

            #[EventHandler]
            public function whenCalled(CustomerCalledForTaggedReadTest $event): void
            {
                $this->notes[] = $event->note;
            }
        };
    }

    private function projectionOnTheSecondConnection(): object
    {
        return new #[Projection('second_customers'), Partitioned, FromTaggedStream('customer', connection: 'second_connection')] class () {
            public array $notes = [];

            #[EventHandler]
            public function whenCalled(CustomerCalledForTaggedReadTest $event): void
            {
                $this->notes[] = $event->note;
            }
        };
    }

    private function refusalOf(callable $operation): MessagingException
    {
        try {
            $operation();
        } catch (MessagingException $exception) {
            return $exception;
        }

        self::fail('A read on another connection was accepted');
    }

    private function bootstrap(array $services, bool $inMemory, array $extensionObjects = []): FlowTestSupport
    {
        $services[] = new class () {
            #[Converter]
            public function from(CustomerCalledForTaggedReadTest $event): array
            {
                return ['customerId' => $event->customerId, 'note' => $event->note];
            }

            #[Converter]
            public function to(array $event): CustomerCalledForTaggedReadTest
            {
                return new CustomerCalledForTaggedReadTest($event['customerId'], $event['note']);
            }
        };

        return EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [CustomerCalledForTaggedReadTest::class, ...array_map(get_class(...), $services)],
            containerOrAvailableServices: [...$services, ...($inMemory ? [] : [DbalConnectionFactory::class => $this->connectionForTenantA(), 'second_connection' => $this->connectionForTenantB()])],
            extensionObjects: [
                StreamConfiguration::create('second_stream')->withConnection('second_connection'),
                DynamicConsistencyBoundaryConfiguration::createWithDefaults(),
                DbalConfiguration::createWithDefaults()->withDeduplication(false)->withDeadLetter(false),
                ...$extensionObjects,
            ],
            enabledModules: [ModulePackageList::DBAL_PACKAGE, ModulePackageList::EVENT_SOURCING_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
            testConfiguration: TestConfiguration::createWithDefaults()->withDefaultInstantRetries(false),
        );
    }
}

/**
 * licence Apache-2.0
 * @internal
 */
final readonly class CustomerCalledForTaggedReadTest
{
    public function __construct(#[EventTag('customer')] public string $customerId, public string $note)
    {
    }
}

/**
 * licence Apache-2.0
 * @internal
 */
final readonly class CallCustomerForTaggedReadTest
{
    public function __construct(public string $customerId, public string $connection = '')
    {
    }
}
