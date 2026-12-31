<?php

declare(strict_types=1);

namespace Test\Ecotone\Messaging\Unit\Channel\DynamicChannel;

use DateTimeImmutable;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Header;
use Ecotone\Api\Attribute\InternalHandler;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\Attribute\Reference;
use Ecotone\Api\Attribute\Scheduled;
use Ecotone\Api\ExtensionObject\DynamicMessageChannelBuilder;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\PollingMetadata;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\Gateway\CommandBus;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Test\LicenceTesting;
use PHPUnit\Framework\Attributes\RequiresMethod;
use PHPUnit\Framework\TestCase;
use Swoole\Coroutine;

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
final class FinishWhenNoMessagesOnDynamicChannelTest extends TestCase
{
    public function test_an_idle_run_with_a_cron_receives_from_every_channel_at_one_time_of_the_schedule(): void
    {
        $ecotone = $this->bootstrapOrders([
            $this->throttled('orders', ['one', 'two']),
            PollingMetadata::create('orders')->withCron('5 * * * *'),
        ]);

        $ecotone->run('orders', ExecutionPollingMetadata::createWithFinishWhenNoMessages()->withExecutionAmountLimit(10));

        $this->assertSame(['one', 'two'], $ecotone->sendQueryWithRouting('lane.decided'));
    }

    public function test_an_empty_first_channel_does_not_end_the_run_while_the_second_has_a_message(): void
    {
        $ecotone = $this->bootstrapOrders([DynamicMessageChannelBuilder::createRoundRobin('orders', ['one', 'two'])->withHeaderSendingStrategy('lane', ['one' => 'one', 'two' => 'two'])]);
        $ecotone->sendCommandWithRouting('order.place', 'milk', metadata: ['lane' => 'two']);

        $this->runUntilNoMessages($ecotone);

        $this->assertSame(['milk'], $ecotone->sendQueryWithRouting('order.handled'));
    }

    public function test_a_run_with_nothing_to_handle_ends_after_every_channel_was_polled_once(): void
    {
        $ecotone = $this->bootstrapOrders([$this->throttled('orders', ['one', 'two', 'three'])]);

        $this->runUntilNoMessages($ecotone);

        $this->assertSame(['one', 'two', 'three'], $ecotone->sendQueryWithRouting('lane.decided'));
    }

    public function test_a_channel_left_out_by_throttling_counts_as_an_empty_poll(): void
    {
        $ecotone = $this->bootstrapOrders([$this->throttled('orders', ['closed', 'two'])]);
        $ecotone->sendCommandWithRouting('order.place', 'held back', metadata: ['lane' => 'closed']);
        $ecotone->sendCommandWithRouting('order.place', 'milk', metadata: ['lane' => 'two']);

        $this->runUntilNoMessages($ecotone);

        $this->assertSame(['milk'], $ecotone->sendQueryWithRouting('order.handled'));
        $this->assertSame(['closed', 'two', 'closed', 'two'], $ecotone->sendQueryWithRouting('lane.decided'));
    }

    public function test_a_message_sent_while_handling_another_starts_the_cycle_again(): void
    {
        $ecotone = $this->bootstrapOrders([$this->throttled('orders', ['one', 'two'])]);
        $ecotone->sendCommandWithRouting('order.placeWithInvoice', 'milk', metadata: ['lane' => 'two', 'laneOfInvoice' => 'two']);

        $this->runUntilNoMessages($ecotone);

        $this->assertSame(['milk', 'invoice of milk'], $ecotone->sendQueryWithRouting('order.handled'));
        $this->assertSame(['one', 'two', 'one', 'two', 'one', 'two'], $ecotone->sendQueryWithRouting('lane.decided'));
    }

    public function test_a_message_on_the_last_channel_of_a_dynamic_channel_inside_another_is_handled(): void
    {
        $ecotone = $this->bootstrapOrders([
            $this->throttled('orders', ['one', 'inner']),
            DynamicMessageChannelBuilder::createRoundRobin('inner', ['two', 'three', 'four'])->withHeaderSendingStrategy('innerLane', ['four' => 'four']),
        ]);
        $ecotone->sendCommandWithRouting('order.place', 'milk', metadata: ['lane' => 'inner', 'innerLane' => 'four']);

        $this->runUntilNoMessages($ecotone);

        $this->assertSame(['milk'], $ecotone->sendQueryWithRouting('order.handled'));
        $this->assertCount(12, $ecotone->sendQueryWithRouting('lane.decided'));
    }

    public function test_a_custom_receiving_strategy_ends_the_run_after_one_empty_poll(): void
    {
        $ecotone = $this->bootstrapOrders([DynamicMessageChannelBuilder::createRoundRobin('orders', ['one', 'two'])->withCustomReceivingStrategy('lane.choose')]);

        $this->runUntilNoMessages($ecotone);

        $this->assertSame(['one'], $ecotone->sendQueryWithRouting('lane.decided'));
    }

