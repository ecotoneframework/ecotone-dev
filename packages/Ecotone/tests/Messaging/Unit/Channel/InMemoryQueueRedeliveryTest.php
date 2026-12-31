<?php

declare(strict_types=1);

namespace Test\Ecotone\Messaging\Unit\Channel;

use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\InternalHandler;
use Ecotone\Api\ErrorCode\MessagingErrorCode;
use Ecotone\Api\ExtensionObject\DynamicMessageChannelBuilder;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\FinalFailureStrategy;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\ExtensionObject\TestConfiguration;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Messaging\BatchMessage;
use Ecotone\Api\Tracing\TracingConfiguration;
use Ecotone\Api\Tracing\TracingLevel;
use Ecotone\Test\LicenceTesting;
use Exception;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * licence Apache-2.0
 * @internal
 */
final class InMemoryQueueRedeliveryTest extends TestCase
{
    public static function redeliveredMessages(): iterable
    {
        foreach (['resend' => FinalFailureStrategy::RESEND, 'release' => FinalFailureStrategy::RELEASE] as $name => $strategy) {
            foreach (['delayable' => true, 'by priority' => false] as $kind => $delayable) {
                yield "{$name}, a message sent alone, {$kind} queue" => [$strategy, $delayable, 'order.place'];
                yield "{$name}, a message of a batch, {$kind} queue" => [$strategy, $delayable, 'order.placeBatch'];
            }
        }
    }

    #[DataProvider('redeliveredMessages')]
    public function test_message_that_fails_more_than_once_is_put_back_until_it_is_handled(FinalFailureStrategy $strategy, bool $delayable, string $routingKey): void
    {
        [$ecotone, $orders] = $this->shop($strategy, $delayable);
        $orders->failures = ['milk' => 3];

        $ecotone->sendCommandWithRouting($routingKey, 'milk');
        $this->consume($ecotone, $routingKey);

        self::assertSame(['milk' => 4], $orders->attempts);
        self::assertSame(['milk'], $orders->handled);
    }

    #[DataProvider('redeliveredMessages')]
    public function test_message_that_always_fails_ends_at_the_requeue_limit_counted_for_each_message(FinalFailureStrategy $strategy, bool $delayable, string $routingKey): void
    {
        [$ecotone, $orders] = $this->shop($strategy, $delayable);
        $orders->failures = ['milk' => 1000, 'bread' => 1000];

        $ecotone->sendCommandWithRouting($routingKey, 'milk');
        $ecotone->sendCommandWithRouting($routingKey, 'bread');
        $this->assertRunEndsAtTheRequeueLimit($ecotone, $routingKey);
        $this->assertRunEndsAtTheRequeueLimit($ecotone, $routingKey);
        $this->consume($ecotone, $routingKey);

        self::assertSame(['milk' => 101, 'bread' => 101], $orders->attempts);
        self::assertSame([], $orders->handled);
    }

    #[DataProvider('redeliveredMessages')]
    public function test_message_that_stops_the_consumer_on_an_error_waits_for_the_next_run(FinalFailureStrategy $strategy, bool $delayable, string $routingKey): void
    {
        [$ecotone, $orders] = $this->shop($strategy, $delayable);
        $orders->failures = ['milk' => 2];
        $ecotone->sendCommandWithRouting($routingKey, 'milk');

        foreach ([1, 2] as $attempt) {
            try {
                $this->consume(ecotone: $ecotone, routingKey: $routingKey, stopOnError: true);
                self::fail('The consumer did not stop');
            } catch (RuntimeException $exception) {
                self::assertSame('Placing milk failed', $exception->getMessage());
            }
            self::assertSame(['milk' => $attempt], $orders->attempts);
        }
        $this->consume(ecotone: $ecotone, routingKey: $routingKey, stopOnError: true);

        self::assertSame(['milk'], $orders->handled);
    }

    public static function queuesReachedThroughAnotherChannel(): iterable
    {
        foreach (['delayable' => true, 'by priority' => false] as $kind => $delayable) {
            yield "{$kind} queue recorded by tracing" => [[
                SimpleMessageChannelBuilder::createQueueChannel(messageChannelName: 'batched', delayable: $delayable),
                TracingConfiguration::createWithDefaults()->withLevel(TracingLevel::Framework),
            ]];
            yield "{$kind} queue behind a dynamic channel" => [[
                DynamicMessageChannelBuilder::createRoundRobin(thisMessageChannelName: 'batched', channelNames: ['queue_of_batched']),
                SimpleMessageChannelBuilder::createQueueChannel(messageChannelName: 'queue_of_batched', delayable: $delayable),
            ]];
        }
    }

