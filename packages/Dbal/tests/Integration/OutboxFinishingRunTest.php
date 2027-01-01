<?php

declare(strict_types=1);

namespace Test\Ecotone\Dbal\Integration;

use Closure;
use DateTimeImmutable;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\ChannelInterceptor;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Payload;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\Dbal\ExtensionObject\DbalBackedMessageChannelBuilder;
use Ecotone\Api\Dbal\ExtensionObject\OutboxForwardingMessageChannel;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Messaging\Config\ConfigurationException;
use Ecotone\Test\LicenceTesting;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Test\Ecotone\Dbal\DbalMessagingTestCase;

/**
 * licence Apache-2.0
 * @internal
 */
final class OutboxFinishingRunTest extends DbalMessagingTestCase
{
    public static function batchSizes(): iterable
    {
        yield 'one message a batch' => [1];
        yield 'two messages a batch' => [2];
        yield 'all messages in one batch' => [3];
    }

    #[DataProvider('batchSizes')]
    public function test_a_run_that_finishes_without_messages_forwards_every_waiting_one(int $batchSize): void
    {
        $ecotone = $this->bootstrap($batchSize);
        $this->send($ecotone, ['valid-1', 'valid-2', 'valid-3']);

        $this->assertSame(['valid-1', 'valid-2', 'valid-3'], $this->handledAfterForwarding($ecotone));
    }

    public function test_a_run_on_a_schedule_that_finishes_without_messages_forwards_every_waiting_one(): void
    {
        $ecotone = $this->bootstrap(1);
        $this->send($ecotone, ['valid-1', 'valid-2', 'valid-3']);

        $ecotone->run('outbox', ExecutionPollingMetadata::createWithFinishWhenNoMessages()->withCron('* * * * *'));

        $this->assertSame(['valid-1', 'valid-2', 'valid-3'], $this->handled($ecotone));
    }

    public function test_a_finishing_run_keeps_its_handled_message_limit(): void
    {
        $ecotone = $this->bootstrap(1);
        $this->send($ecotone, ['valid-1', 'valid-2', 'valid-3']);

        $ecotone->run('outbox', ExecutionPollingMetadata::createWithDefaults()->withHandledMessageLimit(2)->withFinishWhenNoMessages(true));

        $this->assertSame(['valid-1', 'valid-2'], $this->handled($ecotone));
    }

    public function test_a_batch_released_after_a_failed_send_ends_a_finishing_run(): void
    {
        $sends = 0;
        $ecotone = $this->bootstrap(1, whileSending: function () use (&$sends): void {
            if (++$sends < 3) {
                throw new RuntimeException('the target channel refused the message');
            }
        });
        $this->send($ecotone, ['valid-1', 'valid-2']);

        $this->assertSame([], $this->handledAfterForwarding($ecotone));
        $this->assertSame(1, $sends);
        $this->assertSame([], $this->handledAfterForwarding($ecotone));
        $this->assertSame(2, $sends);
        $this->assertSame(['valid-1', 'valid-2'], $this->handledAfterForwarding($ecotone));
    }

    public function test_a_message_that_always_fails_is_tried_again_with_every_batch_that_forwards_another_one_and_the_run_ends(): void
    {
        $failedSends = 0;
        $ecotone = $this->bootstrap(2, whileSending: function (string $order) use (&$failedSends): void {
            if ($order === 'refused') {
                $failedSends++;
                throw new RuntimeException('the target channel refused the message');
            }
        });
        $this->send($ecotone, ['refused', 'valid-1', 'valid-2', 'valid-3']);

        $this->assertSame(['valid-1', 'valid-2', 'valid-3'], $this->handledAfterForwarding($ecotone));
        $this->assertSame(4, $failedSends);
    }

    public function test_a_batch_of_messages_without_a_target_ends_a_finishing_run(): void
    {
        $ecotone = $this->bootstrap(1, storedWithoutTarget: ['unreadable']);
        $this->send($ecotone, ['unreadable', 'valid-1']);

        $this->assertSame([], $this->handledAfterForwarding($ecotone));
    }

    public function test_a_finishing_run_over_several_outboxes_ends_once_all_of_them_are_empty(): void
    {
        $ecotone = $this->bootstrap(1);
        $this->send($ecotone, ['valid-1']);
        foreach (['invoice-1', 'invoice-2', 'invoice-3'] as $invoice) {
            $ecotone->sendCommandWithRouting('invoice.issue', $invoice);
        }

        $this->assertSame(['valid-1', 'invoice-1', 'invoice-2', 'invoice-3'], $this->handledAfterForwarding($ecotone));
    }

    public function test_an_outbox_is_refused_on_several_coroutines(): void
    {
        $ecotone = $this->bootstrap(1);

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('Consumer `outbox` is set to consume on 2 coroutines, but it forwards the messages stored in the outbox to their target channel in batches');

        $ecotone->run('outbox', ExecutionPollingMetadata::createWithFinishWhenNoMessages()->withCoroutines(2));
    }

    public static function statementsOfAForwarder(): iterable
    {
        foreach (range(1, 14) as $statement) {
            yield "before statement {$statement}" => [$statement];
        }
    }

