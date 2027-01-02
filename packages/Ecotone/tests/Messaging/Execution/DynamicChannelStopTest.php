<?php

declare(strict_types=1);

namespace Test\Ecotone\Messaging\Execution;

use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\InternalHandler;
use Ecotone\Api\ExtensionObject\DynamicMessageChannelBuilder;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\MessageChannelBuilder;
use Ecotone\Api\ExtensionObject\PollingMetadata;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Messaging\Message;
use Ecotone\Api\Messaging\PollableChannel;
use Ecotone\Messaging\Config\Container\Definition;
use Ecotone\Messaging\Config\Container\Reference;
use Ecotone\Test\LicenceTesting;
use Fiber;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * licence Apache-2.0
 * @internal
 */
final class DynamicChannelStopTest extends TestCase
{
    public function test_only_channels_polled_during_the_run_are_stopped_once_even_through_another_dynamic_channel(): void
    {
        [$ecotone, $log] = $this->bootstrapOrders();
        $ecotone->run('orders', $this->polls(4));
        $this->assertSame(['a', 'b', 'c'], $log->stops);
        $log->stops = [];
        $ecotone->run('orders', $this->polls(1));
        $this->assertSame([$log->polls[4]], $log->stops);
    }

    public function test_a_channel_polled_directly_and_through_another_dynamic_channel_is_stopped_once(): void
    {
        [$ecotone, $log] = $this->bootstrapOrders(routes: ['a', 'shops']);
        $ecotone->run('orders', $this->polls(2));
        $this->assertSame(['a', 'a'], $log->polls);
        $this->assertSame(['a'], $log->stops);
    }

    public function test_a_continuous_consumer_configured_with_zero_fixed_rate_keeps_its_endpoint_when_polling(): void
    {
        [$ecotone, $log] = $this->bootstrapOrders(rate: 0);
        $ecotone->run('orders', $this->polls(1));
        $this->assertSame([['orders', 1]], $log->endpoints);
        $this->assertSame(['a'], $log->stops);
    }

    public function test_a_failed_stop_does_not_prevent_later_stops_and_the_first_failure_reaches_the_caller(): void
    {
        [$ecotone, $log] = $this->bootstrapOrders();
        $log->failures = ['a', 'b'];
        try {
            $ecotone->run('orders', $this->polls(3));
            self::fail();
        } catch (RuntimeException $exception) {
            $this->assertSame('a', $exception->getMessage());
        }
        $this->assertSame(['a', 'b', 'c'], $log->stops);
        $log->failures = [];
        $log->stops = [];
        $ecotone->run('orders', $this->polls(1));
        $this->assertSame([$log->polls[3]], $log->stops);
    }

    public function test_a_run_that_never_polls_stops_no_channel(): void
    {
        [$ecotone, $log] = $this->bootstrapOrders();
        $ecotone->run('orders', $this->polls(1)->withMemoryLimitInMegabytes(1));
        $this->assertSame([], $log->polls);
        $this->assertSame([], $log->stops);
    }

    public function test_a_nested_run_without_a_poll_leaves_the_outer_channel_running(): void
    {
        [$ecotone, $log] = $this->bootstrapOrders();
        $log->duringNextPoll = function () use ($ecotone, $log): void {
            $ecotone->run('a', $this->polls(1)->withMemoryLimitInMegabytes(1));
            $this->assertSame([], $log->stops);
        };
        $ecotone->run('orders', $this->polls(1));
        $this->assertSame(['a'], $log->polls);
        $this->assertSame(['a'], $log->stops);
    }

    public function test_a_nested_run_that_fails_to_choose_a_channel_leaves_the_outer_channel_running(): void
    {
        [$ecotone, $log] = $this->bootstrapOrders(shops: DynamicMessageChannelBuilder::createRoundRobin('shops', ['a'])->withCustomReceivingStrategy('shop.choose'));
        $log->duringNextPoll = function () use ($ecotone, $log): void {
            try {
                $ecotone->run('shops', $this->polls(1));
                self::fail();
            } catch (RuntimeException $exception) {
                $this->assertSame('selection failed', $exception->getMessage());
            }
            $this->assertSame([], $log->stops);
        };
        $ecotone->run('orders', $this->polls(1));
        $this->assertSame(['a'], $log->polls);
        $this->assertSame(['a'], $log->stops);
    }

    public function test_a_nested_run_stops_only_its_own_channels(): void
    {
        [$ecotone, $log] = $this->bootstrapOrders();
        $log->duringNextPoll = function () use ($ecotone, $log): void {
            $ecotone->run('shops', $this->polls(1));
            $this->assertSame(['b'], $log->stops);
        };
        $ecotone->run('orders', $this->polls(1));
        $this->assertSame(['b', 'a'], $log->stops);
    }

