<?php

declare(strict_types=1);

namespace Test\Ecotone\Laravel\Application\Execution;

use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Deduplicated;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\Attribute\WithoutDatabaseTransaction;
use Ecotone\Api\Dbal\ExtensionObject\DbalConfiguration;
use Ecotone\Api\ExtensionObject\InstantRetryConfiguration;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\Laravel\LaravelConnectionReference;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Messaging\MessageHeaders;
use Illuminate\Foundation\Http\Kernel;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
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

    public static function commands(): iterable
    {
        yield 'command in a savepoint of Ecotone' => ['order.store', true];
        yield 'deduplicated command in a savepoint of Ecotone' => ['order.store.deduplicated', true];
        yield 'command without a transaction of Ecotone' => ['order.store', false];
        yield 'deduplicated command without a transaction of Ecotone' => ['order.store.deduplicated', false];
    }

    #[DataProvider('commands')]
    public function test_a_command_failing_inside_a_laravel_transaction_is_attempted_once(string $routingKey, bool $transactionOnCommandBus): void
    {
        $ecotone = $this->bootstrap($transactionOnCommandBus);

        $failure = DB::transaction(fn () => $this->failureOf($ecotone, $routingKey, 'always fails'));

        self::assertSame('the order failed', $failure);
        self::assertSame(1, $ecotone->sendQueryWithRouting('order.attempts'));
        self::assertSame($transactionOnCommandBus ? [] : ['always fails'], DB::table('laravel_transaction_orders')->pluck('failure')->all());
    }

    #[DataProvider('commands')]
    public function test_a_command_that_failed_inside_a_laravel_transaction_is_handled_when_sent_again(string $routingKey, bool $transactionOnCommandBus): void
    {
        $ecotone = $this->bootstrap($transactionOnCommandBus);

        DB::beginTransaction();
        $failure = $this->failureOf($ecotone, $routingKey, 'fails once');
        $failureWhenSentAgain = $this->failureOf($ecotone, $routingKey, 'fails once');
        DB::commit();

        self::assertSame('the order failed', $failure);
        self::assertNull($failureWhenSentAgain);
        self::assertSame(2, $ecotone->sendQueryWithRouting('order.attempts'));
    }

    public function test_a_deduplicated_command_without_a_database_transaction_that_failed_inside_a_laravel_transaction_is_handled_once_when_sent_again(): void
    {
        $ecotone = $this->bootstrap(transactionOnCommandBus: true);

        DB::beginTransaction();
        $failure = $this->failureOf($ecotone, 'order.store.deduplicated.without.transaction', 'fails once');
        $attemptsOfFirstCommand = $ecotone->sendQueryWithRouting('order.attempts');
        $this->failureOf($ecotone, 'order.store.deduplicated.without.transaction', 'fails once');
        $this->failureOf($ecotone, 'order.store.deduplicated.without.transaction', 'fails once');
        DB::commit();

        self::assertSame('the order failed', $failure);
        self::assertSame(1, $attemptsOfFirstCommand);
        self::assertSame(2, $ecotone->sendQueryWithRouting('order.attempts'));
    }

    public function test_a_command_is_not_retried_inside_a_transaction_on_a_laravel_connection_registered_beside_the_default_one(): void
    {
        config(['database.connections.beside' => config('database.connections.' . config('database.default'))]);
        $ecotone = $this->bootstrap(transactionOnCommandBus: false, connections: [LaravelConnectionReference::create('beside', 'beside')]);

        $failure = DB::connection('beside')->transaction(fn () => $this->failureOf($ecotone, 'order.store', 'fails once'));

        self::assertSame('the order failed', $failure);
        self::assertSame(1, $ecotone->sendQueryWithRouting('order.attempts'));
    }

    #[DataProvider('commands')]
    public function test_a_command_after_a_laravel_transaction_ended_is_retried(string $routingKey, bool $transactionOnCommandBus): void
    {
        $ecotone = $this->bootstrap($transactionOnCommandBus);

        DB::transaction(static fn () => DB::table('laravel_transaction_orders')->count());
        $failure = $this->failureOf($ecotone, $routingKey, 'fails once');

        self::assertNull($failure);
        self::assertSame(2, $ecotone->sendQueryWithRouting('order.attempts'));
    }

    private function failureOf(FlowTestSupport $ecotone, string $routingKey, string $failure): ?string
    {
        try {
            $ecotone->sendCommandWithRouting($routingKey, $failure, metadata: [MessageHeaders::MESSAGE_ID => $this->commandId]);
        } catch (RuntimeException $exception) {
            return $exception->getMessage();
        }

        return null;
    }

    private function bootstrap(bool $transactionOnCommandBus, array $connections = []): FlowTestSupport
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
                LaravelConnectionReference::defaultConnection((string) config('database.default')),
                ...$connections,
                DbalConfiguration::createWithDefaults()->withTransactionOnCommandBus($transactionOnCommandBus),
                InstantRetryConfiguration::createWithDefaults()->withCommandBusRetry(true, 3),
            ],
            enabledModules: [ModulePackageList::LARAVEL_PACKAGE, ModulePackageList::DBAL_PACKAGE],
            pathToRootCatalog: __DIR__ . '/../../../',
        );
    }
}