    #[DataProvider('statementsOfAForwarder')]
    public function test_two_finishing_runs_at_once_forward_every_message_once_and_leave_none_behind(int $statementAnotherForwarderRunsBefore): void
    {
        $this->skipWhenTwoConnectionsCannotWriteAtOnce();
        $another = $this->bootstrap(2, waitForLocksInSeconds: 1);
        $this->send($another, ['valid-1', 'valid-2', 'valid-3', 'valid-4', 'valid-5']);
        $ecotone = $this->bootstrap(2, beforeStatement: function (int $statement) use ($another, $statementAnotherForwarderRunsBefore): void {
            if ($statement === $statementAnotherForwarderRunsBefore) {
                $this->forwardOneBatchUnlessItHasToWaitForLocks($another);
            }
        });

        $handled = [...$this->handledAfterForwarding($ecotone), ...$this->handled($another)];

        sort($handled);
        $this->assertSame(['valid-1', 'valid-2', 'valid-3', 'valid-4', 'valid-5'], $handled);
    }

    public function test_a_finishing_run_pauses_before_it_asks_again_for_messages_another_forwarder_took(): void
    {
        if (! str_starts_with(self::databaseDsn(), 'mysql')) {
            $this->markTestSkipped('Only on MySQL and MariaDB two connections can write at once and a forwarder finds messages another one is taking');
        }
        $waitedUntil = [];
        foreach (range(1, 14) as $statementAnotherForwarderRunsBefore) {
            $another = $this->bootstrap(1, waitForLocksInSeconds: 1);
            $this->send($another, ['valid-1']);
            $ecotone = $this->bootstrap(1, beforeStatement: function (int $statement) use ($another, $statementAnotherForwarderRunsBefore): void {
                if ($statement === $statementAnotherForwarderRunsBefore) {
                    $this->forwardOneBatchUnlessItHasToWaitForLocks($another);
                }
            });
            $ecotone->whenWaiting(function (DateTimeImmutable $now) use (&$waitedUntil): void {
                $waitedUntil[] = $now->format('H:i:s.v');
            });

            $ecotone->run('outbox', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        }

        $this->assertSame(['12:00:00.100'], $waitedUntil);
    }

    private function forwardOneBatchUnlessItHasToWaitForLocks(FlowTestSupport $ecotone): void
    {
        try {
            $ecotone->run('outbox', ExecutionPollingMetadata::createWithDefaults()->withExecutionAmountLimit(1));
        } catch (LockWaitTimeoutException $exception) {
            if (str_starts_with(self::databaseDsn(), 'pgsql')) {
                throw $exception;
            }
        }
    }

    private function send(FlowTestSupport $ecotone, array $orders): void
    {
        foreach ($orders as $order) {
            $ecotone->sendCommandWithRouting('order.place', $order);
        }
    }

    private function handledAfterForwarding(FlowTestSupport $ecotone): array
    {
        $ecotone->run('outbox', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        return $this->handled($ecotone);
    }

    private function handled(FlowTestSupport $ecotone): array
    {
        $ecotone->run('processing', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        return $ecotone->sendQueryWithRouting('order.placed');
    }

    private function bootstrap(int $batchSize, ?Closure $beforeStatement = null, ?Closure $whileSending = null, ?int $waitForLocksInSeconds = null, array $storedWithoutTarget = []): FlowTestSupport
    {
        $orders = new class ($whileSending, $storedWithoutTarget) {
            private array $placed = [];

            public function __construct(private ?Closure $whileSending, private array $storedWithoutTarget)
            {
            }

            #[ChannelInterceptor('processing')]
            public function sending(#[Payload] string $order): void
            {
                if ($this->whileSending !== null) {
                    ($this->whileSending)($order);
                }
            }

            #[ChannelInterceptor('outbox', changeHeaders: true)]
            public function storing(#[Payload] string $order): array
            {
                return in_array($order, $this->storedWithoutTarget, true) ? [MessageHeaders::ROUTING_SLIP => null] : [];
            }

            #[Asynchronous('invoices')]
            #[CommandHandler('invoice.issue', endpointId: 'invoice.issue.endpoint')]
            public function issue(string $invoice): void
            {
                $this->placed[] = $invoice;
            }

            #[Asynchronous('orders')]
            #[CommandHandler('order.place', endpointId: 'order.place.endpoint')]
            public function place(string $order): void
            {
                $this->placed[] = $order;
            }

            #[QueryHandler('order.placed')]
            public function placed(): array
            {
                return $this->placed;
            }
        };

        $connectionFactory = $beforeStatement === null ? new DbalConnectionFactory(self::databaseDsn()) : $this->connectionFactoryCalling($beforeStatement);
        if ($waitForLocksInSeconds !== null) {
            $connectionFactory->createContext()->getDbalConnection()->executeStatement(match (true) {
                str_starts_with(self::databaseDsn(), 'mysql') => "SET SESSION innodb_lock_wait_timeout = {$waitForLocksInSeconds}",
                str_starts_with(self::databaseDsn(), 'sqlite') => 'PRAGMA busy_timeout = ' . $waitForLocksInSeconds * 1000,
                default => "SET lock_timeout = '{$waitForLocksInSeconds}s'",
            });
        }

        return $this->bootstrapFlowTesting(
            classesToResolve: [$orders::class],
            containerOrAvailableServices: [$orders, DbalConnectionFactory::class => $connectionFactory],
            extensionObjects: [
                OutboxForwardingMessageChannel::create('orders', 'outbox', 'processing')->withMaxForwardingBatchSize($batchSize),
                OutboxForwardingMessageChannel::create('invoices', 'invoice-outbox', 'processing')->withMaxForwardingBatchSize($batchSize)->withEndpointId('outbox'),
                DbalBackedMessageChannelBuilder::create('outbox'),
                DbalBackedMessageChannelBuilder::create('invoice-outbox'),
                SimpleMessageChannelBuilder::createQueueChannel('processing', delayable: false),
            ],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
            initialTime: new DateTimeImmutable('2026-03-01 12:00:00'),
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }
}
