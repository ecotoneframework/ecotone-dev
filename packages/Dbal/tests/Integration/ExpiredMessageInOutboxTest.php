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

    public function test_a_run_keeps_its_time_limit_while_expired_messages_keep_coming(): void
    {
        $leftToSend = array_fill(0, 500, 'expired');
        $forwarding = false;
        $ecotone = $this->bootstrap(1, beforeStatement: function () use (&$ecotone, &$leftToSend, &$forwarding): void {
            if (! $forwarding || $leftToSend === []) {
                return;
            }
            $forwarding = false;
            $ecotone->sendCommandWithRouting('order.place', array_pop($leftToSend), metadata: [MessageHeaders::TIME_TO_LIVE => 1]);
            $ecotone->advanceTimeBy(Duration::milliseconds(10));
            $forwarding = true;
        });
        $ecotone->sendCommandWithRouting('order.place', 'expired', metadata: [MessageHeaders::TIME_TO_LIVE => 1]);
        $ecotone->sendCommandWithRouting('order.place', 'valid-1');

        $forwarding = true;
        $ecotone->run('outbox', ExecutionPollingMetadata::createWithDefaults()->withExecutionTimeLimitInMilliseconds(1000));
        $forwarding = false;

        $this->assertNotSame([], $leftToSend);
        $this->assertSame(['valid-1'], $this->handled($ecotone));
    }

    public function test_a_run_stops_at_its_time_limit_with_a_large_backlog_of_expired_messages(): void
    {
        $forwarding = false;
        $ecotone = $this->bootstrap(1, beforeStatement: function () use (&$ecotone, &$forwarding): void {
            if ($forwarding) {
                $ecotone->advanceTimeBy(Duration::milliseconds(10));
            }
        });
        $this->sendExpiring($ecotone, 60);
        $ecotone->sendCommandWithRouting('order.place', 'valid-1');
        $ecotone->advanceTimeBy(Duration::seconds(1));

        $forwarding = true;
        $ecotone->run('outbox', ExecutionPollingMetadata::createWithDefaults()->withExecutionTimeLimitInMilliseconds(200));
        $forwarding = false;

        $this->assertSame([], $this->handled($ecotone));
        $this->assertSame(['valid-1'], $this->handledAfterForwarding($ecotone));
    }

    public function test_a_run_that_waits_for_messages_does_not_pause_between_batches_of_expired_ones(): void
    {
        $ecotone = $this->bootstrap(1);
        $this->sendExpiring($ecotone, 60);
        $ecotone->sendCommandWithRouting('order.place', 'valid-1');
        $ecotone->advanceTimeBy(Duration::seconds(1));

        $ecotone->run('outbox', ExecutionPollingMetadata::createWithDefaults()->withExecutionTimeLimitInMilliseconds(30));

        $this->assertSame(['valid-1'], $this->handled($ecotone));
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
                DbalBackedMessageChannelBuilder::create('outbox'),
                SimpleMessageChannelBuilder::createQueueChannel('processing', delayable: false),
            ],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
            initialTime: new DateTimeImmutable('2026-03-01 12:00:00'),
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }
}
