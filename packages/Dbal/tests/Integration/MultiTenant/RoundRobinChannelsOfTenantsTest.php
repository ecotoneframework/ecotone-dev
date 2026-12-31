<?php

declare(strict_types=1);

namespace Test\Ecotone\Dbal\Integration\MultiTenant;

use Closure;
use DateTimeImmutable;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\InternalHandler;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\Dbal\ExtensionObject\DbalBackedMessageChannelBuilder;
use Ecotone\Api\Dbal\ExtensionObject\MultiTenantConfiguration;
use Ecotone\Api\ExtensionObject\DynamicMessageChannelBuilder;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Test\LicenceTesting;
use Fiber;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\Uid\Uuid;
use Test\Ecotone\Dbal\DbalMessagingTestCase;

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
final class RoundRobinChannelsOfTenantsTest extends DbalMessagingTestCase
{
    private const DATABASE_OF_TENANT_C = '/ecotone_round_robin_tenant_c_';

    private string $databaseOfTenantC;

    public function setUp(): void
    {
        parent::setUp();

        $this->databaseOfTenantC = sys_get_temp_dir() . self::DATABASE_OF_TENANT_C . Uuid::v7()->toBase58() . '.db';
    }

    public function tearDown(): void
    {
        parent::tearDown();

        if (file_exists($this->databaseOfTenantC)) {
            unlink($this->databaseOfTenantC);
        }
    }

    public static function channelsReceivedInTurn(): iterable
    {
        $laneMapping = static fn (array $lanes): array => array_combine($lanes, $lanes);

        yield 'round robin' => [static fn (array $lanes): DynamicMessageChannelBuilder => DynamicMessageChannelBuilder::createRoundRobin('orders', $lanes)->withHeaderSendingStrategy('lane', $laneMapping($lanes))];
        yield 'round robin with different channels' => [static fn (array $lanes): DynamicMessageChannelBuilder => DynamicMessageChannelBuilder::createRoundRobinWithDifferentChannels(thisMessageChannelName: 'orders', sendingChannelNames: $lanes, receivingChannelNames: $lanes)->withHeaderSendingStrategy('lane', $laneMapping($lanes))];
        yield 'throttling' => [static fn (array $lanes): DynamicMessageChannelBuilder => DynamicMessageChannelBuilder::createThrottlingStrategy(thisMessageChannelName: 'orders', requestChannelName: 'lane.isServed', channelNames: $lanes)->withHeaderSendingStrategy('lane', $laneMapping($lanes))];
        yield 'header based' => [static fn (array $lanes): DynamicMessageChannelBuilder => DynamicMessageChannelBuilder::createWithHeaderBasedStrategy(thisMessageChannelName: 'orders', headerName: 'lane', headerMapping: $laneMapping($lanes))];
    }

    #[DataProvider('channelsReceivedInTurn')]
    public function test_every_channel_of_every_tenant_is_polled_in_turn(Closure $orders): void
    {
        $ecotone = $this->bootstrapOrders(tenants: ['tenant_a', 'tenant_b'], orders: $orders(['one', 'two']), lanes: ['one', 'two']);
        $this->placeOrderInEveryLane(ecotone: $ecotone, tenants: ['tenant_a', 'tenant_b'], lanes: ['one', 'two']);

        $this->assertSame(
            [['tenant_a/one'], ['tenant_b/one'], ['tenant_a/two'], ['tenant_b/two']],
            $this->ordersHandledByEachPoll($ecotone, polls: 4),
        );
    }

    public function test_three_tenants_with_two_channels_are_polled_evenly(): void
    {
        $tenants = ['tenant_a', 'tenant_b', 'tenant_c'];
        $ecotone = $this->bootstrapOrders(tenants: $tenants, orders: self::roundRobin(['one', 'two']), lanes: ['one', 'two']);
        $this->placeOrderInEveryLane(ecotone: $ecotone, tenants: $tenants, lanes: ['one', 'two']);
        $this->placeOrderInEveryLane(ecotone: $ecotone, tenants: $tenants, lanes: ['one', 'two']);

        $cycle = [['tenant_a/one'], ['tenant_b/one'], ['tenant_c/one'], ['tenant_a/two'], ['tenant_b/two'], ['tenant_c/two']];
        $this->assertSame([...$cycle, ...$cycle], $this->ordersHandledByEachPoll($ecotone, polls: 12));
    }

