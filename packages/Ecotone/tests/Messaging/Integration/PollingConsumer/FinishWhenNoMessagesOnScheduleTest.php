<?php

declare(strict_types=1);

namespace Test\Ecotone\Messaging\Integration\PollingConsumer;

use DateTimeImmutable;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\OnConsumerStop;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\Attribute\Reference;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\PollingMetadata;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\Gateway\EcotoneClockInterface;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * licence Apache-2.0
 * @internal
 */
final class FinishWhenNoMessagesOnScheduleTest extends TestCase
{
    public static function schedules(): iterable
    {
        yield 'cron' => [PollingMetadata::create('orders')->withCron('5 * * * *'), '00:05:00.000'];
        yield 'cron expression' => [PollingMetadata::create('orders')->withCronExpression("'5 * * * *'"), '00:05:00.000'];
        yield 'fixed rate expression' => [PollingMetadata::create('orders')->withFixedRateExpression('500')->withInitialDelayInMilliseconds(200), '00:00:00.200'];
    }

    #[DataProvider('schedules')]
    public function test_every_waiting_message_is_handled_at_the_first_time_of_the_schedule(PollingMetadata $schedule, string $firstTime): void
    {
        $ecotone = $this->bootstrapOrders($schedule);
        $ecotone->sendCommandWithRouting('order.place', 'milk');
        $ecotone->sendCommandWithRouting('order.place', 'bread');

        $ecotone->run('orders', ExecutionPollingMetadata::createWithFinishWhenNoMessages()->withExecutionAmountLimit(10));

        $this->assertSame(['milk', 'bread', 'stopped at ' . $firstTime], $ecotone->sendQueryWithRouting('order.log'));
    }

    #[DataProvider('schedules')]
    public function test_an_idle_run_ends_at_the_first_time_of_the_schedule(PollingMetadata $schedule, string $firstTime): void
    {
        $ecotone = $this->bootstrapOrders($schedule);

        $ecotone->run('orders', ExecutionPollingMetadata::createWithFinishWhenNoMessages()->withExecutionAmountLimit(10));

        $this->assertSame(['stopped at ' . $firstTime], $ecotone->sendQueryWithRouting('order.log'));
    }

    public function test_an_execution_amount_limit_still_ends_the_run(): void
    {
        $ecotone = $this->bootstrapOrders(PollingMetadata::create('orders')->withFixedRateExpression('500'));
        $ecotone->sendCommandWithRouting('order.place', 'milk');
        $ecotone->sendCommandWithRouting('order.place', 'bread');
        $ecotone->sendCommandWithRouting('order.place', 'eggs');

        $ecotone->run('orders', ExecutionPollingMetadata::createWithFinishWhenNoMessages()->withExecutionAmountLimit(2));

        $this->assertSame(['milk', 'bread', 'stopped at 00:00:00.000'], $ecotone->sendQueryWithRouting('order.log'));
    }

    public function test_an_execution_time_limit_that_passed_before_the_first_time_of_the_schedule_ends_the_run(): void
    {
        $ecotone = $this->bootstrapOrders(PollingMetadata::create('orders')->withCron('5 * * * *'));
        $ecotone->sendCommandWithRouting('order.place', 'milk');

        $ecotone->run('orders', ExecutionPollingMetadata::createWithFinishWhenNoMessages()->withExecutionTimeLimitInMilliseconds(60_000));

        $this->assertSame(['stopped at 00:05:00.000'], $ecotone->sendQueryWithRouting('order.log'));
    }

    public function test_a_run_that_does_not_finish_when_no_messages_waits_for_the_schedule_between_receives(): void
    {
        $ecotone = $this->bootstrapOrders(PollingMetadata::create('orders')->withFixedRateExpression('500'));
        $ecotone->sendCommandWithRouting('order.place', 'milk');
        $ecotone->sendCommandWithRouting('order.place', 'bread');

        $ecotone->run('orders', ExecutionPollingMetadata::createWithDefaults()->withFinishWhenNoMessages(false)->withExecutionAmountLimit(5)->withExecutionTimeLimitInMilliseconds(60_000));

        $this->assertSame(['milk', 'bread', 'stopped at 00:00:01.000'], $ecotone->sendQueryWithRouting('order.log'));
    }

    private function bootstrapOrders(object ...$extensionObjects): FlowTestSupport
    {
        $orders = new class () {
            private array $log = [];

            #[Asynchronous('orders')]
            #[CommandHandler('order.place', endpointId: 'order.place.endpoint')]
            public function place(string $order): void
            {
                $this->log[] = $order;
            }

            #[OnConsumerStop]
            public function stopped(string $endpointId, #[Reference] EcotoneClockInterface $clock): void
            {
                $this->log[] = 'stopped at ' . $clock->now()->format('H:i:s.v');
            }

            #[QueryHandler('order.log')]
            public function log(): array
            {
                return $this->log;
            }
        };

        return EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$orders::class],
            containerOrAvailableServices: [$orders],
            extensionObjects: [SimpleMessageChannelBuilder::createQueueChannel('orders'), ...$extensionObjects],
            enabledModules: [],
            initialTime: new DateTimeImmutable('2026-01-01 00:00:00'),
        );
    }
}
