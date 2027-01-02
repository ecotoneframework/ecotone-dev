<?php

declare(strict_types=1);

namespace Test\Ecotone\Laravel\Application\Execution;

use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Deduplicated;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\Attribute\WithoutDatabaseTransaction;
use Ecotone\Api\Dbal\ExtensionObject\DbalConfiguration;
use Ecotone\Api\Dbal\ExtensionObject\MultiTenantConfiguration;
use Ecotone\Api\ExtensionObject\InstantRetryConfiguration;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\Laravel\LaravelConnectionReference;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Test\LicenceTesting;
use Illuminate\Foundation\Http\Kernel;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Uid\Uuid;
use Test\Ecotone\Laravel\RestoresLaravelHandlers;

/**
 * licence Apache-2.0
 * @internal
 */
final class CommandInsideLaravelTransactionTest extends TestCase
{
    use RestoresLaravelHandlers;

    private string $commandId;

    protected function setUp(): void
    {
        $app = require __DIR__ . '/../bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();
        DB::statement('DROP TABLE IF EXISTS laravel_transaction_orders');
        DB::statement('CREATE TABLE laravel_transaction_orders (failure VARCHAR(255))');
        $this->commandId = Uuid::v7()->toRfc4122();
    }

    protected function tearDown(): void
    {
        DB::connection()->disconnect();
    }

    #[TestWith(['order.store', true])]
    #[TestWith(['order.store.deduplicated', true])]
    #[TestWith(['order.store', false])]
    #[TestWith(['order.store.deduplicated', false])]
    public function test_a_command_failing_inside_a_laravel_transaction_is_attempted_once(string $routingKey, bool $transactionOnCommandBus): void
    {
        $ecotone = $this->bootstrap($transactionOnCommandBus);

        $failure = DB::transaction(fn () => $this->failureOf($ecotone, routingKey: $routingKey, failure: 'always fails'));

        self::assertSame('the order failed', $failure);
        self::assertSame(1, $ecotone->sendQueryWithRouting('order.attempts'));
        self::assertSame($transactionOnCommandBus ? [] : ['always fails'], DB::table('laravel_transaction_orders')->pluck('failure')->all());
    }

    #[TestWith(['order.store', true])]
    #[TestWith(['order.store.deduplicated', true])]
    #[TestWith(['order.store', false])]
    #[TestWith(['order.store.deduplicated', false])]
    public function test_resending_after_catching_the_failure_inside_a_laravel_transaction(string $routingKey, bool $transactionOnCommandBus): void
    {
        $ecotone = $this->bootstrap($transactionOnCommandBus);

        DB::beginTransaction();
        $failure = $this->failureOf($ecotone, routingKey: $routingKey, failure: 'fails once');
        $failureWhenSentAgain = $this->failureOf($ecotone, routingKey: $routingKey, failure: 'fails once');
        DB::commit();

        self::assertSame('the order failed', $failure);
        self::assertNull($failureWhenSentAgain);
        self::assertSame(2, $ecotone->sendQueryWithRouting('order.attempts'));
        self::assertSame($transactionOnCommandBus ? 1 : 2, DB::table('laravel_transaction_orders')->count());
    }

    #[TestWith([true, 1])]
    #[TestWith([false, 2])]
    public function test_resending_a_deduplicated_command_without_a_bus_transaction_after_a_laravel_failure(bool $rollBack, int $expectedOrders): void
    {
        $ecotone = $this->bootstrap(transactionOnCommandBus: true);

        DB::beginTransaction();
        $failure = $this->failureOf($ecotone, routingKey: 'order.store.deduplicated.without.transaction', failure: 'fails once');
        $attemptsOfFirstCommand = $ecotone->sendQueryWithRouting('order.attempts');
        if ($rollBack) {
            DB::rollBack();
            DB::beginTransaction();
        }

        $this->failureOf($ecotone, routingKey: 'order.store.deduplicated.without.transaction', failure: 'fails once');
        $this->failureOf($ecotone, routingKey: 'order.store.deduplicated.without.transaction', failure: 'fails once');
        DB::commit();

        self::assertSame('the order failed', $failure);
        self::assertSame(1, $attemptsOfFirstCommand);
        self::assertSame(2, $ecotone->sendQueryWithRouting('order.attempts'));
        self::assertSame($expectedOrders, DB::table('laravel_transaction_orders')->count());
    }

    public function test_a_command_is_not_retried_inside_a_transaction_on_a_laravel_connection_registered_beside_the_default_one(): void
    {
        config(['database.connections.beside' => config('database.connections.' . config('database.default'))]);
        $ecotone = $this->bootstrap(transactionOnCommandBus: false, connections: [LaravelConnectionReference::create('beside', 'beside')]);

        $failure = DB::connection('beside')->transaction(fn () => $this->failureOf($ecotone, routingKey: 'order.store', failure: 'fails once'));

        self::assertSame('the order failed', $failure);
        self::assertSame(1, $ecotone->sendQueryWithRouting('order.attempts'));
    }

    public function test_a_registered_laravel_connection_that_is_not_configured_does_not_stop_commands_that_do_not_use_it(): void
    {
        $ecotone = $this->bootstrap(transactionOnCommandBus: true, connections: [LaravelConnectionReference::create('other', 'other')]);

        $failure = $this->failureOf($ecotone, routingKey: 'order.store', failure: 'fails once');

        self::assertNull($failure);
        self::assertSame(2, $ecotone->sendQueryWithRouting('order.attempts'));
    }

