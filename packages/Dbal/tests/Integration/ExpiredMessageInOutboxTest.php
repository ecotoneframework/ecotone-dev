<?php

declare(strict_types=1);

namespace Test\Ecotone\Dbal\Integration;

use Closure;
use DateTimeImmutable;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\ChannelInterceptor;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\Dbal\ExtensionObject\DbalBackedMessageChannelBuilder;
use Ecotone\Api\Dbal\ExtensionObject\OutboxForwardingMessageChannel;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Api\Scheduling\Duration;
use Ecotone\Test\LicenceTesting;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Test\Ecotone\Dbal\DbalMessagingTestCase;

/**
 * licence Apache-2.0
 * @internal
 */
final class ExpiredMessageInOutboxTest extends DbalMessagingTestCase
{
    public static function batchesOfExpiredMessages(): iterable
    {
        yield 'one batch of one' => [1, 1];
        yield 'two batches of one' => [1, 2];
        yield 'three batches of one' => [1, 3];
        yield 'two batches of three' => [3, 6];
        yield 'three batches of three' => [3, 9];
        yield 'two batches of three and a part of the next' => [3, 7];
    }

    #[DataProvider('batchesOfExpiredMessages')]
    public function test_one_run_forwards_a_valid_message_behind_batches_of_expired_ones(int $batchSize, int $expired): void
    {
        $ecotone = $this->bootstrap($batchSize);
        $this->sendExpiring($ecotone, $expired);
        $ecotone->advanceTimeBy(Duration::milliseconds(500));
        $ecotone->sendCommandWithRouting('order.place', 'valid-1');

        $ecotone->advanceTimeBy(Duration::milliseconds(500));

        $this->assertSame(['valid-1'], $this->handledAfterForwarding($ecotone));
    }

    #[DataProvider('batchesOfExpiredMessages')]
    public function test_a_run_over_an_outbox_of_only_expired_messages_forwards_nothing_and_ends(int $batchSize, int $expired): void
    {
        $ecotone = $this->bootstrap($batchSize);
        $this->sendExpiring($ecotone, $expired);

        $ecotone->advanceTimeBy(Duration::seconds(1));
        $this->assertSame([], $this->handledAfterForwarding($ecotone));

        $ecotone->sendCommandWithRouting('order.place', 'valid-1');
        $this->assertSame(['valid-1'], $this->handledAfterForwarding($ecotone));
    }

    public function test_expired_messages_do_not_use_up_the_handled_message_limit(): void
    {
        $ecotone = $this->bootstrap(1);
        $this->sendExpiring($ecotone, 3);
        $ecotone->sendCommandWithRouting('order.place', 'valid-1');
        $ecotone->sendCommandWithRouting('order.place', 'valid-2');
        $ecotone->advanceTimeBy(Duration::seconds(1));

        $ecotone->run('outbox', ExecutionPollingMetadata::createWithDefaults()->withHandledMessageLimit(1));

        $this->assertSame(['valid-1'], $this->handled($ecotone));
    }

    public function test_one_forwarding_moves_a_full_batch_of_valid_messages_scattered_between_expired_ones(): void
    {
        $ecotone = $this->bootstrap(2);
        foreach (['valid-1', 'valid-2', 'valid-3'] as $valid) {
            $this->sendExpiring($ecotone, 3);
            $ecotone->sendCommandWithRouting('order.place', $valid);
        }
        $ecotone->advanceTimeBy(Duration::seconds(1));

        $ecotone->run('outbox', ExecutionPollingMetadata::createWithDefaults()->withExecutionAmountLimit(1));

        $this->assertSame(['valid-1', 'valid-2'], $this->handled($ecotone));
    }

    public function test_a_message_expires_in_the_second_its_time_to_live_ends(): void
    {
        $ecotone = $this->bootstrap(1);
        $this->sendExpiring($ecotone, 1);
        $ecotone->sendCommandWithRouting('order.place', 'ends-in-the-next-second', metadata: [MessageHeaders::TIME_TO_LIVE => 2000]);
        $ecotone->advanceTimeBy(Duration::seconds(1));

        $this->assertSame(['ends-in-the-next-second'], $this->handledAfterForwarding($ecotone));
    }

    public function test_a_message_released_after_a_failed_send_is_forwarded_when_its_time_to_live_has_ended_meanwhile(): void
    {
        $sends = 0;
        $ecotone = $this->bootstrap(1, whileSending: function () use (&$sends): void {
            if ($sends++ === 0) {
                throw new RuntimeException('the target channel refused the message');
            }
        });
        $this->sendExpiring($ecotone, 1);

        $this->assertSame([], $this->handledAfterForwarding($ecotone));
        $ecotone->advanceTimeBy(Duration::seconds(5));

        $this->assertSame(['expired'], $this->handledAfterForwarding($ecotone));
    }

