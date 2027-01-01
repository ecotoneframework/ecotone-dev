<?php

declare(strict_types=1);

namespace Test\Ecotone\Dbal\Integration\Recoverability;

use Closure;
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
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Messaging\ErrorContext;
use Ecotone\Api\Messaging\MessageBuilder;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Test\LicenceTesting;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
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

    public static function writes(): iterable
    {
        yield 'successful handler' => [true];
        yield 'failed handler' => [false];
    }

    public static function replacements(): iterable
    {
        foreach (self::writes() as $name => [$succeeds]) {
            yield "{$name}, changed payload" => [$succeeds, 'payload'];
            yield "{$name}, changed header" => [$succeeds, 'header'];
        }
    }

    #[DataProvider('replacements')]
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

    public static function guardedStatements(): iterable
    {
        yield 'reading the held entry' => ['SELECT'];
        yield 'updating its failure' => ['UPDATE'];
        yield 'completing it' => ['DELETE'];
    }

    #[DataProvider('guardedStatements')]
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
        self::fail('Expected missing dead letter storage to stop the replay.');
    }

    public static function conflictingWrites(): iterable
    {
        yield 'completion' => ['DELETE'];
        yield 'failure recording' => ['UPDATE'];
    }

    #[DataProvider('conflictingWrites')]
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
        self::assertSame('Another replay changed dead letter `a` while its outcome was being recorded. Check ecotone:deadletter:list and verify whether the handler committed. Replaying can repeat its effects. When safe, replay the oldest remaining message of this key with ecotone:deadletter:replay <messageId>.', $caught->getMessage());
        self::assertSame(['coffee'], $this->orders->attempts);
        self::assertSame('competing failure', $deadLetter->show('a')->getHeaders()->get(ErrorContext::EXCEPTION_MESSAGE));
        self::assertSame(2, $deadLetter->count());
    }

    #[DataProvider('writes')]
    public function test_default_recovery_preserves_the_competing_failure_until_explicit_replay(bool $succeeds): void
    {
        $ecotone = $this->bootstrap();
        $deadLetter = $ecotone->getGateway(DeadLetterGateway::class);
        $this->orders->succeeds = $succeeds;
        $deadLetter->replay('a');
        ReplayWriteConnection::$beforeWrite = $this->replacement($ecotone, 'failure');
        $ecotone->run('orders', ExecutionPollingMetadata::createWithFinishWhenNoMessages(stopOnError: false)->withHandledMessageLimit(1));
        self::assertSame(array_fill(0, $succeeds ? 1 : 4, 'coffee'), $this->orders->attempts);
        $this->consume($ecotone);

        $attempts = array_fill(0, $succeeds ? 1 : 8, 'coffee');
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

    private function bootstrap(bool $deduplicate = DbalConfiguration::DEFAULT_DEDUPLICATION_ENABLED): FlowTestSupport
    {
        $this->orders = new class () {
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
            }
        };
        $ecotone = $this->bootstrapFlowTesting(
            classesToResolve: [$this->orders::class],
            containerOrAvailableServices: [$this->orders, DbalConnectionFactory::class => new DbalConnectionFactory([
                'dsn' => self::databaseDsn(),
                'connection' => ['wrapperClass' => ReplayWriteConnection::class],
            ])],
            extensionObjects: [
                ServiceConfiguration::createWithDefaults()->withDefaultErrorChannel(DbalDeadLetterBuilder::STORE_CHANNEL),
                DbalConfiguration::createWithDefaults()->withDeadLetter(true)->withDeduplication($deduplicate),
            ],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        )->setupDatabaseTables();

        $ecotone->sendCommandWithRouting(routingKey: 'place', command: 'coffee', metadata: ['key' => 'order', 'id' => 'a', 'tier' => 'gold']);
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
            return str_replace('ecotone_error_messages', 'missing_replay_table', $sql);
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
