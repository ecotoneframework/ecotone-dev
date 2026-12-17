<?php

declare(strict_types=1);

namespace Test\Ecotone\Dbal\Integration;

use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\InternalHandler;
use Ecotone\Api\Attribute\Reference;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\Dbal\ExtensionObject\DatabaseSetupManager;
use Ecotone\Api\Dbal\ExtensionObject\DbalBackedMessageChannelBuilder;
use Ecotone\Api\Dbal\ExtensionObject\DbalDeadLetterBuilder;
use Ecotone\Api\Dbal\Gateway\DeadLetterGateway;
use Ecotone\Api\ExtensionObject\CoroutineMessageChannelBuilder;
use Ecotone\Api\ExtensionObject\FinalFailureStrategy;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\PollingMetadata;
use Ecotone\Api\Gateway\CommandBus;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Messaging\ConfiguredMessagingSystem;
use Ecotone\Api\Messaging\ErrorMessage;
use Ecotone\Messaging\Config\ConfigurationException;
use Ecotone\Test\CoroutineTesting;
use Ecotone\Test\LicenceTesting;
use Ecotone\Test\StubLogger;
use FilesystemIterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresMethod;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use Swoole\Coroutine;
use Test\Ecotone\Dbal\DbalMessagingTestCase;
use Throwable;

/**
 * licence Apache-2.0
 * @internal
 */
final class ConsumerWithDeletedContainerCacheTest extends DbalMessagingTestCase
{
    private string $cacheDirectory;

    public function setUp(): void
    {
        parent::setUp();
        $this->cacheDirectory = sys_get_temp_dir() . '/ecotone_dbal_consumer_with_deleted_cache/' . uniqid('', true);
        set_error_handler(static fn (): bool => true, E_WARNING);
    }

    public function tearDown(): void
    {
        restore_error_handler();
        (new DeployClearingTheCache($this->cacheDirectory))->deploy();
        parent::tearDown();
    }

    public static function failure_handling(): iterable
    {
        yield 'by default' => [FinalFailureStrategy::RESEND];
        yield 'when failed messages are released' => [FinalFailureStrategy::RELEASE];
        yield 'when failed messages are ignored' => [FinalFailureStrategy::IGNORE];
    }

    #[DataProvider('failure_handling')]
    public function test_consumer_stops_when_its_cached_container_is_deleted_and_the_restarted_one_handles_the_message(FinalFailureStrategy $finalFailureStrategy): void
    {
        $logger = StubLogger::create();
        $deploy = new DeployClearingTheCache($this->cacheDirectory);
        $orders = new OrdersHandledAfterTheDeploy();
        $bootConsumer = fn (): ConfiguredMessagingSystem => $this->bootConsumer(deploy: $deploy, orders: $orders, logger: $logger, finalFailureStrategy: $finalFailureStrategy);
        $running = $bootConsumer();
        $running->getServiceFromContainer(DatabaseSetupManager::class)->initializeAll();
        $running->getCommandBus()->sendWithRouting('deploy');
        $running->getCommandBus()->sendWithRouting('order.place', 'milk');

        try {
            $running->run('orders');
            self::fail();
        } catch (ConfigurationException $failure) {
            self::assertStringContainsString('was deleted while this process was using it, for example by a cache clear or a deploy', $failure->getMessage());
            self::assertStringContainsString('Restart the process', $failure->getMessage());
        }
        self::assertSame([], $orders->placed);
        self::assertCount(2, $logger->getCritical());
        [, $stopped] = $logger->getCritical();
        self::assertStringStartsWith('Message Consumer stops, because the cached container it runs on was deleted. Message with id `', $stopped);
        self::assertStringContainsString('was put back to Message Channel `orders`, and is handled once the consumer is started again.', $stopped);

        $bootConsumer()->run('orders');

        self::assertSame(['milk'], $orders->placed);
    }

