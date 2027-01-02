<?php

declare(strict_types=1);

namespace Test\Ecotone\Dbal\Integration\Recoverability;

use Closure;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\ChannelInterceptor;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Headers;
use Ecotone\Api\Attribute\PartitionDeadLetter;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\Dbal\ExtensionObject\DbalConfiguration;
use Ecotone\Api\Dbal\ExtensionObject\DbalDeadLetterBuilder;
use Ecotone\Api\Dbal\Gateway\DeadLetterGateway;
use Ecotone\Api\ExtensionObject\ErrorHandlerConfiguration;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\RetryTemplateBuilder;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Messaging\ConcurrencyException;
use Ecotone\Api\Messaging\ErrorContext;
use Ecotone\Api\Messaging\MessageBuilder;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Api\Scheduling\Duration;
use Ecotone\Test\LicenceTesting;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\AbstractLogger;
use RuntimeException;
use Stringable;
use Test\Ecotone\Dbal\DbalMessagingTestCase;
use Throwable;

/**
 * licence Apache-2.0
 * @internal
 */
final class PartitionReplayWriteTest extends DbalMessagingTestCase
{
    private object $orders;

    public function tearDown(): void
    {
        ReplayWriteConnection::$beforeWrite = null;
        ReplayWriteConnection::$missingDuring = null;
        parent::tearDown();
    }

    #[TestWith([true, 'payload'])]
    #[TestWith([true, 'header'])]
    #[TestWith([false, 'payload'])]
    #[TestWith([false, 'header'])]
    public function test_a_case_only_replacement_survives_the_outcome_of_the_previous_replay(bool $succeeds, string $change): void
    {
        $ecotone = $this->bootstrap();
        $deadLetter = $ecotone->getGateway(DeadLetterGateway::class);
        $this->orders->succeeds = $succeeds;
        $deadLetter->replay('a');
        ReplayWriteConnection::$beforeWrite = $this->replacement($ecotone, $change);
        $this->consume($ecotone);

        self::assertSame(2, $deadLetter->count());
        self::assertSame('original failure', $deadLetter->show('a')->getHeaders()->get(ErrorContext::EXCEPTION_MESSAGE));
        self::assertSame($change === 'payload' ? 'Coffee' : 'coffee', $deadLetter->show('a')->getPayload());
        self::assertSame($change === 'header' ? 'Gold' : 'gold', $deadLetter->show('a')->getHeaders()->get('tier'));
        self::assertNotContains('tea', $this->orders->attempts);
    }

