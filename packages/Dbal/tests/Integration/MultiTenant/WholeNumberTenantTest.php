<?php

declare(strict_types=1);

namespace Test\Ecotone\Dbal\Integration\MultiTenant;

use Ecotone\Api\Attribute\Around;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Distributed;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\Attribute\Reference;
use Ecotone\Api\Dbal\ErrorCode\DatabaseErrorCode;
use Ecotone\Api\Dbal\ExtensionObject\DbalBackedMessageChannelBuilder;
use Ecotone\Api\Dbal\ExtensionObject\MultiTenantConfiguration;
use Ecotone\Api\Dbal\MultiTenantConnectionFactory;
use Ecotone\Api\ExtensionObject\DistributedServiceMap;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\MessageChannelBuilder;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\Gateway\DistributedBus;
use Ecotone\Api\Interceptor\MethodInvocation;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Test\LicenceTesting;
use Exception;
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
final class WholeNumberTenantTest extends DbalMessagingTestCase
{
    public static function sends(): iterable
    {
        yield 'command bus' => [static fn (FlowTestSupport $shop, mixed $tenant) => $shop->sendCommandWithRouting(routingKey: 'order.place', command: 'milk', metadata: ['tenant' => $tenant])];
        yield 'command bus with an asynchronous handler' => [static fn (FlowTestSupport $shop, mixed $tenant) => $shop->sendCommandWithRouting(routingKey: 'order.placeLater', command: 'milk', metadata: ['tenant' => $tenant])];
        yield 'event bus' => [static fn (FlowTestSupport $shop, mixed $tenant) => $shop->publishEventWithRouting(routingKey: 'order.wasPlaced', event: 'milk', metadata: ['tenant' => $tenant])];
        yield 'query bus' => [static fn (FlowTestSupport $shop, mixed $tenant) => $shop->sendQueryWithRouting(routingKey: 'order.find', query: 'milk', metadata: ['tenant' => $tenant])];
        yield 'distributed bus' => [static fn (FlowTestSupport $shop, mixed $tenant) => $shop->getDistributedBus()->sendCommand(targetServiceName: 'shop', routingKey: 'order.place', command: 'milk', metadata: ['tenant' => $tenant])];
    }

