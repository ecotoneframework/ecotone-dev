<?php

declare(strict_types=1);

namespace Test\Ecotone\Dbal\Integration;

use DateTimeImmutable;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Delayed;
use Ecotone\Api\Attribute\OnConsumerStop;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\Attribute\Reference;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\Dbal\ExtensionObject\DbalBackedMessageChannelBuilder;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\Gateway\EcotoneClockInterface;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Test\Ecotone\Dbal\DbalMessagingTestCase;

/**
 * licence Apache-2.0
 * @internal
 */
final class IdlePollingWaitTest extends DbalMessagingTestCase
{
    public function test_an_idle_consumer_waits_longer_before_each_next_receive(): void
    {
        $ecotone = $this->bootstrap();
        $ecotone->sendCommandWithRouting('register.in_1000', 'delayed');

        $ecotone->run('async', $this->consumingUntilHandled(1));

        $this->assertSame(['delayed', 'stopped at 00:00:01.200'], $ecotone->sendQueryWithRouting('consumer.log'));
    }

    public function test_an_idle_consumer_started_from_the_console_waits_longer_before_each_next_receive(): void
    {
        $ecotone = $this->bootstrap();
        $ecotone->sendCommandWithRouting('register.in_1000', 'delayed');

        $ecotone->runConsoleCommand('ecotone:run', ['consumerName' => 'async', 'handledMessageLimit' => 1, 'executionTimeLimit' => 60_000]);

        $this->assertSame(['delayed', 'stopped at 00:00:01.200'], $ecotone->sendQueryWithRouting('consumer.log'));
    }

    public function test_the_wait_of_an_idle_consumer_stops_growing_at_two_point_seven_seconds(): void
    {
        $ecotone = $this->bootstrap();
        $ecotone->sendCommandWithRouting('register.in_5000', 'delayed');

        $ecotone->run('async', $this->consumingUntilHandled(1));

        $this->assertSame(['delayed', 'stopped at 00:00:06.600'], $ecotone->sendQueryWithRouting('consumer.log'));
    }

    public function test_a_handled_message_brings_the_wait_back_to_the_shortest_one(): void
    {
        $ecotone = $this->bootstrap();
        $ecotone->sendCommandWithRouting('register.in_1000', 'first');
        $ecotone->sendCommandWithRouting('register.in_4000', 'second');

        $ecotone->run('async', $this->consumingUntilHandled(2));

        $this->assertSame(['first', 'second', 'stopped at 00:00:05.100'], $ecotone->sendQueryWithRouting('consumer.log'));
    }

    private function consumingUntilHandled(int $messages): ExecutionPollingMetadata
    {
        return ExecutionPollingMetadata::createWithDefaults()
            ->withHandledMessageLimit($messages)
            ->withExecutionTimeLimitInMilliseconds(60_000)
            ->withFinishWhenNoMessages(false);
    }

    private function bootstrap(): FlowTestSupport
    {
        $consumer = new class () {
            private array $log = [];

            #[Delayed(milliseconds: 1000)]
            #[Asynchronous('async')]
            #[CommandHandler('register.in_1000', endpointId: 'register.in_1000.endpoint')]
            public function registerIn1000(string $name): void
            {
                $this->log[] = $name;
            }

            #[Delayed(milliseconds: 4000)]
            #[Asynchronous('async')]
            #[CommandHandler('register.in_4000', endpointId: 'register.in_4000.endpoint')]
            public function registerIn4000(string $name): void
            {
                $this->log[] = $name;
            }

            #[Delayed(milliseconds: 5000)]
            #[Asynchronous('async')]
            #[CommandHandler('register.in_5000', endpointId: 'register.in_5000.endpoint')]
            public function registerIn5000(string $name): void
            {
                $this->log[] = $name;
            }

            #[OnConsumerStop]
            public function stopped(string $endpointId, #[Reference] EcotoneClockInterface $clock): void
            {
                $this->log[] = 'stopped at ' . $clock->now()->format('H:i:s.v');
            }

            #[QueryHandler('consumer.log')]
            public function log(): array
            {
                return $this->log;
            }
        };

        return $this->bootstrapFlowTesting(
            classesToResolve: [$consumer::class],
            containerOrAvailableServices: [$consumer, DbalConnectionFactory::class => $this->getConnectionFactory()],
            extensionObjects: [DbalBackedMessageChannelBuilder::create('async')->withReceiveTimeout(100)],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
            initialTime: new DateTimeImmutable('2026-01-01 00:00:00'),
        );
    }
}