    public function test_message_failing_on_the_deleted_container_is_not_stored_in_the_dead_letter_used_before(): void
    {
        $logger = StubLogger::create();
        $deploy = new DeployClearingTheCache($this->cacheDirectory);
        $orders = new OrdersHandledAfterTheDeploy();
        $bootConsumer = fn (): ConfiguredMessagingSystem => $this->bootConsumer(deploy: $deploy, orders: $orders, logger: $logger, errorChannel: DbalDeadLetterBuilder::STORE_CHANNEL);
        $running = $bootConsumer();
        $running->getServiceFromContainer(DatabaseSetupManager::class)->initializeAll();
        $running->getCommandBus()->sendWithRouting('order.refuse');
        $running->getCommandBus()->sendWithRouting('deploy');
        $running->getCommandBus()->sendWithRouting('order.place', 'milk');

        $this->assertStopsAtTheFirstFailureOnTheDeletedContainer(running: $running, logger: $logger);

        $restarted = $bootConsumer();
        [$deadLetter] = $restarted->getGatewayByName(DeadLetterGateway::class)->list(10, 0);
        self::assertSame('refused', $deadLetter->getMessage());
        self::assertSame(1, $restarted->getGatewayByName(DeadLetterGateway::class)->count());
        $restarted->run('orders');
        self::assertSame(['milk'], $orders->placed);
    }

    public function test_consumer_stops_when_the_handler_wraps_the_failure_in_its_own_exception(): void
    {
        $logger = StubLogger::create();
        $deploy = new DeployClearingTheCache($this->cacheDirectory);
        $orders = new OrdersHandledAfterTheDeploy();
        $bootConsumer = fn (): ConfiguredMessagingSystem => $this->bootConsumer(deploy: $deploy, orders: $orders, logger: $logger, finalFailureStrategy: FinalFailureStrategy::IGNORE);
        $running = $bootConsumer();
        $running->getServiceFromContainer(DatabaseSetupManager::class)->initializeAll();
        $running->getCommandBus()->sendWithRouting('order.import', 'order.skip');
        $running->getCommandBus()->sendWithRouting('deploy');
        $running->getCommandBus()->sendWithRouting('order.import', 'order.register');

        $this->assertStopsAtTheFirstFailureOnTheDeletedContainer(running: $running, logger: $logger);
        self::assertSame([], $orders->placed);

        $bootConsumer()->run('orders');
        self::assertSame(['registered'], $orders->placed);
    }

    #[RequiresMethod(Coroutine::class, 'create')]
    public function test_message_that_has_no_queue_to_be_put_back_to_goes_to_its_error_channel(): void
    {
        $orders = new OrdersOnCoroutines(new DeployClearingTheCache($this->cacheDirectory));
        $bootstrap = fn (): ConfiguredMessagingSystem => EcotoneLite::bootstrap(
            classesToResolve: [OrdersOnCoroutines::class],
            containerOrAvailableServices: [$orders],
            extensionObjects: [
                CoroutineMessageChannelBuilder::create('orders')->withCoroutines(1),
                PollingMetadata::create('orders')->withErrorChannelName('failedOrders'),
            ],
            enabledModules: [],
            licenceKey: LicenceTesting::VALID_LICENCE,
            useCachedVersion: true,
            cacheDirectoryPath: $this->cacheDirectory,
        );

        CoroutineTesting::runAtOnce(static function () use ($bootstrap): void {
            $messagingSystem = $bootstrap();
            $messagingSystem->getCommandBus()->sendWithRouting('order.refuse');
            $messagingSystem->getCommandBus()->sendWithRouting('deploy');
            $messagingSystem->getCommandBus()->sendWithRouting('order.place', 'milk');
        });

        self::assertCount(2, $orders->failures);
        self::assertStringContainsString('Restart the process', $orders->failures[1]);
    }

