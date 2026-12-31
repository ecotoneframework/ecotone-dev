<?php

declare(strict_types=1);

namespace Test\Ecotone\Dbal\Integration\MultiTenant;

use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Headers;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\Dbal\ExtensionObject\DbalBackedMessageChannelBuilder;
use Ecotone\Api\Dbal\ExtensionObject\MultiTenantConfiguration;
use Ecotone\Api\Dbal\MultiTenantConnectionFactory;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\Gateway\CommandBus;
use Ecotone\Test\CoroutineTesting;
use Ecotone\Test\LicenceTesting;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresMethod;
use Swoole\Coroutine;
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
#[RequiresMethod(Coroutine::class, 'create')]
final class CoroutineTenantOfReceivedMessageTest extends DbalMessagingTestCase
{
    public static function databases(): iterable
    {
        yield 'mysql' => [(string) getenv('DATABASE_MYSQL')];
        yield 'mariadb' => [(string) getenv('DATABASE_MARIADB')];
        if (extension_loaded('swoole')) {
            yield 'postgresql' => [str_starts_with((string) getenv('DATABASE_DSN'), 'pgsql') ? (string) getenv('DATABASE_DSN') : (string) getenv('SECONDARY_DATABASE_DSN')];
        }
    }

    #[DataProvider('databases')]
    public function test_coroutine_started_by_the_handler_follows_the_tenant_of_the_received_message(string $databaseDsn): void
    {
        $orders = new class () {
            public array $handled = [];

            #[Asynchronous('orders')]
            #[CommandHandler('order.place', endpointId: 'order.place.endpoint')]
            public function place(string $order, CommandBus $commandBus): void
            {
                $finished = new Coroutine\Channel(1);
                Coroutine::create(static function () use ($commandBus, $order, $finished): void {
                    try {
                        $commandBus->sendWithRouting('order.store', $order);
                    } finally {
                        $finished->push(true);
                    }
                });
                $finished->pop();
            }

            #[CommandHandler('order.store')]
            public function store(string $order, #[Headers] array $headers, ?MultiTenantConnectionFactory $tenants): void
            {
                $this->handled[] = [$order, $headers['tenant'] ?? null, $tenants?->currentActiveTenant()];
            }
        };
        $connection = (new DbalConnectionFactory($databaseDsn))->createContext()->getDbalConnection();
        self::cleanUpDbalTables($connection);
        $connection->close();
        $this->bootstrapFlowTesting(
            classesToResolve: [$orders::class],
            containerOrAvailableServices: [$orders, DbalConnectionFactory::class => new DbalConnectionFactory($databaseDsn)],
            extensionObjects: [DbalBackedMessageChannelBuilder::create('orders')],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
        )->sendCommandWithRouting('order.place', 'milk');
        $ecotone = $this->bootstrapFlowTesting(
            classesToResolve: [$orders::class],
            containerOrAvailableServices: [$orders, 'tenant_a_connection' => new DbalConnectionFactory(['dsn' => $databaseDsn, 'connection_pool_size' => 10])],
            extensionObjects: [
                DbalBackedMessageChannelBuilder::create('orders'),
                MultiTenantConfiguration::create(tenantHeaderName: 'tenant', tenantToConnectionMapping: ['tenant_a' => 'tenant_a_connection']),
            ],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
        $ecotone->runConsoleCommand('ecotone:migration:database:setup', ['initialize' => true]);

        CoroutineTesting::runAtOnce(static fn () => $ecotone->run('orders', ExecutionPollingMetadata::createWithFinishWhenNoMessages()));

        $this->assertSame([['milk', null, 'tenant_a']], $orders->handled);
    }
}