    #[DataProvider('sends')]
    public function test_tenant_given_as_a_whole_number_is_the_tenant_with_that_text(callable $send): void
    {
        [$shop, $orders] = $this->shop(['1' => 'tenant_a_connection', '2' => 'tenant_b_connection']);

        $send($shop, 2);
        $shop->run('orders', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        $this->assertSame([['milk', '2']], $orders->handled);
    }

    public static function sendsWithTenantsOfOtherTypes(): iterable
    {
        foreach (self::sends() as $name => [$send]) {
            yield "{$name}, decimal number" => [$send, 1.5, 'float'];
            yield "{$name}, boolean" => [$send, true, 'bool'];
            yield "{$name}, list" => [$send, ['secret'], 'array'];
        }
    }

    #[DataProvider('sendsWithTenantsOfOtherTypes')]
    public function test_tenant_of_another_type_is_refused(callable $send, mixed $tenant, string $type): void
    {
        [$shop, $orders] = $this->shop(['1' => 'tenant_a_connection', '2' => 'tenant_b_connection']);
        $refusal = null;

        try {
            $send($shop, $tenant);
        } catch (Exception $exception) {
            $refusal = $exception;
        }

        $this->assertSame(DatabaseErrorCode::MultiTenantHeaderInvalid->value, $refusal?->getCode());
        $this->assertSame(
            "The tenant in the `tenant` header is of type {$type}, so no database connection can be chosen by it. Give it as text or as a whole number, the way it is a key of `tenantToConnectionMapping` in MultiTenantConfiguration, for example `metadata: ['tenant' => 'tenant_a']`, or `targetTenant: 'tenant_a'` when the message comes over the Distributed Bus.",
            $refusal->getMessage(),
        );
        $this->assertSame([], $orders->handled);
    }

    public function test_tenant_of_another_type_is_active_and_refused_only_when_it_is_asked_for(): void
    {
        $observer = new class () {
            public ?bool $hasActiveTenant = null;
            public ?int $refusal = null;

            #[Around(pointcut: DistributedBus::class)]
            public function ask(MethodInvocation $invocation, #[Reference] MultiTenantConnectionFactory $tenants): mixed
            {
                $this->hasActiveTenant = $tenants->hasActiveTenant();
                try {
                    $tenants->currentActiveTenant();
                } catch (Exception $exception) {
                    $this->refusal = $exception->getCode();
                }

                return $invocation->proceed();
            }
        };
        [$shop] = $this->shop(tenantToConnectionMapping: ['1' => 'tenant_a_connection'], channel: SimpleMessageChannelBuilder::createQueueChannel('orders'), interceptors: [$observer]);

        $shop->getDistributedBus()->sendCommand(targetServiceName: 'shop', routingKey: 'order.place', command: 'milk', metadata: ['tenant' => 1.5]);

        $this->assertTrue($observer->hasActiveTenant);
        $this->assertSame(DatabaseErrorCode::MultiTenantHeaderInvalid->value, $observer->refusal);
    }

    public function test_messages_of_tenants_mapped_by_whole_numbers_are_consumed_from_the_database_of_each(): void
    {
        [$shop, $orders] = $this->shop(['1' => 'tenant_a_connection', '2' => 'tenant_b_connection']);
        $shop->sendCommandWithRouting(routingKey: 'order.placeLater', command: 'milk', metadata: ['tenant' => '1']);
        $shop->sendCommandWithRouting(routingKey: 'order.placeLater', command: 'bread', metadata: ['tenant' => '2']);

        $shop->run('orders', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        $this->assertSame([['milk', '1'], ['bread', '2']], $orders->handled);
    }

    public function test_distributed_message_reaches_the_database_of_the_tenant_mapped_by_a_whole_number(): void
    {
        [$shop, $orders] = $this->shop(['1' => 'tenant_a_connection', '2' => 'tenant_b_connection']);

        $shop->getDistributedBus()->sendCommand(targetServiceName: 'shop', routingKey: 'order.place', command: 'milk', metadata: ['tenant' => '2']);
        $shop->run('orders', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        $this->assertSame([['milk', '2']], $orders->handled);
    }

    private function shop(array $tenantToConnectionMapping, ?MessageChannelBuilder $channel = null, array $interceptors = []): array
    {
        $orders = new class () {
            public array $handled = [];

            #[Distributed]
            #[CommandHandler('order.place')]
            public function place(string $order, MultiTenantConnectionFactory $tenants): void
            {
                $this->handled[] = [$order, $tenants->currentActiveTenant()];
            }

            #[EventHandler('order.wasPlaced')]
            public function whenPlaced(string $order, MultiTenantConnectionFactory $tenants): void
            {
                $this->handled[] = [$order, $tenants->currentActiveTenant()];
            }

            #[QueryHandler('order.find')]
            public function find(string $order, MultiTenantConnectionFactory $tenants): void
            {
                $this->handled[] = [$order, $tenants->currentActiveTenant()];
            }

            #[Asynchronous('orders')]
            #[CommandHandler('order.placeLater', endpointId: 'order.placeLater.endpoint')]
            public function placeLater(string $order, MultiTenantConnectionFactory $tenants): void
            {
                $this->handled[] = [$order, $tenants->currentActiveTenant()];
            }
        };
        $shop = $this->bootstrapFlowTesting(
            classesToResolve: [$orders::class, ...array_map(static fn (object $interceptor): string => $interceptor::class, $interceptors)],
            containerOrAvailableServices: [$orders, ...$interceptors, 'tenant_a_connection' => $this->connectionForTenantA(), 'tenant_b_connection' => $this->connectionForTenantB()],
            extensionObjects: [
                $channel ?? DbalBackedMessageChannelBuilder::create('orders'),
                DistributedServiceMap::initialize()->withCommandMapping(targetServiceName: 'shop', channelName: 'orders'),
                MultiTenantConfiguration::create(tenantHeaderName: 'tenant', tenantToConnectionMapping: $tenantToConnectionMapping),
                ServiceConfiguration::createWithDefaults()->withServiceName('shop'),
            ],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
        $shop->runConsoleCommand('ecotone:migration:database:setup', ['initialize' => true]);

        return [$shop, $orders];
    }
}
