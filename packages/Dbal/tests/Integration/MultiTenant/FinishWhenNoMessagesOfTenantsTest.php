<?php

declare(strict_types=1);

namespace Test\Ecotone\Dbal\Integration\MultiTenant;

use DateTimeImmutable;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Header;
use Ecotone\Api\Attribute\InternalHandler;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\Attribute\Reference;
use Ecotone\Api\Attribute\Scheduled;
use Ecotone\Api\Dbal\Attribute\WithTenantResolver;
use Ecotone\Api\Dbal\ExtensionObject\DbalBackedMessageChannelBuilder;
use Ecotone\Api\Dbal\ExtensionObject\MultiTenantConfiguration;
use Ecotone\Api\ExtensionObject\DynamicMessageChannelBuilder;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\Gateway\CommandBus;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Test\LicenceTesting;
use PHPUnit\Framework\Attributes\DataProvider;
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
final class FinishWhenNoMessagesOfTenantsTest extends DbalMessagingTestCase
{
    public static function pairsOfTenantAndLane(): iterable
    {
        foreach (['tenant_a', 'tenant_b'] as $tenant) {
            foreach (['one', 'two'] as $lane) {
                yield $tenant . ' on ' . $lane => [$tenant, $lane];
            }
        }
    }

    public function test_an_empty_tenant_does_not_end_the_run_while_another_tenant_has_a_message(): void
    {
        $ecotone = $this->bootstrapOrders([DbalBackedMessageChannelBuilder::create('orders')->withReceiveTimeout(1)]);
        $ecotone->sendCommandWithRouting('order.place', 'milk', metadata: ['tenant' => 'tenant_b']);

        $this->runUntilNoMessages($ecotone);

        $this->assertSame(['milk'], $this->query($ecotone, 'order.handled'));
    }

    #[DataProvider('pairsOfTenantAndLane')]
    public function test_the_only_message_is_handled_whichever_tenant_and_channel_it_waits_on(string $tenant, string $lane): void
    {
        $ecotone = $this->bootstrapOrders($this->throttledLanes(['one', 'two']));
        $ecotone->sendCommandWithRouting('order.place', 'milk', metadata: ['tenant' => $tenant, 'lane' => $lane]);

        $this->runUntilNoMessages($ecotone);

        $this->assertSame(['milk'], $this->query($ecotone, 'order.handled'));
    }

    #[DataProvider('pairsOfTenantAndLane')]
    public function test_a_console_run_handles_the_only_message_whichever_tenant_and_channel_it_waits_on(string $tenant, string $lane): void
    {
        $ecotone = $this->bootstrapOrders($this->throttledLanes(['one', 'two']));
        $ecotone->sendCommandWithRouting('order.place', 'milk', metadata: ['tenant' => $tenant, 'lane' => $lane]);

        $ecotone->runConsoleCommand('ecotone:run', ['consumerName' => 'orders', 'finishWhenNoMessages' => true, 'executionTimeLimit' => 5000]);

        $this->assertSame(['milk'], $this->query($ecotone, 'order.handled'));
    }

    public function test_a_run_with_nothing_to_handle_ends_after_every_tenant_was_polled_on_every_channel(): void
    {
        $ecotone = $this->bootstrapOrders($this->throttledLanes(['one', 'two', 'three']));

        $this->runUntilNoMessages($ecotone);

        $this->assertSame(['one', 'one', 'two', 'two', 'three', 'three'], $this->query($ecotone, 'lane.decided'));
    }

    public function test_a_message_sent_while_handling_another_starts_the_cycle_again(): void
    {
        $ecotone = $this->bootstrapOrders($this->throttledLanes(['one', 'two']));
        $ecotone->sendCommandWithRouting('order.placeWithInvoice', 'milk', metadata: ['tenant' => 'tenant_b', 'lane' => 'two', 'laneOfInvoice' => 'two']);

        $this->runUntilNoMessages($ecotone);

        $this->assertSame(['milk', 'invoice of milk'], $this->query($ecotone, 'order.handled'));
        $this->assertCount(12, $this->query($ecotone, 'lane.decided'));
    }

