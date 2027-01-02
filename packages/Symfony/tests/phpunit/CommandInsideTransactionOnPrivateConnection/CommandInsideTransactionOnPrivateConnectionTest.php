<?php

declare(strict_types=1);

namespace Test\CommandInsideTransactionOnPrivateConnection;

use Closure;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Reference;
use Ecotone\Api\Dbal\DbalConnection;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\Dbal\ManagerRegistryProvider;
use Ecotone\Api\Dbal\TransactionReconnectProtectionMiddleware;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\Gateway\CommandBus;
use Ecotone\SymfonyBundle\EcotoneSymfonyBundle;
use Interop\Queue\ConnectionFactory;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpKernel\Kernel;

/**
 * licence Apache-2.0
 * @internal
 */
final class CommandInsideTransactionOnPrivateConnectionTest extends TestCase
{
    private string $cacheDirectory;

    protected function setUp(): void
    {
        $this->cacheDirectory = sys_get_temp_dir() . '/ecotone_symfony_private_connection/' . uniqid('', true);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->cacheDirectory);
    }

    #[TestWith(['fromDsn', false])]
    #[TestWith(['fromDsn', true])]
    #[TestWith(['fromConnection', false])]
    #[TestWith(['fromConnection', true])]
    #[TestWith(['fromManagerRegistry', false])]
    #[TestWith(['fromManagerRegistry', true])]
    public function test_a_command_failing_inside_a_transaction_on_the_connection_service_is_attempted_once_and_nothing_is_stored(string $factoryMethod, bool $isPublic): void
    {
        $container = $this->bootedKernel($factoryMethod, $isPublic)->getContainer();
        $orders = $container->get(OrderStore::class);
        $orders->createTable();

        try {
            $orders->insideTransaction(static fn () => $container->get(CommandBus::class)->sendWithRouting('order.store'));
            $failure = null;
        } catch (RuntimeException $exception) {
            $failure = $exception->getMessage();
        }

        self::assertSame('the order failed', $failure);
        self::assertSame(1, $orders->attempts());
        self::assertSame(0, $orders->stored());
    }

    #[TestWith(['fromDsn', false])]
    #[TestWith(['fromDsn', true])]
    #[TestWith(['fromConnection', false])]
    #[TestWith(['fromConnection', true])]
    #[TestWith(['fromManagerRegistry', false])]
    #[TestWith(['fromManagerRegistry', true])]
    public function test_a_command_outside_of_a_transaction_on_the_connection_service_is_retried_and_stored_once(string $factoryMethod, bool $isPublic): void
    {
        $container = $this->bootedKernel($factoryMethod, $isPublic)->getContainer();
        $orders = $container->get(OrderStore::class);
        $orders->createTable();

        $container->get(CommandBus::class)->sendWithRouting('order.store');

        self::assertSame(2, $orders->attempts());
        self::assertSame(1, $orders->stored());
    }

    #[CommandHandler('order.store')]
    public static function storeOrder(#[Reference] OrderStore $orders): void
    {
        $orders->store();
    }

    private function bootedKernel(string $factoryMethod, bool $isPublic): PrivateConnectionKernel
    {
        $kernel = new PrivateConnectionKernel(cacheDirectory: $this->cacheDirectory, factoryMethod: $factoryMethod, isPublic: $isPublic);
        $kernel->boot();

        return $kernel;
    }
}

/**
 * licence Apache-2.0
 */
final class PrivateConnectionKernel extends Kernel
{
    use MicroKernelTrait;

    public function __construct(private string $cacheDirectory, private string $factoryMethod, private bool $isPublic)
    {
        parent::__construct('prod', false);
    }

    public static function fromDsn(): ConnectionFactory
    {
        return new DbalConnectionFactory(self::dsn());
    }

    public static function fromConnection(): ConnectionFactory
    {
        return DbalConnection::create(self::openConnection());
    }

    public static function fromManagerRegistry(): ConnectionFactory
    {
        return ManagerRegistryProvider::create(self::openConnection());
    }

    public function registerBundles(): iterable
    {
        return [new FrameworkBundle(), new EcotoneSymfonyBundle()];
    }

    public function getProjectDir(): string
    {
        return dirname(__DIR__);
    }

    public function getCacheDir(): string
    {
        return $this->cacheDirectory;
    }

    public function getLogDir(): string
    {
        return $this->cacheDirectory . '/log';
    }

    private function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('ecotone', [
            'loadSrcNamespaces' => false,
            'namespaces' => [__NAMESPACE__],
            'enabledModulePackageNames' => [ModulePackageList::SYMFONY_PACKAGE, ModulePackageList::DBAL_PACKAGE],
        ]);
        $services = $container->services();
        $services->set('logger', NullLogger::class);
        $services->set(OrderStore::class)->args([service(DbalConnectionFactory::class)])->public();
        $connectionFactory = $services->set(DbalConnectionFactory::class, ConnectionFactory::class)->factory([self::class, $this->factoryMethod]);
        $this->isPublic ? $connectionFactory->public() : $connectionFactory->private();
    }

    private static function openConnection(): Connection
    {
        return DriverManager::getConnection(
            (new DsnParser(['pgsql' => 'pdo_pgsql', 'mysql' => 'pdo_mysql', 'sqlite' => 'pdo_sqlite']))->parse(self::dsn()),
            (new Configuration())->setMiddlewares([new TransactionReconnectProtectionMiddleware()]),
        );
    }

    private static function dsn(): string
    {
        return getenv('DATABASE_DSN') ?: 'pgsql://ecotone:secret@localhost:5432/ecotone';
    }
}

/**
 * licence Apache-2.0
 */
final class OrderStore
{
    private int $attempts = 0;

    public function __construct(private readonly ConnectionFactory $connectionFactory)
    {
    }

    public function store(): void
    {
        $this->connection()->insert('private_connection_orders', ['order_id' => 1]);
        if (++$this->attempts === 1) {
            throw new RuntimeException('the order failed');
        }
    }

    public function createTable(): void
    {
        $this->connection()->executeStatement('DROP TABLE IF EXISTS private_connection_orders');
        $this->connection()->executeStatement('CREATE TABLE private_connection_orders (order_id INT)');
    }

    public function insideTransaction(Closure $work): mixed
    {
        return $this->connection()->transactional($work);
    }

    public function attempts(): int
    {
        return $this->attempts;
    }

    public function stored(): int
    {
        return (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM private_connection_orders');
    }

    private function connection(): Connection
    {
        $context = $this->connectionFactory->createContext();
        assert(method_exists($context, 'getDbalConnection'));

        return $context->getDbalConnection();
    }
}