    public function test_a_plain_channel_ends_the_run_after_one_empty_poll(): void
    {
        $ecotone = $this->bootstrapOrders([
            SimpleMessageChannelBuilder::createQueueChannel('orders'),
            PollingMetadata::create('orders')->withFixedRateExpression('1000'),
        ]);

        $this->runUntilNoMessages($ecotone);

        $this->assertSame('2026-01-01 00:00:00.000', $ecotone->now()->format('Y-m-d H:i:s.v'));
    }

    public function test_a_scheduled_method_that_always_gives_a_message_is_called_once(): void
    {
        $ecotone = $this->bootstrapOrders([SimpleMessageChannelBuilder::createQueueChannel('orders')]);

        $this->runUntilNoMessages($ecotone, 'price.importer');

        $this->assertSame([1], $ecotone->sendQueryWithRouting('price.calls'));
    }

    #[RequiresMethod(Coroutine::class, 'create')]
    public function test_coroutines_of_one_consumer_make_the_whole_cycle_together(): void
    {
        $ecotone = $this->bootstrapOrders([$this->throttled('orders', ['one', 'two', 'three'])]);

        $ecotone->run('orders', $this->finishingWhenNoMessages()->withCoroutines(2));

        $this->assertSame(['one', 'two', 'three'], $ecotone->sendQueryWithRouting('lane.decided'));
    }

    #[RequiresMethod(Coroutine::class, 'create')]
    public function test_coroutines_of_one_consumer_leave_no_message_waiting_on_any_channel(): void
    {
        $ecotone = $this->bootstrapOrders([$this->throttled('orders', ['one', 'two', 'three'])]);
        foreach (['one', 'two', 'three'] as $lane) {
            foreach (['one', 'two', 'three'] as $laneOfInvoice) {
                $ecotone->sendCommandWithRouting('order.placeWithInvoice', $lane . $laneOfInvoice, metadata: ['lane' => $lane, 'laneOfInvoice' => $laneOfInvoice, 'waits' => true]);
            }
        }

        $ecotone->run('orders', $this->finishingWhenNoMessages()->withExecutionAmountLimit(200)->withCoroutines(3));

        $this->assertCount(18, $ecotone->sendQueryWithRouting('order.handled'));
    }

    private function throttled(string $name, array $lanes): DynamicMessageChannelBuilder
    {
        return DynamicMessageChannelBuilder::createThrottlingStrategy(thisMessageChannelName: $name, requestChannelName: 'lane.isServed', channelNames: $lanes)->withHeaderSendingStrategy('lane', array_combine($lanes, $lanes));
    }

    private function runUntilNoMessages(FlowTestSupport $ecotone, string $endpointId = 'orders'): void
    {
        $ecotone->run($endpointId, $this->finishingWhenNoMessages());
    }

    private function finishingWhenNoMessages(): ExecutionPollingMetadata
    {
        return ExecutionPollingMetadata::createWithDefaults()->withFinishWhenNoMessages(true)->withExecutionAmountLimit(50)->withExecutionTimeLimitInMilliseconds(5000);
    }

    private function bootstrapOrders(array $extensionObjects): FlowTestSupport
    {
        $orders = new class () {
            private array $handled = [];
            private array $decided = [];
            private int $calls = 0;

            #[Asynchronous('orders')]
            #[CommandHandler('order.place', endpointId: 'order.place.endpoint')]
            public function place(string $order): void
            {
                $this->handled[] = $order;
            }

            #[Asynchronous('orders')]
            #[CommandHandler('order.placeWithInvoice', endpointId: 'order.placeWithInvoice.endpoint')]
            public function placeWithInvoice(string $order, #[Header('laneOfInvoice')] string $laneOfInvoice, #[Reference] CommandBus $commandBus, #[Header('waits')] bool $waits = false): void
            {
                if ($waits) {
                    usleep(10_000);
                }
                $this->handled[] = $order;
                $commandBus->sendWithRouting('order.place', 'invoice of ' . $order, metadata: ['lane' => $laneOfInvoice]);
            }

            #[QueryHandler('order.handled')]
            public function handled(): array
            {
                return $this->handled;
            }

            #[InternalHandler('lane.isServed')]
            public function isServed(string $lane): bool
            {
                $this->decided[] = $lane;

                return $lane !== 'closed';
            }

            #[InternalHandler('lane.choose')]
            public function choose(): string
            {
                $this->decided[] = 'one';

                return 'one';
            }

            #[Scheduled(requestChannelName: 'price.import', endpointId: 'price.importer')]
            public function nextPrice(): string
            {
                $this->calls++;

                return 'price';
            }

            #[CommandHandler('price.import')]
            public function import(string $price): void
            {
            }

            #[QueryHandler('price.calls')]
            public function calls(): array
            {
                return [$this->calls];
            }

            #[QueryHandler('lane.decided')]
            public function decided(): array
            {
                return $this->decided;
            }
        };

        return EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$orders::class],
            containerOrAvailableServices: [$orders],
            extensionObjects: [
                ...$extensionObjects,
                ...array_map(static fn (string $lane) => SimpleMessageChannelBuilder::createQueueChannel($lane), ['one', 'two', 'three', 'four', 'closed']),
            ],
            initialTime: new DateTimeImmutable('2026-01-01 00:00:00'),
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }
}
