<?php

declare(strict_types=1);

namespace Test\Ecotone\Dbal\Integration\MultiTenant;

use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Distributed;
use Ecotone\Api\Dbal\ExtensionObject\DbalBackedMessageChannelBuilder;
use Ecotone\Api\Dbal\ExtensionObject\MultiTenantConfiguration;
use Ecotone\Api\Dbal\MultiTenantConnectionFactory;
use Ecotone\Api\ExtensionObject\DistributedServiceMap;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Test\LicenceTesting;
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

    private function shop(array $tenantToConnectionMapping): array
    {
        $orders = new class () {
            public array $handled = [];

            #[Distributed]
            #[CommandHandler('order.place')]
            public function place(string $order, MultiTenantConnectionFactory $tenants): void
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
            classesToResolve: [$orders::class],
            containerOrAvailableServices: [$orders, 'tenant_a_connection' => $this->connectionForTenantA(), 'tenant_b_connection' => $this->connectionForTenantB()],
            extensionObjects: [
                DbalBackedMessageChannelBuilder::create('orders'),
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