    public function test_a_command_is_not_retried_inside_a_laravel_transaction_beside_a_registered_connection_that_is_not_configured(): void
    {
        $ecotone = $this->bootstrap(transactionOnCommandBus: true, connections: [LaravelConnectionReference::create('other', 'other')]);

        $failure = DB::transaction(fn () => $this->failureOf($ecotone, routingKey: 'order.store', failure: 'fails once'));

        self::assertSame('the order failed', $failure);
        self::assertSame(1, $ecotone->sendQueryWithRouting('order.attempts'));
    }

    #[TestWith(['order.store', true])]
    #[TestWith(['order.store.deduplicated', true])]
    #[TestWith(['order.store', false])]
    #[TestWith(['order.store.deduplicated', false])]
    public function test_a_command_of_a_tenant_is_retried_in_its_own_transaction_and_attempted_once_inside_a_laravel_transaction_of_that_tenant(string $routingKey, bool $transactionOnCommandBus): void
    {
        $connection = config('database.connections.' . config('database.default'));
        config(['database.connections.first_tenant' => $connection, 'database.connections.second_tenant' => $connection]);
        $ecotone = $this->bootstrap(
            transactionOnCommandBus: $transactionOnCommandBus,
            connections: [MultiTenantConfiguration::create('tenant', ['first' => LaravelConnectionReference::create('first_tenant'), 'second' => LaravelConnectionReference::create('second_tenant')])],
            licenceKey: LicenceTesting::VALID_LICENCE,
            withDefaultConnection: false,
        );
        $sendOfSecondTenant = fn (): ?string => $this->failureOf($ecotone, routingKey: $routingKey, failure: 'fails once', metadata: ['tenant' => 'second']);

        $failure = DB::connection('second_tenant')->transaction($sendOfSecondTenant);
        $attemptsInsideTransaction = $ecotone->sendQueryWithRouting('order.attempts', metadata: ['tenant' => 'second']);
        $failureWhenSentAgain = $sendOfSecondTenant();

        self::assertSame('the order failed', $failure);
        self::assertSame(1, $attemptsInsideTransaction);
        self::assertNull($failureWhenSentAgain);
        self::assertSame(2, $ecotone->sendQueryWithRouting('order.attempts', metadata: ['tenant' => 'second']));
    }

    #[TestWith(['order.store', true])]
    #[TestWith(['order.store.deduplicated', true])]
    #[TestWith(['order.store', false])]
    #[TestWith(['order.store.deduplicated', false])]
    public function test_a_command_after_a_laravel_transaction_ended_is_retried(string $routingKey, bool $transactionOnCommandBus): void
    {
        $ecotone = $this->bootstrap($transactionOnCommandBus);

        DB::transaction(static fn () => DB::table('laravel_transaction_orders')->count());
        $failure = $this->failureOf($ecotone, routingKey: $routingKey, failure: 'fails once');

        self::assertNull($failure);
        self::assertSame(2, $ecotone->sendQueryWithRouting('order.attempts'));
    }

    private function failureOf(FlowTestSupport $ecotone, string $routingKey, string $failure, array $metadata = []): ?string
    {
        try {
            $ecotone->sendCommandWithRouting($routingKey, $failure, metadata: [MessageHeaders::MESSAGE_ID => $this->commandId, ...$metadata]);
        } catch (RuntimeException $exception) {
            return $exception->getMessage();
        }

        return null;
    }

    private function bootstrap(bool $transactionOnCommandBus, array $connections = [], ?string $licenceKey = null, bool $withDefaultConnection = true): FlowTestSupport
    {
        $handlers = new class () {
            private int $attempts = 0;

            #[CommandHandler('order.store', endpointId: 'order.store.endpoint')]
            public function store(string $failure): void
            {
                DB::table('laravel_transaction_orders')->insert(['failure' => $failure]);
                if (++$this->attempts === 1 || $failure === 'always fails') {
                    throw new RuntimeException('the order failed');
                }
            }

            #[Deduplicated]
            #[CommandHandler('order.store.deduplicated', endpointId: 'order.store.deduplicated.endpoint')]
            public function storeDeduplicated(string $failure): void
            {
                $this->store($failure);
            }

            #[Deduplicated]
            #[WithoutDatabaseTransaction]
            #[CommandHandler('order.store.deduplicated.without.transaction', endpointId: 'order.store.deduplicated.without.transaction.endpoint')]
            public function storeDeduplicatedWithoutTransaction(string $failure): void
            {
                $this->store($failure);
            }

            #[QueryHandler('order.attempts')]
            public function attempts(): int
            {
                return $this->attempts;
            }
        };

        return EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [],
            containerOrAvailableServices: [$handlers],
            extensionObjects: [
                ...($withDefaultConnection ? [LaravelConnectionReference::defaultConnection((string) config('database.default'))] : []),
                ...$connections,
                DbalConfiguration::createWithDefaults()->withTransactionOnCommandBus($transactionOnCommandBus),
                InstantRetryConfiguration::createWithDefaults()->withCommandBusRetry(true, 3),
            ],
            enabledModules: [ModulePackageList::LARAVEL_PACKAGE, ModulePackageList::DBAL_PACKAGE],
            pathToRootCatalog: __DIR__ . '/../../../',
            licenceKey: $licenceKey,
        );
    }
}
