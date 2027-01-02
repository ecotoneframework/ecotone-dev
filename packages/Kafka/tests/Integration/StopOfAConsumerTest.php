<?php

declare(strict_types=1);

namespace Test\Ecotone\Kafka\Integration;

use Closure;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Header;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\ExtensionObject\DynamicMessageChannelBuilder;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\PollingMetadata;
use Ecotone\Api\Kafka\KafkaBrokerConfiguration;
use Ecotone\Api\Kafka\KafkaMessageChannelBuilder;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Test\LicenceTesting;
use Fiber;
use PHPUnit\Framework\Attributes\RequiresMethod;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Swoole\Coroutine;
use Swoole\Coroutine\Channel;
use Symfony\Component\Uid\Uuid;
use Test\Ecotone\Kafka\ConnectionTestCase;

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
#[RunTestsInSeparateProcesses]
final class StopOfAConsumerTest extends TestCase
{
    private const SHOP = 'orders_of_shop';
    private const EVERY_SHOP = 'orders_of_every_shop';

    public function test_a_nested_consumer_stopping_before_its_first_poll_leaves_the_outer_consumer_in_its_group(): void
    {
        $ecotone = $this->bootstrapOrders($this->uniqueTopic());
        $this->placeOrders($ecotone, ['milk', 'bread']);
        $ecotone->sendCommandWithRouting('order.whileHandlingTheNext', fn () => $ecotone->run(self::SHOP, $this->handling(messages: 1)->withMemoryLimitInMegabytes(1)));
        $ecotone->run(self::EVERY_SHOP, $this->handling(messages: 2));

        $this->assertSame([], $ecotone->sendQueryWithRouting('order.handledBy', self::SHOP));
        $this->assertSame(['milk', 'bread'], $ecotone->sendQueryWithRouting('order.handledBy', self::EVERY_SHOP));
    }

    public function test_a_consumer_run_while_another_consumer_of_the_channel_handles_a_message_leaves_the_other_in_its_group(): void
    {
        $ecotone = $this->bootstrapOrders($this->uniqueTopic());
        $this->placeOrders($ecotone, ['milk', 'bread']);

        $ecotone->sendCommandWithRouting('order.whileHandlingTheNext', fn () => $ecotone->run(self::SHOP, $this->handling(messages: 2)));
        $ecotone->run(self::EVERY_SHOP, $this->handling(messages: 2));

        $this->assertSame(['milk', 'bread'], $ecotone->sendQueryWithRouting('order.handledBy', self::SHOP));
        $this->assertSame(['milk', 'bread'], $ecotone->sendQueryWithRouting('order.handledBy', self::EVERY_SHOP));
    }

    public function test_a_nested_consumer_at_zero_fixed_rate_keeps_its_own_position(): void
    {
        $ecotone = $this->bootstrapOrders(
            $this->uniqueTopic(),
            [
                PollingMetadata::create(self::SHOP)->withFixedRateInMilliseconds(0),
                PollingMetadata::create(self::EVERY_SHOP)->withFixedRateInMilliseconds(0),
            ]
        );
        $this->placeOrders($ecotone, ['milk', 'bread']);

        $ecotone->sendCommandWithRouting('order.whileHandlingTheNext', fn () => $ecotone->run(self::SHOP, $this->handling(messages: 2)));
        $ecotone->run(self::EVERY_SHOP, $this->handling(messages: 2));

        $this->assertSame(['milk', 'bread'], $ecotone->sendQueryWithRouting('order.handledBy', self::SHOP));
        $this->assertSame(['milk', 'bread'], $ecotone->sendQueryWithRouting('order.handledBy', self::EVERY_SHOP));
    }

    public function test_a_consumer_that_stops_leaves_alone_a_consumer_of_the_channel_that_ran_before_it_and_runs_again_in_a_fiber(): void
    {
        $ecotone = $this->bootstrapOrders($this->uniqueTopic());
        $this->placeOrders($ecotone, ['milk', 'bread', 'eggs']);
        $ecotone->run(self::EVERY_SHOP, $this->handling(messages: 1));

        $ecotone->sendCommandWithRouting('order.whileHandlingTheNext', static fn () => Fiber::suspend());
        $consumerOfEveryShop = new Fiber(fn () => $ecotone->run(self::EVERY_SHOP, $this->handling(messages: 2)));
        $consumerOfEveryShop->start();
        $ecotone->run(self::SHOP, $this->handling(messages: 3));
        $consumerOfEveryShop->resume();

        $this->assertSame(['milk', 'bread', 'eggs'], $ecotone->sendQueryWithRouting('order.handledBy', self::SHOP));
        $this->assertSame(['milk', 'bread', 'eggs'], $ecotone->sendQueryWithRouting('order.handledBy', self::EVERY_SHOP));
    }

