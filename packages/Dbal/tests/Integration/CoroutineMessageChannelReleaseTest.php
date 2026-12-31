<?php

declare(strict_types=1);

namespace Test\Ecotone\Dbal\Integration;

use Doctrine\DBAL\Connection;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\ChannelInterceptor;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\ConsoleCommand;
use Ecotone\Api\Attribute\DelayedRetry;
use Ecotone\Api\Attribute\InternalHandler;
use Ecotone\Api\Attribute\MessageGateway;
use Ecotone\Api\Attribute\Reference;
use Ecotone\Api\Dbal\Attribute\CurrentConnection;
use Ecotone\Api\Dbal\Attribute\DbalTransaction;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\Dbal\ExtensionObject\DbalBackedMessageChannelBuilder;
use Ecotone\Api\Dbal\ExtensionObject\DbalConfiguration;
use Ecotone\Api\Dbal\ExtensionObject\DbalDeadLetterBuilder;
use Ecotone\Api\Dbal\Gateway\DeadLetterGateway;
use Ecotone\Api\ExtensionObject\CoroutineMessageChannelBuilder;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Api\Gateway\CommandBus;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Messaging\ErrorContext;
use Ecotone\Test\CoroutineTesting;
use Ecotone\Test\LicenceTesting;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresMethod;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use RuntimeException;
use Stringable;
use Swoole\Coroutine;
use Throwable;

/**
 * licence Apache-2.0
 * @internal
 */
#[RequiresMethod(Coroutine::class, 'create')]
final class CoroutineMessageChannelReleaseTest extends TestCase
{
    #[DataProvider('databases')]
    public function test_a_message_that_fails_after_the_commit_goes_to_the_dead_letter_and_the_command_is_stored_once(string $databaseDsn): void
    {
        [$ecotone, $orders, $stored] = $this->bootstrap_orders($databaseDsn);
        $orders->refusals = [2 => PHP_INT_MAX];
        $result = null;

        CoroutineTesting::runAtOnce(static function () use ($ecotone, &$result): void {
            $result = $ecotone->getGateway(CommandBus::class)->sendWithRouting('orders.place', [1, 2, 3]);
        });

        $this->assertSame(['placed 1, 2, 3', 1, [1, 2, 3], [1, 3]], [$result, $orders->attempts, $stored(), $orders->notified]);
        $this->assertSame(['order 2 is refused'], self::failures_of($ecotone->getGateway(DeadLetterGateway::class)));
    }

    #[DataProvider('databases')]
    public function test_a_message_that_fails_after_the_commit_is_logged_without_an_error_channel_and_the_command_is_stored_once(string $databaseDsn): void
    {
        [$ecotone, $orders, $stored, $logger] = $this->bootstrap_orders($databaseDsn, [ServiceConfiguration::createWithDefaults()]);
        $orders->refusals = [2 => PHP_INT_MAX];

        CoroutineTesting::runAtOnce(static fn () => $ecotone->sendCommandWithRouting('orders.place', [1, 2, 3]));

        $this->assertSame([1, [1, 2, 3], [1, 3]], [$orders->attempts, $stored(), $orders->notified]);
        $this->assertSame([RuntimeException::class], $logger->lost);
        $this->assertSame(0, $ecotone->getGateway(DeadLetterGateway::class)->count());
    }

    #[DataProvider('databases')]
    public function test_an_interceptor_that_fails_only_once_does_not_run_the_stored_command_again(string $databaseDsn): void
    {
        [$ecotone, $orders, $stored] = $this->bootstrap_orders($databaseDsn);
        $orders->refusals = [2 => 1];

        CoroutineTesting::runAtOnce(static fn () => $ecotone->sendCommandWithRouting('orders.place', [1, 2, 3]));

        $this->assertSame([1, [1, 2, 3], [1, 3]], [$orders->attempts, $stored(), $orders->notified]);
        $this->assertSame(['order 2 is refused'], self::failures_of($ecotone->getGateway(DeadLetterGateway::class)));
    }