    public function test_a_fiber_stops_only_the_channels_it_polled(): void
    {
        [$ecotone, $log] = $this->bootstrapOrders();
        $log->duringNextPoll = static fn () => Fiber::suspend();
        $first = new Fiber(fn () => $ecotone->run('orders', $this->polls(1)));
        $first->start();
        $second = new Fiber(fn () => $ecotone->run('orders', $this->polls(1)));
        $second->start();
        $this->assertSame(['b'], $log->stops);
        $first->resume();
        $this->assertSame(['b', 'a'], $log->stops);
    }

    public function test_a_channel_that_failed_to_receive_is_stopped(): void
    {
        [$ecotone, $log] = $this->bootstrapOrders();
        $log->duringNextPoll = static fn () => throw new RuntimeException('receive failed');
        try {
            $ecotone->run('orders', $this->polls(1));
            self::fail();
        } catch (RuntimeException $exception) {
            $this->assertSame('receive failed', $exception->getMessage());
        }
        $this->assertSame(['a'], $log->stops);
    }

    private function polls(int $count): ExecutionPollingMetadata
    {
        return ExecutionPollingMetadata::createWithDefaults()->withExecutionAmountLimit($count)->withStopOnError(true);
    }

    private function bootstrapOrders(int $rate = 1, array $routes = ['shops'], ?DynamicMessageChannelBuilder $shops = null): array
    {
        $handler = new class () {
            private int $selections = 0;

            #[InternalHandler('shop.choose')]
            public function choose(): string
            {
                return ++$this->selections === 1 ? 'a' : throw new RuntimeException('selection failed');
            }

            #[Asynchronous('a')]
            #[CommandHandler('direct', endpointId: 'direct.order')]
            public function direct(string $order): void
            {
            }

            #[Asynchronous('shops')]
            #[CommandHandler('shop.place', endpointId: 'shop.place.order')]
            public function placeInShop(string $order): void
            {
            }

            #[Asynchronous('orders')]
            #[CommandHandler('place', endpointId: 'place.order')]
            public function place(string $order): void
            {
            }
        };
        $log = (object) ['endpoints' => [], 'polls' => [], 'stops' => [], 'failures' => [], 'duringNextPoll' => null];
        $channels = [];
        $services = [$handler, 'recording.log' => $log];
        foreach (['a', 'b', 'c'] as $name) {
            $channels[] = new RecordingShopChannelBuilder($name);
        }

        return [EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$handler::class],
            containerOrAvailableServices: $services,
            extensionObjects: [
                ...$channels,
                $shops ?? DynamicMessageChannelBuilder::createRoundRobin('shops', ['a', 'b', 'c']),
                DynamicMessageChannelBuilder::createRoundRobin('orders', $routes),
                PollingMetadata::create('orders')->withFixedRateInMilliseconds($rate),
            ],
            licenceKey: LicenceTesting::VALID_LICENCE,
        ), $log];
    }
}

final class RecordingShopChannelBuilder implements MessageChannelBuilder
{
    public function __construct(private string $name)
    {
    }

    public function getMessageChannelName(): string
    {
        return $this->name;
    }

    public function isPollable(): bool
    {
        return true;
    }

    public function isStreamingChannel(): bool
    {
        return false;
    }

    public function compile($builder): Definition
    {
        return new Definition(RecordingShopChannel::class, [$this->name, new Reference('recording.log')]);
    }
}

final class RecordingShopChannel implements PollableChannel
{
    public function __construct(private string $name, private object $log)
    {
    }

    public function send(Message $message): void
    {
    }

    public function receiveWithTimeout(PollingMetadata $pollingMetadata): ?Message
    {
        $this->log->endpoints[] = [$pollingMetadata->getEndpointId(), $pollingMetadata->fixedRateInMilliseconds];

        return $this->receive();
    }

    public function receive(): ?Message
    {
        $this->log->polls[] = $this->name;
        $action = $this->log->duringNextPoll;
        $this->log->duringNextPoll = null;
        if ($action !== null) {
            $action();
        }

        return null;
    }

    public function onConsumerStop(): void
    {
        $this->log->stops[] = $this->name;
        if (in_array(needle: $this->name, haystack: $this->log->failures, strict: true)) {
            throw new RuntimeException($this->name);
        }
    }

    public function __toString(): string
    {
        return $this->name;
    }
}