    public function test_two_tenants_with_three_channels_are_polled_evenly(): void
    {
        $tenants = ['tenant_a', 'tenant_b'];
        $lanes = ['one', 'two', 'three'];
        $ecotone = $this->bootstrapOrders(tenants: $tenants, orders: self::roundRobin($lanes), lanes: $lanes);
        $this->placeOrderInEveryLane(ecotone: $ecotone, tenants: $tenants, lanes: $lanes);
        $this->placeOrderInEveryLane(ecotone: $ecotone, tenants: $tenants, lanes: $lanes);

        $cycle = [['tenant_a/one'], ['tenant_b/one'], ['tenant_a/two'], ['tenant_b/two'], ['tenant_a/three'], ['tenant_b/three']];
        $this->assertSame([...$cycle, ...$cycle], $this->ordersHandledByEachPoll($ecotone, polls: 12));
    }

    public function test_an_empty_channel_of_one_tenant_does_not_hold_up_the_others(): void
    {
        $ecotone = $this->bootstrapOrders(tenants: ['tenant_a', 'tenant_b'], orders: self::roundRobin(['one', 'two']), lanes: ['one', 'two']);
        $this->placeOrder(ecotone: $ecotone, tenant: 'tenant_b', lane: 'one');
        $this->placeOrder(ecotone: $ecotone, tenant: 'tenant_a', lane: 'two');
        $this->placeOrder(ecotone: $ecotone, tenant: 'tenant_b', lane: 'two');

        $this->assertSame(
            [[], ['tenant_b/one'], ['tenant_a/two'], ['tenant_b/two']],
            $this->ordersHandledByEachPoll($ecotone, polls: 4),
        );
    }

    public function test_a_failed_poll_takes_only_its_own_place_in_the_cycle(): void
    {
        $ecotone = $this->bootstrapOrders(
            tenants: ['tenant_a', 'tenant_b'],
            orders: DynamicMessageChannelBuilder::createThrottlingStrategy(thisMessageChannelName: 'orders', requestChannelName: 'lane.isServed', channelNames: ['one', 'two'])->withHeaderSendingStrategy('lane', ['one' => 'one', 'two' => 'two']),
            lanes: ['one', 'two'],
        );
        $this->placeOrderInEveryLane(ecotone: $ecotone, tenants: ['tenant_a', 'tenant_b'], lanes: ['one', 'two']);
        $ecotone->sendCommandWithRouting('lane.failNextDecision', metadata: ['tenant' => 'tenant_a']);

        try {
            $this->ordersHandledByEachPoll($ecotone, polls: 1);
            $this->fail();
        } catch (RuntimeException $exception) {
            $this->assertSame('Lane cannot be decided', $exception->getMessage());
        }

        $this->assertSame(
            [['tenant_b/one'], ['tenant_a/two'], ['tenant_b/two'], ['tenant_a/one']],
            $this->ordersHandledByEachPoll($ecotone, polls: 4),
        );
    }

    public function test_a_poll_keeps_its_tenant_while_another_execution_polls_for_the_next_one(): void
    {
        $ecotone = $this->bootstrapOrders(
            tenants: ['tenant_a', 'tenant_b'],
            orders: DynamicMessageChannelBuilder::createThrottlingStrategy(thisMessageChannelName: 'orders', requestChannelName: 'lane.isServed', channelNames: ['lanes'])->withHeaderSendingStrategy(headerName: 'area', headerMapping: [], defaultChannelName: 'lanes'),
            lanes: ['one', 'two'],
            innerChannels: [DynamicMessageChannelBuilder::createRoundRobin('lanes', ['one', 'two'])->withHeaderSendingStrategy('lane', ['one' => 'one', 'two' => 'two'])],
        );
        $this->placeOrderInEveryLane(ecotone: $ecotone, tenants: ['tenant_a', 'tenant_b'], lanes: ['one', 'two']);
        $this->assertSame([['tenant_a/one'], ['tenant_b/one']], $this->ordersHandledByEachPoll($ecotone, polls: 2));
        $ecotone->sendCommandWithRouting('lane.suspendNextDecision', metadata: ['tenant' => 'tenant_a']);

        $suspended = new Fiber(fn (): array => $this->ordersHandledByEachPoll($ecotone, polls: 1));
        $suspended->start();
        $handledMeanwhile = $this->ordersHandledByEachPoll($ecotone, polls: 1);
        $suspended->resume();

        $this->assertSame([['tenant_b/two']], $handledMeanwhile);
        $this->assertSame([['tenant_a/two']], $suspended->getReturn());
    }