    public static function scheduledMethods(): iterable
    {
        yield 'with a tenant resolver' => ['price.importer'];
        yield 'without a tenant resolver' => ['price.checker'];
    }

    #[DataProvider('scheduledMethods')]
    public function test_a_scheduled_method_is_called_once_whatever_the_number_of_tenants(string $endpointId): void
    {
        $ecotone = $this->bootstrapOrders([DbalBackedMessageChannelBuilder::create('orders')]);

        $this->runUntilNoMessages($ecotone, $endpointId);

        $this->assertSame([$endpointId], $this->query($ecotone, 'price.calls'));
    }

    private function throttledLanes(array $lanes): array
    {
        return [
            DynamicMessageChannelBuilder::createThrottlingStrategy(thisMessageChannelName: 'orders', requestChannelName: 'lane.isServed', channelNames: $lanes)->withHeaderSendingStrategy('lane', array_combine($lanes, $lanes)),
            ...array_map(static fn (string $lane) => DbalBackedMessageChannelBuilder::create($lane)->withReceiveTimeout(1), $lanes),
        ];
    }

    private function query(FlowTestSupport $ecotone, string $routingKey): array
    {
        return $ecotone->sendQueryWithRouting($routingKey, metadata: ['tenant' => 'tenant_a']);
    }

    private function runUntilNoMessages(FlowTestSupport $ecotone, string $endpointId = 'orders'): void
    {
        $ecotone->run($endpointId, ExecutionPollingMetadata::createWithDefaults()->withFinishWhenNoMessages(true)->withExecutionAmountLimit(50)->withExecutionTimeLimitInMilliseconds(5000));
    }

    private function bootstrapOrders(array $channels): FlowTestSupport
    {
        $orders = new class () {
            private array $handled = [];
            private array $decided = [];
            private array $calls = [];

            #[Asynchronous('orders')]
            #[CommandHandler('order.place', endpointId: 'order.place.endpoint')]
            public function place(string $order): void
            {
                $this->handled[] = $order;
            }

            #[Asynchronous('orders')]
            #[CommandHandler('order.placeWithInvoice', endpointId: 'order.placeWithInvoice.endpoint')]
            public function placeWithInvoice(string $order, #[Header('laneOfInvoice')] string $laneOfInvoice, #[Reference] CommandBus $commandBus): void
            {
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
            #[WithTenantResolver(expression: "'tenant_a'")]
            public function nextPrice(): string
            {
                $this->calls[] = 'price.importer';

                return 'price';
            }

            #[Scheduled(requestChannelName: 'price.import', endpointId: 'price.checker')]
            public function checkPrice(): ?string
            {
                $this->calls[] = 'price.checker';

                return null;
            }

            #[CommandHandler('price.import')]
            public function import(string $price): void
            {
            }

            #[QueryHandler('price.calls')]
            public function calls(): array
            {
                return $this->calls;
            }

            #[QueryHandler('lane.decided')]
            public function decided(): array
            {
                return $this->decided;
            }
        };

        return $this->bootstrapFlowTesting(
            classesToResolve: [$orders::class],
            containerOrAvailableServices: [
                $orders,
                'tenant_a_connection' => $this->connectionForTenantA(),
                'tenant_b_connection' => $this->connectionForTenantB(),
            ],
            extensionObjects: [
                ...$channels,
                MultiTenantConfiguration::create(
                    tenantHeaderName: 'tenant',
                    tenantToConnectionMapping: ['tenant_a' => 'tenant_a_connection', 'tenant_b' => 'tenant_b_connection'],
                ),
            ],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
            initialTime: new DateTimeImmutable('2026-01-01 00:00:00'),
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }
}
