<?php

declare(strict_types=1);

namespace Test\Ecotone\Amqp\Integration;

use Ecotone\Api\Amqp\AmqpBackedMessageChannelBuilder;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\Dbal\ErrorCode\DatabaseErrorCode;
use Ecotone\Api\Dbal\ExtensionObject\DbalConfiguration;
use Ecotone\Api\Dbal\ExtensionObject\MultiTenantConfiguration;
use Ecotone\Api\Dbal\MultiTenantConnectionFactory;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Test\LicenceTesting;
use Exception;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Uid\Uuid;
use Test\Ecotone\Amqp\AmqpMessagingTestCase;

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
final class MessageWithoutTenantFromRabbitTest extends AmqpMessagingTestCase
{
    public static function transactions(): iterable
    {
        yield 'with database transactions and deduplication' => [true];
        yield 'without database transactions and deduplication' => [false];
    }

    #[DataProvider('transactions')]
    public function test_message_without_a_tenant_is_not_handled_for_the_tenant_whose_turn_it_is(bool $transactions): void
    {
        [$ecotone, $orders] = $this->shopHoldingAMessageWithoutTenant($transactions, $this->tenants());

        $this->assertSame(DatabaseErrorCode::MultiTenantHeaderMissing->value, $this->refusalOfRun($ecotone));
        $this->assertSame([], $orders->activeTenants);
    }

    #[DataProvider('transactions')]
    public function test_default_connection_serves_a_message_without_a_tenant_only_without_transactions_and_deduplication(bool $transactions): void
    {
        [$ecotone, $orders] = $this->shopHoldingAMessageWithoutTenant($transactions, $this->tenantsWithDefaultConnection());

        $this->assertSame($transactions ? DatabaseErrorCode::MultiTenantHeaderMissing->value : null, $this->refusalOfRun($ecotone));
        $this->assertSame($transactions ? [] : [null], $orders->activeTenants);
    }

    private function refusalOfRun(FlowTestSupport $ecotone): ?int
    {
        try {
            $ecotone->run('orders', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1, executionTimeLimitInMilliseconds: 5000));
        } catch (Exception $exception) {
            return $exception->getCode();
        }

        return null;
    }

    private function shopHoldingAMessageWithoutTenant(bool $transactions, MultiTenantConfiguration $tenants): array
    {
        $orders = new class () {
            public array $activeTenants = [];

            #[Asynchronous('orders')]
            #[CommandHandler('order.place', endpointId: 'order.place.endpoint')]
            public function place(string $order, ?MultiTenantConnectionFactory $tenants): void
            {
                $this->activeTenants[] = $tenants?->hasActiveTenant() ? $tenants->currentActiveTenant() : null;
            }
        };
        $channel = AmqpBackedMessageChannelBuilder::create(channelName: 'orders', queueName: 'orders_' . Uuid::v7()->toBase58());
        $connection = new DbalConnectionFactory(getenv('DATABASE_DSN') ?: 'pgsql://ecotone:secret@localhost:5432/ecotone');

        $this->bootstrapFlowTesting(
            classesToResolve: [$orders::class],
            containerOrAvailableServices: [$orders, ...$this->getConnectionFactoryReferences()],
            extensionObjects: [$channel],
            enabledModules: [ModulePackageList::AMQP_PACKAGE],
        )->sendCommandWithRouting('order.place', 'milk');

        return [
            $this->bootstrapFlowTesting(
                classesToResolve: [$orders::class],
                containerOrAvailableServices: [$orders, ...$this->getConnectionFactoryReferences(), 'tenant_a_connection' => $connection, 'default_connection' => $connection],
                extensionObjects: [
                    $channel,
                    $tenants,
                    DbalConfiguration::createWithDefaults()->withTransactionOnAsynchronousEndpoints($transactions)->withDeduplication($transactions),
                ],
                enabledModules: [ModulePackageList::AMQP_PACKAGE, ModulePackageList::DBAL_PACKAGE],
                licenceKey: LicenceTesting::VALID_LICENCE,
            ),
            $orders,
        ];
    }

    private function tenants(): MultiTenantConfiguration
    {
        return MultiTenantConfiguration::create(tenantHeaderName: 'tenant', tenantToConnectionMapping: ['tenant_a' => 'tenant_a_connection']);
    }

    private function tenantsWithDefaultConnection(): MultiTenantConfiguration
    {
        return MultiTenantConfiguration::createWithDefaultConnection(tenantHeaderName: 'tenant', tenantToConnectionMapping: ['tenant_a' => 'tenant_a_connection'], defaultConnectionName: 'default_connection');
    }
}