    public function test_without_tenants_channels_are_polled_one_after_another(): void
    {
        $ecotone = $this->bootstrapOrders(tenants: [], orders: self::roundRobin(['one', 'two']), lanes: ['one', 'two']);
        foreach (['one', 'two', 'one', 'two'] as $lane) {
            $ecotone->sendCommandWithRouting('order.place', 'shop/' . $lane, metadata: ['lane' => $lane]);
        }

        $this->assertSame(
            [['shop/one'], ['shop/two'], ['shop/one'], ['shop/two']],
            $this->ordersHandledByEachPoll($ecotone, polls: 4),
        );
    }

    private static function roundRobin(array $lanes): DynamicMessageChannelBuilder
    {
        return DynamicMessageChannelBuilder::createRoundRobin('orders', $lanes)->withHeaderSendingStrategy('lane', array_combine($lanes, $lanes));
    }

    private function placeOrderInEveryLane(FlowTestSupport $ecotone, array $tenants, array $lanes): void
    {
        foreach ($tenants as $tenant) {
            foreach ($lanes as $lane) {
                $this->placeOrder(ecotone: $ecotone, tenant: $tenant, lane: $lane);
            }
        }
    }

    private function placeOrder(FlowTestSupport $ecotone, string $tenant, string $lane): void
    {
        $ecotone->sendCommandWithRouting('order.place', $tenant . '/' . $lane, metadata: ['tenant' => $tenant, 'lane' => $lane]);
    }

    private function ordersHandledByEachPoll(FlowTestSupport $ecotone, int $polls): array
    {
        $handled = [];
        for ($poll = 1; $poll <= $polls; $poll++) {
            $ecotone->run('orders', ExecutionPollingMetadata::createWithDefaults()->withExecutionAmountLimit(1)->withExecutionTimeLimitInMilliseconds(1000));
            $handled[] = $ecotone->sendQueryWithRouting('order.takeHandled', metadata: ['tenant' => 'tenant_a']);
        }

        return $handled;
    }

    private function bootstrapOrders(array $tenants, DynamicMessageChannelBuilder $orders, array $lanes, array $innerChannels = []): FlowTestSupport
    {
        $handler = new class () {
            private array $handled = [];
            private bool $failsNextDecision = false;
            private bool $suspendsNextDecision = false;

            #[Asynchronous('orders')]
            #[CommandHandler('order.place', endpointId: 'order.place.endpoint')]
            public function place(string $order): void
            {
                $this->handled[] = $order;
            }

            #[QueryHandler('order.takeHandled')]
            public function takeHandled(): array
            {
                $handled = $this->handled;
                $this->handled = [];

                return $handled;
            }

            #[CommandHandler('lane.failNextDecision')]
            public function failNextDecision(): void
            {
                $this->failsNextDecision = true;
            }

            #[CommandHandler('lane.suspendNextDecision')]
            public function suspendNextDecision(): void
            {
                $this->suspendsNextDecision = true;
            }

            #[InternalHandler('lane.isServed')]
            public function isServed(): bool
            {
                if ($this->suspendsNextDecision) {
                    $this->suspendsNextDecision = false;
                    Fiber::suspend();
                }
                if ($this->failsNextDecision) {
                    $this->failsNextDecision = false;

                    throw new RuntimeException('Lane cannot be decided');
                }

                return true;
            }
        };

        $connections = $tenants === []
            ? [DbalConnectionFactory::class => $this->getConnectionFactory()]
            : [
                'tenant_a_connection' => $this->connectionForTenantA(),
                'tenant_b_connection' => $this->connectionForTenantB(),
                'tenant_c_connection' => new DbalConnectionFactory('sqlite:///' . $this->databaseOfTenantC),
            ];

        return $this->bootstrapFlowTesting(
            classesToResolve: [$handler::class],
            containerOrAvailableServices: [$handler, ...$connections],
            extensionObjects: [
                $orders,
                ...$innerChannels,
                ...array_map(static fn (string $lane) => DbalBackedMessageChannelBuilder::create($lane)->withReceiveTimeout(1), $lanes),
                ...($tenants === [] ? [] : [MultiTenantConfiguration::create(
                    tenantHeaderName: 'tenant',
                    tenantToConnectionMapping: array_combine($tenants, array_map(static fn (string $tenant): string => $tenant . '_connection', $tenants)),
                )]),
            ],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
            initialTime: new DateTimeImmutable('2026-01-01 00:00:00'),
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }
}