    public function test_expired_messages_of_an_outbox_remove_no_valid_message_of_another_one(): void
    {
        $ecotone = $this->bootstrap(1);
        $this->sendExpiring($ecotone, 3);
        $ecotone->sendCommandWithRouting('invoice.issue', 'expired', metadata: [MessageHeaders::TIME_TO_LIVE => 1000]);
        $ecotone->sendCommandWithRouting('invoice.issue', 'ends-later', metadata: [MessageHeaders::TIME_TO_LIVE => 60000]);
        $ecotone->sendCommandWithRouting('invoice.issue', 'without-time-to-live');
        $ecotone->advanceTimeBy(Duration::seconds(1));

        $this->assertSame([], $this->handledAfterForwarding($ecotone));
        $ecotone->run('invoices_outbox', ExecutionPollingMetadata::createWithDefaults()->withHandledMessageLimit(2));

        $this->assertSame(['ends-later', 'without-time-to-live'], $this->handled($ecotone));
    }

    public static function statementsBeforeAForwarderTakesItsBatch(): iterable
    {
        foreach (range(1, 3) as $statement) {
            yield "before statement {$statement}" => [$statement];
        }
    }

    #[DataProvider('statementsBeforeAForwarderTakesItsBatch')]
    public function test_two_forwarders_at_once_forward_every_valid_message_once(int $statementAnotherForwarderRunsBefore): void
    {
        $this->skipWhenTwoConnectionsCannotWriteAtOnce();
        $another = $this->bootstrap(1, waitForLocksInSeconds: 1);
        foreach (['valid-1', 'valid-2', 'valid-3'] as $valid) {
            $this->sendExpiring($another, 2);
            $another->sendCommandWithRouting('order.place', $valid);
        }
        $another->advanceTimeBy(Duration::seconds(1));
        $ecotone = $this->bootstrap(1, beforeStatement: function (int $statement) use ($another, $statementAnotherForwarderRunsBefore): void {
            if ($statement === $statementAnotherForwarderRunsBefore) {
                $another->run('outbox', ExecutionPollingMetadata::createWithDefaults()->withExecutionAmountLimit(1));
            }
        });
        $ecotone->advanceTimeBy(Duration::seconds(1));

        $ecotone->run('outbox', ExecutionPollingMetadata::createWithDefaults()->withExecutionAmountLimit(4));

        $handled = [...$this->handled($ecotone), ...$this->handled($another)];
        sort($handled);
        $this->assertSame(['valid-1', 'valid-2', 'valid-3'], $handled);
        $this->assertSame(['valid-1'], $this->handled($another));
    }

    public function test_a_forwarder_does_not_wait_for_the_batch_another_one_is_sending(): void
    {
        if (! str_starts_with(self::databaseDsn(), 'pgsql')) {
            $this->markTestSkipped('Only PostgreSQL claims an outbox batch by skipping the messages another forwarder holds');
        }
        $another = $this->bootstrap(1, waitForLocksInSeconds: 1);
        $handledByAnotherDuringTheSend = null;
        $ecotone = $this->bootstrap(1, whileSending: function () use ($another, &$handledByAnotherDuringTheSend): void {
            $handledByAnotherDuringTheSend ??= $this->handledAfterForwarding($another);
        });
        $ecotone->sendCommandWithRouting('order.place', 'valid-1', metadata: [MessageHeaders::TIME_TO_LIVE => 2000]);
        $this->sendExpiring($ecotone, 2);
        $ecotone->sendCommandWithRouting('order.place', 'valid-2');
        $ecotone->advanceTimeBy(Duration::seconds(1));
        $another->advanceTimeBy(Duration::seconds(3));

        $this->assertSame(['valid-1'], $this->handledAfterForwarding($ecotone));
        $this->assertSame(['valid-2'], $handledByAnotherDuringTheSend);
    }

    private function sendExpiring(FlowTestSupport $ecotone, int $amount): void
    {
        for ($message = 0; $message < $amount; $message++) {
            $ecotone->sendCommandWithRouting('order.place', 'expired', metadata: [MessageHeaders::TIME_TO_LIVE => 1000]);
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

    private function bootstrap(int $batchSize, ?Closure $beforeStatement = null, ?Closure $whileSending = null, ?int $waitForLocksInSeconds = null): FlowTestSupport
    {
        $orders = new class ($whileSending) {
            private array $placed = [];

            public function __construct(private ?Closure $whileSending)
            {
            }

            #[ChannelInterceptor('processing')]
            public function sending(): void
            {
                if ($this->whileSending !== null) {
                    ($this->whileSending)();
                }
            }

            #[Asynchronous('orders')]
            #[CommandHandler('order.place', endpointId: 'order.place.endpoint')]
            public function place(string $order): void
            {
                $this->placed[] = $order;
            }

            #[Asynchronous('invoices')]
            #[CommandHandler('invoice.issue', endpointId: 'invoice.issue.endpoint')]
            public function issue(string $invoice): void
            {
                $this->placed[] = $invoice;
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
                OutboxForwardingMessageChannel::create('invoices', 'invoices_outbox', 'processing')->withMaxForwardingBatchSize($batchSize),
                DbalBackedMessageChannelBuilder::create('outbox'),
                DbalBackedMessageChannelBuilder::create('invoices_outbox'),
                SimpleMessageChannelBuilder::createQueueChannel('processing', delayable: false),
            ],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
            initialTime: new DateTimeImmutable('2026-03-01 12:00:00'),
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }
}