    private function assertStopsAtTheFirstFailureOnTheDeletedContainer(ConfiguredMessagingSystem $running, StubLogger $logger): void
    {
        $failure = null;
        try {
            $running->run('orders');
        } catch (RuntimeException|ConfigurationException $failure) {
        }

        self::assertStringContainsString('Restart the process', (string) $failure?->getMessage());
        self::assertCount(1, preg_grep('/^Message Consumer stops, because the cached container it runs on was deleted/', $logger->getCritical()));
    }

    private function bootConsumer(DeployClearingTheCache $deploy, OrdersHandledAfterTheDeploy $orders, StubLogger $logger, FinalFailureStrategy $finalFailureStrategy = FinalFailureStrategy::RESEND, ?string $errorChannel = null): ConfiguredMessagingSystem
    {
        $pollingMetadata = PollingMetadata::create('orders')->withExecutionTimeLimitInMilliseconds(1000);

        return EcotoneLite::bootstrap(
            classesToResolve: [DeployClearingTheCache::class, OrdersHandledAfterTheDeploy::class],
            containerOrAvailableServices: [$deploy, $orders, 'logger' => $logger, DbalConnectionFactory::class => $this->getConnectionFactory()],
            extensionObjects: [
                DbalBackedMessageChannelBuilder::create('orders')->withReceiveTimeout(50)->withFinalFailureStrategy($finalFailureStrategy),
                $errorChannel === null ? $pollingMetadata : $pollingMetadata->withErrorChannelName($errorChannel),
            ],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
            useCachedVersion: true,
            cacheDirectoryPath: $this->cacheDirectory,
        );
    }
}

/**
 * licence Apache-2.0
 */
final class DeployClearingTheCache
{
    public function __construct(private readonly string $cacheDirectory)
    {
    }

    #[Asynchronous('orders')]
    #[CommandHandler('deploy', endpointId: 'deploy.endpoint')]
    public function deploy(): void
    {
        if (! is_dir($this->cacheDirectory)) {
            return;
        }
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->cacheDirectory, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $stored) {
            $stored->isDir() ? rmdir($stored->getPathname()) : unlink($stored->getPathname());
        }
    }
}

/**
 * licence Apache-2.0
 */
final class OrdersHandledAfterTheDeploy
{
    public array $placed = [];

    #[Asynchronous('orders')]
    #[CommandHandler('order.refuse', endpointId: 'order.refuse.endpoint')]
    public function refuse(): void
    {
        throw new RuntimeException('refused');
    }

    #[Asynchronous('orders')]
    #[CommandHandler('order.import', endpointId: 'order.import.endpoint')]
    public function import(string $step, #[Reference] CommandBus $commandBus): void
    {
        try {
            $commandBus->sendWithRouting($step);
        } catch (Throwable $failure) {
            throw new RuntimeException('import failed', previous: $failure);
        }
    }

    #[CommandHandler('order.skip')]
    public function skip(): void
    {
    }

    #[CommandHandler('order.register')]
    public function register(): void
    {
        $this->placed[] = 'registered';
    }

    #[Asynchronous('orders')]
    #[CommandHandler('order.place', endpointId: 'order.place.endpoint')]
    public function place(string $order): void
    {
        $this->placed[] = $order;
    }
}

/**
 * licence Apache-2.0
 */
final class OrdersOnCoroutines
{
    public array $failures = [];

    public function __construct(private readonly DeployClearingTheCache $deploy)
    {
    }

    #[Asynchronous('orders')]
    #[CommandHandler('deploy', endpointId: 'deploy.endpoint')]
    public function deploy(): void
    {
        $this->deploy->deploy();
    }

    #[Asynchronous('orders')]
    #[CommandHandler('order.refuse', endpointId: 'order.refuse.endpoint')]
    public function refuse(): void
    {
        throw new RuntimeException('refused');
    }

    #[Asynchronous('orders')]
    #[CommandHandler('order.place', endpointId: 'order.place.endpoint')]
    public function place(string $order): void
    {
    }

    #[InternalHandler('failedOrders')]
    public function collect(ErrorMessage $failure): void
    {
        $this->failures[] = $failure->getErrorContext()->getMessage();
    }
}
