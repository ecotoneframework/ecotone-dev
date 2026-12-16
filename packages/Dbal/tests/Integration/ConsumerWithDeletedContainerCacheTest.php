<?php

declare(strict_types=1);

namespace Test\Ecotone\Dbal\Integration;

use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\InternalHandler;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\Dbal\ExtensionObject\DatabaseSetupManager;
use Ecotone\Api\Dbal\ExtensionObject\DbalBackedMessageChannelBuilder;
use Ecotone\Api\Dbal\ExtensionObject\DbalDeadLetterBuilder;
use Ecotone\Api\Dbal\Gateway\DeadLetterGateway;
use Ecotone\Api\ExtensionObject\CoroutineMessageChannelBuilder;
use Ecotone\Api\ExtensionObject\FinalFailureStrategy;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\PollingMetadata;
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
use SplFileInfo;
use Swoole\Coroutine;
use Test\Ecotone\Dbal\DbalMessagingTestCase;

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
        yield 'by default' => [FinalFailureStrategy::RESEND, null];
        yield 'when failed messages are released' => [FinalFailureStrategy::RELEASE, null];
        yield 'when failed messages are ignored' => [FinalFailureStrategy::IGNORE, null];
        yield 'when failed messages go to the dead letter' => [FinalFailureStrategy::RESEND, DbalDeadLetterBuilder::STORE_CHANNEL];
    }

    #[DataProvider('failure_handling')]
    public function test_consumer_stops_when_its_cached_container_is_deleted_and_the_restarted_one_handles_the_message(FinalFailureStrategy $finalFailureStrategy, ?string $errorChannel): void
    {
        $logger = StubLogger::create();
        $deploy = new DeployClearingTheCache($this->cacheDirectory);
        $orders = new OrdersHandledAfterTheDeploy();
        $running = $this->bootConsumer($deploy, $orders, $logger, $finalFailureStrategy, $errorChannel);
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

        $restarted = $this->bootConsumer($deploy, $orders, $logger, $finalFailureStrategy, $errorChannel);
        self::assertSame(0, $restarted->getGatewayByName(DeadLetterGateway::class)->count());
        $restarted->run('orders');

        self::assertSame(['milk'], $orders->placed);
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

    private function bootConsumer(DeployClearingTheCache $deploy, OrdersHandledAfterTheDeploy $orders, StubLogger $logger, FinalFailureStrategy $finalFailureStrategy, ?string $errorChannel): ConfiguredMessagingSystem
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
        /** @var SplFileInfo $stored */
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