    public function test_a_consumer_that_stops_leaves_the_consumer_of_another_fiber_in_its_group(): void
    {
        $ecotone = $this->bootstrapOrders($this->uniqueTopic());
        $this->placeOrders($ecotone, ['milk', 'bread']);

        $ecotone->sendCommandWithRouting('order.whileHandlingTheNext', static fn () => Fiber::suspend());
        $consumerOfTheShop = new Fiber(fn () => $ecotone->run(self::SHOP, $this->handling(messages: 2)));
        $consumerOfTheShop->start();
        $consumerOfEveryShop = new Fiber(fn () => $ecotone->run(self::EVERY_SHOP, $this->handling(messages: 2)));
        $consumerOfEveryShop->start();
        $this->assertTrue($consumerOfEveryShop->isTerminated());
        $consumerOfTheShop->resume();

        $this->assertSame(['milk', 'bread'], $ecotone->sendQueryWithRouting('order.handledBy', self::SHOP));
        $this->assertSame(['milk', 'bread'], $ecotone->sendQueryWithRouting('order.handledBy', self::EVERY_SHOP));
    }

    public function test_the_next_application_in_the_group_can_take_over_when_a_dynamic_channel_stops(): void
    {
        $topic = $this->uniqueTopic();
        $first = $this->bootstrapOrders($topic);
        $this->placeOrders($first, ['milk', 'bread']);
        $first->run(self::EVERY_SHOP, $this->handling(messages: 1));

        $second = $this->bootstrapOrders($topic);
        $second->run(self::EVERY_SHOP, $this->handling(messages: 1));

        $this->assertSame(['milk'], $first->sendQueryWithRouting('order.handledBy', self::EVERY_SHOP));
        $this->assertSame(['bread'], $second->sendQueryWithRouting('order.handledBy', self::EVERY_SHOP));
    }

    #[RequiresMethod(Coroutine::class, 'create')]
    public function test_a_dynamic_consumer_leaves_the_consumer_of_another_coroutine_in_its_group(): void
    {
        $ecotone = $this->bootstrapOrders($this->uniqueTopic());
        $this->placeOrders($ecotone, ['milk', 'bread']);

        $scheduler = new Coroutine\Scheduler();
        $scheduler->add(function () use ($ecotone): void {
            $handling = new Channel(1);
            $resume = new Channel(1);
            $ecotone->sendCommandWithRouting('order.whileHandlingTheNext', static function () use ($handling, $resume): void {
                $handling->push(true);
                $resume->pop();
            });
            Coroutine::create(fn () => $ecotone->run(self::SHOP, $this->handling(messages: 2)));
            $handling->pop();
            try {
                $ecotone->run(self::EVERY_SHOP, $this->handling(messages: 2));
            } finally {
                $resume->push(true);
            }
        });
        $scheduler->start();

        $this->assertSame(['milk', 'bread'], $ecotone->sendQueryWithRouting('order.handledBy', self::SHOP));
        $this->assertSame(['milk', 'bread'], $ecotone->sendQueryWithRouting('order.handledBy', self::EVERY_SHOP));
    }

    private function placeOrders(FlowTestSupport $ecotone, array $orders): void
    {
        foreach ($orders as $order) {
            $ecotone->sendCommandWithRouting('order.place', $order);
        }
    }

    private function handling(int $messages): ExecutionPollingMetadata
    {
        return ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: $messages, executionTimeLimitInMilliseconds: 20000);
    }

    private function uniqueTopic(): string
    {
        return 'stop_of_a_consumer_' . Uuid::v7()->toRfc4122();
    }

    private function bootstrapOrders(string $topicName, array $polling = []): FlowTestSupport
    {
        $orders = new class () {
            private array $handled = [];
            private ?Closure $whileHandlingTheNext = null;

            #[CommandHandler('order.whileHandlingTheNext')]
            public function whileHandlingTheNext(Closure $action): void
            {
                $this->whileHandlingTheNext = $action;
            }

            #[Asynchronous('orders_of_every_shop')]
            #[CommandHandler('order.place', endpointId: 'order.place.endpoint')]
            public function place(string $order, #[Header(MessageHeaders::POLLED_CHANNEL_NAME)] string $consumer): void
            {
                $this->handled[$consumer][] = $order;
                $action = $this->whileHandlingTheNext;
                $this->whileHandlingTheNext = null;
                if ($action !== null) {
                    $action();
                }
            }

            #[Asynchronous('orders_of_shop')]
            #[CommandHandler('order.placeInShop', endpointId: 'order.placeInShop.endpoint')]
            public function placeInShop(string $order): void
            {
            }

            #[QueryHandler('order.handledBy')]
            public function handledBy(string $consumer): array
            {
                return $this->handled[$consumer] ?? [];
            }
        };

        return EcotoneLite::bootstrapFlowTesting(
            [$orders::class],
            [$orders, KafkaBrokerConfiguration::class => ConnectionTestCase::getConnection()],
            extensionObjects: [
                ...$polling,
                KafkaMessageChannelBuilder::create(self::SHOP, topicName: $topicName, messageGroupId: $topicName),
                DynamicMessageChannelBuilder::createRoundRobin(self::EVERY_SHOP, [self::SHOP]),
            ],
            enabledModules: [ModulePackageList::KAFKA_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }
}