    #[DataProvider('databases')]
    public function test_a_message_that_fails_after_a_business_interface_stored_its_work_does_not_fail_the_call(string $databaseDsn): void
    {
        [$ecotone, $orders, $stored] = $this->bootstrap_orders($databaseDsn);
        $orders->refusals = [2 => PHP_INT_MAX];
        $result = null;

        CoroutineTesting::runAtOnce(static function () use ($ecotone, &$result): void {
            $result = $ecotone->getGateway(ReleasedOrdersGateway::class)->place([1, 2, 3]);
        });

        $this->assertSame(['placed 1, 2, 3', 1, [1, 2, 3], [1, 3]], [$result, $orders->attempts, $stored(), $orders->notified]);
        $this->assertSame(1, $ecotone->getGateway(DeadLetterGateway::class)->count());
    }

    #[DataProvider('databases')]
    public function test_a_message_that_fails_after_a_console_command_stored_its_work_does_not_fail_the_console_command(string $databaseDsn): void
    {
        [$ecotone, $orders, $stored] = $this->bootstrap_orders($databaseDsn);
        $orders->refusals = [2 => PHP_INT_MAX];

        CoroutineTesting::runAtOnce(static fn () => $ecotone->runConsoleCommand('orders.place.console', ['first' => 1]));

        $this->assertSame([1, [1, 2, 3], [1, 3]], [$orders->attempts, $stored(), $orders->notified]);
        $this->assertSame(1, $ecotone->getGateway(DeadLetterGateway::class)->count());
    }

    #[DataProvider('databases')]
    public function test_a_consumed_message_whose_handler_succeeded_is_acknowledged_and_its_delayed_retry_and_dead_letter_get_nothing(string $databaseDsn): void
    {
        [$ecotone, $orders, $stored] = $this->bootstrap_orders($databaseDsn);
        $orders->refusals = [2 => PHP_INT_MAX];
        $ecotone->sendCommandWithRouting('orders.place.async', [1, 2, 3]);
        $consume = static fn () => $ecotone->runConsoleCommand('ecotone:run', ['consumerName' => 'orders', 'finishWhenNoMessages' => true, 'coroutines' => 2]);

        $consume();
        $consume();

        $this->assertSame([1, [1, 2, 3], [1, 3]], [$orders->attempts, $stored(), $orders->notified]);
        $this->assertSame([], $orders->consumedFailures);
        $this->assertSame(['order 2 is refused'], self::failures_of($ecotone->getGateway(DeadLetterGateway::class)));
    }

    #[RequiresPhpExtension('swoole')]
    #[Group('swoole')]
    public function test_a_commit_that_fails_fails_the_command_and_sends_nothing(): void
    {
        [$ecotone, $orders, $stored] = $this->bootstrap_orders((string) (str_starts_with((string) getenv('DATABASE_DSN'), 'pgsql') ? getenv('DATABASE_DSN') : getenv('SECONDARY_DATABASE_DSN')), checkedAtTheCommit: true);
        $failure = null;

        CoroutineTesting::runAtOnce(static function () use ($ecotone, &$failure): void {
            try {
                $ecotone->sendCommandWithRouting('orders.place', [1, 1]);
            } catch (Throwable $exception) {
                $failure = $exception;
            }
        });

        $this->assertNotNull($failure);
        $this->assertSame([[], []], [$stored(), $orders->notified]);
        $this->assertSame(0, $ecotone->getGateway(DeadLetterGateway::class)->count());
    }

    public static function databases(): iterable
    {
        yield 'mysql' => [(string) getenv('DATABASE_MYSQL')];
        yield 'mariadb' => [(string) getenv('DATABASE_MARIADB')];
        if (extension_loaded('swoole')) {
            yield 'postgresql' => [(string) (str_starts_with((string) getenv('DATABASE_DSN'), 'pgsql') ? getenv('DATABASE_DSN') : getenv('SECONDARY_DATABASE_DSN'))];
        }
    }

    private static function failures_of(DeadLetterGateway $deadLetter): array
    {
        return array_map(static fn (ErrorContext $failed): string => $failed->getMessage(), $deadLetter->list(10, 0));
    }