    #[DataProvider('queuesReachedThroughAnotherChannel')]
    public function test_failed_message_of_a_batch_is_put_back_on_a_queue_reached_through_another_channel(array $batchedChannel): void
    {
        [$ecotone, $orders] = $this->shop(strategy: FinalFailureStrategy::RESEND, batchedChannel: $batchedChannel);
        $orders->failures = ['milk' => 3];

        $ecotone->sendCommandWithRouting('order.placeBatch', 'milk');
        $this->consume($ecotone, 'order.placeBatch');

        self::assertSame(['milk' => 4], $orders->attempts);
        self::assertSame(['milk'], $orders->handled);
    }

    public static function routingKeys(): iterable
    {
        yield 'a message sent alone' => ['order.place'];
        yield 'a message of a batch' => ['order.placeBatch'];
    }

    #[DataProvider('routingKeys')]
    public function test_failed_message_of_a_queue_that_ignores_failures_is_not_put_back(string $routingKey): void
    {
        [$ecotone, $orders] = $this->shop(FinalFailureStrategy::IGNORE);
        $orders->failures = ['milk' => 1];

        $ecotone->sendCommandWithRouting($routingKey, 'milk');
        $this->consume($ecotone, $routingKey);
        $this->consume($ecotone, $routingKey);

        self::assertSame(['milk' => 1], $orders->attempts);
    }

    #[DataProvider('routingKeys')]
    public function test_failed_message_taken_by_an_error_channel_is_not_put_back(string $routingKey): void
    {
        [$ecotone, $orders] = $this->shop(FinalFailureStrategy::RESEND, errorChannel: 'errors');
        $orders->failures = ['milk' => 1000];

        $ecotone->sendCommandWithRouting($routingKey, 'milk');
        $this->consume($ecotone, $routingKey);

        self::assertSame(['milk' => 1], $orders->attempts);
    }

    private function assertRunEndsAtTheRequeueLimit(FlowTestSupport $ecotone, string $routingKey): void
    {
        $failure = null;
        try {
            $this->consume($ecotone, $routingKey);
        } catch (Exception $exception) {
            $failure = $exception;
        }

        self::assertSame(MessagingErrorCode::ChannelRequeueLoopDetected->value, $failure?->getCode());
        self::assertSame('Requeue loop was detected', $failure->getMessage());
    }

    private function consume(FlowTestSupport $ecotone, string $routingKey, bool $stopOnError = false): void
    {
        $ecotone->run($routingKey === 'order.place' ? 'orders' : 'batched.endpoint', ExecutionPollingMetadata::createWithFinishWhenNoMessages(stopOnError: $stopOnError));
    }

    private function shop(FinalFailureStrategy $strategy, bool $delayable = true, ?string $errorChannel = null, array $batchedChannel = []): array
    {
        $orders = new class () {
            public array $failures = [];
            public array $attempts = [];
            public array $handled = [];

            #[Asynchronous('orders')]
            #[CommandHandler('order.place', endpointId: 'order.place.endpoint')]
            public function place(string $order): void
            {
                $this->handle($order);
            }

            #[CommandHandler('order.placeBatch', outputChannelName: 'batched')]
            public function placeBatch(string $order): BatchMessage
            {
                return BatchMessage::constructEmpty()->append($order);
            }

            #[InternalHandler('batched', endpointId: 'batched.endpoint')]
            public function placeFromBatch(string $order): void
            {
                $this->handle($order);
            }

            private function handle(string $order): void
            {
                $this->attempts[$order] = ($this->attempts[$order] ?? 0) + 1;
                if ($this->attempts[$order] <= ($this->failures[$order] ?? 0)) {
                    throw new RuntimeException("Placing {$order} failed");
                }

                $this->handled[] = $order;
            }
        };
        $configuration = ServiceConfiguration::createWithDefaults();

        return [EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$orders::class],
            containerOrAvailableServices: [$orders],
            extensionObjects: [
                SimpleMessageChannelBuilder::createQueueChannel(messageChannelName: 'orders', delayable: $delayable, finalFailureStrategy: $strategy),
                ...($batchedChannel === [] ? [SimpleMessageChannelBuilder::createQueueChannel(messageChannelName: 'batched', delayable: $delayable, finalFailureStrategy: $strategy)] : $batchedChannel),
                SimpleMessageChannelBuilder::createQueueChannel('errors'),
                $errorChannel === null ? $configuration : $configuration->withDefaultErrorChannel($errorChannel),
            ],
            enabledModules: [],
            testConfiguration: TestConfiguration::createWithDefaults()->withDefaultInstantRetries(false),
            licenceKey: LicenceTesting::VALID_LICENCE,
        ), $orders];
    }
}