    #[TestWith(['SELECT'])]
    #[TestWith(['UPDATE'])]
    #[TestWith(['DELETE'])]
    public function test_a_missing_dead_letter_table_explains_how_to_prepare_storage(string $operation): void
    {
        $ecotone = $this->bootstrap();
        $this->orders->succeeds = true;
        $ecotone->getGateway(DeadLetterGateway::class)->replay('a');
        if ($operation === 'UPDATE') {
            ReplayWriteConnection::$beforeWrite = $this->replacement($ecotone, 'header');
        }
        ReplayWriteConnection::$missingDuring = $operation;

        try {
            $ecotone->run('orders', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        } catch (Throwable $failure) {
            self::assertSame(50021, $failure->getCode());
            self::assertStringContainsString("initialize('dead_letter')", $failure->getMessage());
            self::assertStringContainsString('$ecotone->setupDatabaseTables()', $failure->getMessage());

            return;
        }
        self::fail();
    }

    #[TestWith(['DELETE'])]
    #[TestWith(['UPDATE'])]
    public function test_a_change_in_failure_details_reports_the_conflict_and_preserves_the_competing_entry(string $operation): void
    {
        $ecotone = $this->bootstrap();
        $deadLetter = $ecotone->getGateway(DeadLetterGateway::class);
        $this->orders->succeeds = true;
        $deadLetter->replay('a');
        $compete = $this->replacement($ecotone, 'failure');
        ReplayWriteConnection::$beforeWrite = $compete;
        if ($operation === 'UPDATE') {
            $update = $this->replacement($ecotone, 'header');
            ReplayWriteConnection::$beforeWrite = static function () use ($compete, $update): void {
                ReplayWriteConnection::$beforeWrite = $compete;
                $update();
            };
        }

        $caught = null;
        try {
            $ecotone->run('orders', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        } catch (Throwable $failure) {
            $caught = $failure;
        }

        self::assertSame(51025, $caught?->getCode());
        if ($operation === 'UPDATE') {
            self::assertSame(ConcurrencyException::class, $caught::class);
        }
        self::assertSame('Another replay changed dead letter `a` while its outcome was being recorded. Check ecotone:deadletter:list and verify whether the handler committed. Replaying can repeat its effects. When safe, replay the oldest remaining message of this key with ecotone:deadletter:replay <messageId>.', $caught->getMessage());
        self::assertSame(['coffee'], $this->orders->attempts);
        self::assertSame('competing failure', $deadLetter->show('a')->getHeaders()->get(ErrorContext::EXCEPTION_MESSAGE));
        self::assertSame(2, $deadLetter->count());
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_default_recovery_preserves_the_competing_failure_until_explicit_replay(bool $succeeds): void
    {
        $ecotone = $this->bootstrap();
        $deadLetter = $ecotone->getGateway(DeadLetterGateway::class);
        $this->orders->succeeds = $succeeds;
        $deadLetter->replay('a');
        ReplayWriteConnection::$beforeWrite = $this->replacement($ecotone, 'failure');
        $ecotone->run('orders', ExecutionPollingMetadata::createWithFinishWhenNoMessages(stopOnError: false)->withHandledMessageLimit(1));
        self::assertSame(array_fill(start_index: 0, count: $succeeds ? 1 : 4, value: 'coffee'), $this->orders->attempts);
        $this->consume($ecotone);

        $attempts = array_fill(start_index: 0, count: $succeeds ? 1 : 8, value: 'coffee');
        self::assertSame($attempts, $this->orders->attempts);
        self::assertSame('competing failure', $deadLetter->show('a')->getHeaders()->get(ErrorContext::EXCEPTION_MESSAGE));
        self::assertSame('tea', $deadLetter->show('b')->getPayload());
        self::assertSame(2, $deadLetter->count());

        $this->orders->succeeds = true;
        $deadLetter->replay('a');
        $this->consume($ecotone);

        self::assertSame($succeeds ? ['coffee', 'tea'] : [...$attempts, 'coffee', 'tea'], $this->orders->attempts);
        self::assertSame(0, $deadLetter->count());
    }

    public function test_a_cleanup_conflict_inside_an_open_transaction_keeps_the_ordinary_concurrency_exception(): void
    {
        $ecotone = $this->bootstrap();
        $this->orders->succeeds = true;
        $ecotone->getGateway(DeadLetterGateway::class)->replay('a');
        ReplayWriteConnection::$beforeWrite = $this->replacement($ecotone, 'failure');
        $connection = $this->orders->factory->establishConnection();
        $connection->beginTransaction();
        try {
            $ecotone->run('orders', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        } catch (ConcurrencyException $conflict) {
            self::assertSame(ConcurrencyException::class, $conflict::class);
            self::assertSame(51025, $conflict->getCode());

            return;
        } finally {
            $connection->rollBack();
        }
        self::fail();
    }

    public function test_a_handler_that_fails_during_replay_still_gets_its_delayed_retry(): void
    {
        $ecotone = $this->bootstrap(delayedRetry: true);
        $deadLetter = $ecotone->getGateway(DeadLetterGateway::class);
        $deadLetter->replay('a');
        $ecotone->run('orders', ExecutionPollingMetadata::createWithFinishWhenNoMessages(stopOnError: false)->withHandledMessageLimit(1));
        self::assertSame(array_fill(start_index: 0, count: 4, value: 'coffee'), $this->orders->attempts);

        $this->orders->succeeds = true;
        $ecotone->advanceTimeBy(Duration::seconds(1));
        $this->consume($ecotone);

        self::assertSame(['coffee', 'coffee', 'coffee', 'coffee', 'coffee', 'tea'], $this->orders->attempts);
        self::assertSame(0, $deadLetter->count());
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_a_cleanup_conflict_is_logged_without_delivering_a_committed_order_again(bool $deduplicate): void
    {
        $logger = new class () extends AbstractLogger {
            public array $errors = [];

            public function log($level, Stringable|string $message, array $context = []): void
            {
                if ($level === 'error' && isset($context['exception'])) {
                    $this->errors[] = $context['exception']->getCode();
                }
            }
        };
        $ecotone = $this->bootstrap(deduplicate: $deduplicate, delayedRetry: true, services: ['logger' => $logger]);
        $deadLetter = $ecotone->getGateway(DeadLetterGateway::class);
        $reader = $this->getConnection();
        $reader->executeStatement('CREATE TABLE replay_orders (item VARCHAR(32) NOT NULL)');
        try {
            $this->orders->succeeds = true;
            $this->orders->onSuccess = static function (Connection $connection, string $item): void {
                self::assertTrue($connection->isTransactionActive());
                $connection->insert('replay_orders', ['item' => $item]);
            };
            $deadLetter->replay('a');
            ReplayWriteConnection::$beforeWrite = $this->replacement($ecotone, 'failure');
            $ecotone->run('orders', ExecutionPollingMetadata::createWithFinishWhenNoMessages(stopOnError: false)->withHandledMessageLimit(1));
            self::assertSame(['coffee'], $reader->fetchFirstColumn('SELECT item FROM replay_orders'));

            $ecotone->advanceTimeBy(Duration::seconds(1));
            $this->consume($ecotone);

            self::assertSame(['coffee'], $reader->fetchFirstColumn('SELECT item FROM replay_orders'));
            self::assertSame(['coffee'], $this->orders->attempts);
            self::assertContains(51025, $logger->errors);
            self::assertSame(2, $deadLetter->count());
            self::assertSame('competing failure', $deadLetter->show('a')->getHeaders()->get(ErrorContext::EXCEPTION_MESSAGE));
            self::assertSame('tea', $deadLetter->show('b')->getPayload());
        } finally {
            $reader->executeStatement('DROP TABLE replay_orders');
        }
    }

    public function test_manual_replay_can_repeat_a_committed_handler_without_deduplication(): void
    {
        $ecotone = $this->bootstrap(deduplicate: false);
        $deadLetter = $ecotone->getGateway(DeadLetterGateway::class);
        $this->orders->succeeds = true;
        $deadLetter->replay('a');
        ReplayWriteConnection::$beforeWrite = $this->replacement($ecotone, 'failure');
        $this->consume($ecotone);

        self::assertSame(['coffee'], $this->orders->attempts);
        self::assertSame('competing failure', $deadLetter->show('a')->getHeaders()->get(ErrorContext::EXCEPTION_MESSAGE));
        self::assertSame(2, $deadLetter->count());

        $deadLetter->replay('a');
        $this->consume($ecotone);

        self::assertSame(['coffee', 'coffee', 'tea'], $this->orders->attempts);
        self::assertSame(0, $deadLetter->count());
    }

    private function replacement(FlowTestSupport $ecotone, string $change): Closure
    {
        $deadLetter = $ecotone->getGateway(DeadLetterGateway::class);
        $stored = $deadLetter->show('a');
        $builder = $ecotone->getServiceFromContainer(MessageBuilder::class);
        $headers = $this->orders->sent + $stored->getHeaders()->headers();
        $headers[MessageHeaders::DEAD_LETTER_PARTITION_EXPECTED_ENTRY] = $this->orders->expectedEntry;
        return static function () use ($deadLetter, $stored, $builder, $change, $headers): void {
            $replacement = $builder->withPayload($stored->getPayload())->setMultipleHeaders($headers)
                ->removeHeaders([MessageHeaders::DEAD_LETTER_PARTITION_KEY, MessageHeaders::DEAD_LETTER_PARTITION_POSITION, MessageHeaders::DEAD_LETTER_PARTITION_TRACKING_NAME])
                ->setHeader(MessageHeaders::DEAD_LETTER_PARTITION_RELEASE, '1')
                ->setHeader(MessageHeaders::DEAD_LETTER_PARTITION_RELEASED_ID, 'a');
            match ($change) {
                'payload' => $replacement->setPayload('Coffee'),
                'header' => $replacement->setHeader('tier', 'Gold'),
                'failure' => $replacement->setHeader(ErrorContext::EXCEPTION_MESSAGE, 'competing failure'),
            };
            $deadLetter->store($replacement->build());
        };
    }

    private function consume(FlowTestSupport $ecotone): void
    {
        $ecotone->run('orders', ExecutionPollingMetadata::createWithFinishWhenNoMessages(stopOnError: false));
    }

    private function bootstrap(bool $deduplicate = DbalConfiguration::DEFAULT_DEDUPLICATION_ENABLED, bool $delayedRetry = false, array $services = []): FlowTestSupport
    {
        $factory = new DbalConnectionFactory([
            'dsn' => self::databaseDsn(),
            'connection' => ['wrapperClass' => ReplayWriteConnection::class],
        ]);
        $this->orders = new class ($factory) {
            public ?Closure $onSuccess = null;

            public function __construct(public readonly DbalConnectionFactory $factory)
            {
            }

            public bool $succeeds = false;
            public array $attempts = [];
            public array $sent = [];
            public string $expectedEntry;

            #[ChannelInterceptor('orders')]
            public function capture(#[Headers] array $headers): void
            {
                if (isset($headers[MessageHeaders::DEAD_LETTER_PARTITION_EXPECTED_ENTRY])) {
                    $this->expectedEntry = $headers[MessageHeaders::DEAD_LETTER_PARTITION_EXPECTED_ENTRY];
                }
                if ($this->sent === []) {
                    $this->sent = $headers;
                }
            }

            #[PartitionDeadLetter(partitionHeaderName: 'key', trackingName: 'orders')]
            #[Asynchronous('orders')]
            #[CommandHandler('place', endpointId: 'orders.place')]
            public function place(string $item): void
            {
                $this->attempts[] = $item;
                if (! $this->succeeds) {
                    throw new RuntimeException('original failure');
                }
                if ($this->onSuccess) {
                    ($this->onSuccess)($this->factory->establishConnection(), $item);
                }
            }
        };
        $ecotone = $this->bootstrapFlowTesting(
            classesToResolve: [$this->orders::class],
            containerOrAvailableServices: [$this->orders, ...$services, DbalConnectionFactory::class => $factory],
            initialTime: new DateTimeImmutable('2026-01-01 12:00:00 UTC'),
            extensionObjects: [
                ServiceConfiguration::createWithDefaults()->withDefaultErrorChannel($delayedRetry ? 'retried' : DbalDeadLetterBuilder::STORE_CHANNEL),
                ...($delayedRetry ? [ErrorHandlerConfiguration::createWithDeadLetterChannel(errorChannelName: 'retried', delayedRetryTemplate: RetryTemplateBuilder::fixedBackOff(1)->maxRetries(1), deadLetterChannel: DbalDeadLetterBuilder::STORE_CHANNEL)] : []),
                DbalConfiguration::createWithDefaults()->withDeadLetter(true)->withDeduplication($deduplicate),
            ],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        )->setupDatabaseTables();

        $ecotone->sendCommandWithRouting(routingKey: 'place', command: 'coffee', metadata: ['key' => 'order', 'id' => 'a', 'tier' => 'gold']);
        if ($delayedRetry) {
            $this->consume($ecotone);
            $ecotone->advanceTimeBy(Duration::seconds(1));
            $this->consume($ecotone);
        }
        $ecotone->sendCommandWithRouting(routingKey: 'place', command: 'tea', metadata: ['key' => 'order', 'id' => 'b']);
        $this->consume($ecotone);
        $this->orders->attempts = [];

        return $ecotone;
    }
}

final class ReplayWriteConnection extends Connection
{
    public static ?Closure $beforeWrite = null;
    public static ?string $missingDuring = null;

    public function fetchAssociative(string $query, array $params = [], array $types = []): array|false
    {
        return parent::fetchAssociative(query: $this->withoutTable($query), params: $params, types: $types);
    }

    private function withoutTable(string $sql): string
    {
        if (self::$missingDuring !== null && str_starts_with($sql, self::$missingDuring) && str_contains($sql, 'partition_position')) {
            return str_replace(search: 'ecotone_error_messages', replace: 'missing_replay_table', subject: $sql);
        }

        return $sql;
    }

    public function executeStatement(string $sql, array $params = [], array $types = []): int|string
    {
        if (self::$beforeWrite && preg_match('/^\s*(UPDATE|DELETE)\b.*\bpartition_position\b/is', $sql)) {
            $beforeWrite = self::$beforeWrite;
            self::$beforeWrite = null;
            $beforeWrite();
        }

        return parent::executeStatement(sql: $this->withoutTable($sql), params: $params, types: $types);
    }
}