    private function bootstrap_orders(string $databaseDsn, ?array $extensionObjects = null, bool $checkedAtTheCommit = false): array
    {
        $factory = new DbalConnectionFactory($databaseDsn);
        $connection = $factory->establishConnection();
        $connection->executeStatement('DROP TABLE IF EXISTS coroutine_channel_released_orders');
        $connection->executeStatement('CREATE TABLE coroutine_channel_released_orders (id INTEGER' . ($checkedAtTheCommit ? ', UNIQUE (id) DEFERRABLE INITIALLY DEFERRED' : '') . ')');
        $logger = new class () extends AbstractLogger {
            public array $lost = [];

            public function log($level, Stringable|string $message, array $context = []): void
            {
                if (str_contains((string) $message, 'lost a message')) {
                    $this->lost[] = $context['exception_class'];
                }
            }
        };
        $orders = new class () {
            public array $refusals = [];
            public int $attempts = 0;
            public int $checked = 0;
            public array $notified = [];
            public array $consumedFailures = [];

            #[CommandHandler('orders.place')]
            public function place(array $orders, #[CurrentConnection] Connection $connection, #[Reference] CommandBus $bus): string
            {
                $this->attempts++;
                foreach ($orders as $order) {
                    $connection->insert('coroutine_channel_released_orders', ['id' => $order]);
                    $bus->sendWithRouting('order.notify', $order);
                }

                return 'placed ' . implode(', ', $orders);
            }

            #[InternalHandler('orders.place.gateway')]
            public function place_through_gateway(array $orders, #[CurrentConnection] Connection $connection, #[Reference] CommandBus $bus): string
            {
                return $this->place(orders: $orders, connection: $connection, bus: $bus);
            }

            #[ConsoleCommand('orders.place.console')]
            public function place_console(int $first, #[CurrentConnection] Connection $connection, #[Reference] CommandBus $bus): void
            {
                $this->place(orders: range($first, $first + 2), connection: $connection, bus: $bus);
            }

            #[Asynchronous('orders', asynchronousExecution: [new DelayedRetry(initialDelayInMilliseconds: 1, maxRetries: 1, deadLetterChannel: 'consumed_failures')])]
            #[CommandHandler('orders.place.async', endpointId: 'orders.place.async.endpoint')]
            public function place_asynchronously(array $orders, #[CurrentConnection] Connection $connection, #[Reference] CommandBus $bus): void
            {
                $this->place(orders: $orders, connection: $connection, bus: $bus);
            }

            #[InternalHandler('consumed_failures')]
            public function consumed_failure(array $orders): void
            {
                $this->consumedFailures[] = $orders;
            }

            #[ChannelInterceptor('async')]
            public function check(int $order): void
            {
                $this->checked++;
                if (($this->refusals[$order] ?? 0) > 0) {
                    $this->refusals[$order]--;
                    throw new RuntimeException("order {$order} is refused");
                }
            }

            #[Asynchronous('async')]
            #[CommandHandler('order.notify', endpointId: 'order.notify.endpoint')]
            public function notify(int $order): void
            {
                $this->notified[] = $order;
                sort($this->notified);
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [ReleasedOrdersGateway::class],
            containerOrAvailableServices: [$orders, 'logger' => $logger, DbalConnectionFactory::class => $factory],
            extensionObjects: [
                CoroutineMessageChannelBuilder::create('async'),
                DbalBackedMessageChannelBuilder::create('orders')->withReceiveTimeout(1),
                DbalConfiguration::createWithDefaults(),
                ...($extensionObjects ?? [ServiceConfiguration::createWithDefaults()->withDefaultErrorChannel(DbalDeadLetterBuilder::STORE_CHANNEL)]),
            ],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
        $ecotone->getGateway(DeadLetterGateway::class)->deleteAll();

        return [$ecotone, $orders, static fn (): array => array_map('intval', $factory->establishConnection()->fetchFirstColumn('SELECT id FROM coroutine_channel_released_orders ORDER BY id')), $logger];
    }
}

interface ReleasedOrdersGateway
{
    #[DbalTransaction]
    #[MessageGateway('orders.place.gateway')]
    public function place(array $orders): string;
}
