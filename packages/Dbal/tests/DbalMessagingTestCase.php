<?php

namespace Test\Ecotone\Dbal;

use Closure;
use DateTimeInterface;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Doctrine\DBAL\Driver\PDO\MySQL\Driver as MySQLDriver;
use Doctrine\DBAL\Driver\PDO\PgSQL\Driver as PgSQLDriver;
use Doctrine\DBAL\Driver\PDO\SQLite\Driver as SQLiteDriver;
use Doctrine\DBAL\Driver\Statement;
use Ecotone\Api\Dbal\DbalConnection;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\Dbal\ManagerRegistryProvider;
use Ecotone\Api\ExtensionObject\PollingMetadata;
use Ecotone\Api\ExtensionObject\TestConfiguration;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Messaging\Message;
use Ecotone\Api\Messaging\PollableChannel;
use Ecotone\Dbal\Deduplication\DbalHandledMessages;
use Ecotone\Dbal\DocumentStore\DbalDocumentStore;
use Ecotone\Dbal\EcotoneManagerRegistryConnectionFactory;
use Ecotone\Dbal\Recoverability\DbalDeadLetterStore;
use Ecotone\Enqueue\ConnectionFactory;
use Ecotone\Test\ComponentTestBuilder;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Test\Ecotone\Dbal\Fixture\Transaction\OrderService;

/**
 * licence Apache-2.0
 */
abstract class DbalMessagingTestCase extends TestCase
{
    private ConnectionFactory $tenantAConnection;
    private ConnectionFactory $tenantBConnection;
    private static ?DbalConnectionFactory $defaultConnection = null;

    public function getConnectionFactory(bool $isRegistry = false): ConnectionFactory
    {
        $dbalConnectionFactory = self::prepareConnection();
        return $isRegistry
            ? DbalConnection::fromConnectionFactory($dbalConnectionFactory)
            : $dbalConnectionFactory;
    }

    public static function prepareConnection(): DbalConnectionFactory
    {
        if (null !== self::$defaultConnection && self::$defaultConnection->createContext()->getDbalConnection()->isConnected()) {
            return self::$defaultConnection;
        }

        $dbalConnection = new DbalConnectionFactory(self::databaseDsn());
        self::$defaultConnection = $dbalConnection;

        return $dbalConnection;
    }

    protected static function databaseDsn(): string
    {
        return getenv('DATABASE_DSN') ? getenv('DATABASE_DSN') : 'pgsql://ecotone:secret@localhost:5432/ecotone';
    }



    /**
     * @param string[] $pathsToMapping
     */
    public function getORMConnectionFactory(array $pathsToMapping, ?Connection $connection = null): EcotoneManagerRegistryConnectionFactory
    {
        return ManagerRegistryProvider::create($connection ?? $this->getConnection(), $pathsToMapping);
    }

    protected function getConnection(): Connection
    {
        return $this->getConnectionFactory()->createContext()->getDbalConnection();
    }

    protected function connectionFactoryCalling(Closure $beforeStatement): DbalConnectionFactory
    {
        $driver = new class () extends AbstractDriverMiddleware {
            public function __construct()
            {
                $dsn = (string) getenv('DATABASE_DSN');
                parent::__construct(match (true) {
                    str_starts_with($dsn, 'mysql') => new MySQLDriver(),
                    str_starts_with($dsn, 'sqlite') => new SQLiteDriver(),
                    default => new PgSQLDriver(),
                });
            }

            public function connect(array $params): DriverConnection
            {
                return new class (parent::connect($params), $params['beforeStatement']) extends AbstractConnectionMiddleware {
                    private int $statement = 0;

                    public function __construct(DriverConnection $connection, private Closure $beforeStatement)
                    {
                        parent::__construct($connection);
                    }

                    public function prepare(string $sql): Statement
                    {
                        ($this->beforeStatement)(++$this->statement);

                        return parent::prepare($sql);
                    }
                };
            }
        };

        return new DbalConnectionFactory(['dsn' => self::databaseDsn(), 'connection' => ['driverClass' => $driver::class, 'beforeStatement' => $beforeStatement]]);
    }

    protected function skipWhenTwoConnectionsCannotWriteAtOnce(): void
    {
        if ($this->isUsingSqlite()) {
            $this->markTestSkipped('SQLite locks the database for one writing connection at a time');
        }
    }

    protected function isUsingSqlite(): bool
    {
        return $this->getConnection()->getDatabasePlatform() instanceof \Doctrine\DBAL\Platforms\SqlitePlatform;
    }

    public static function cleanUpDbalTables(Connection $connection): void
    {
        $tablesToDrop = array_map('strtolower', [
            'enqueue',
            OrderService::ORDER_TABLE,
            DbalDeadLetterStore::DEFAULT_DEAD_LETTER_TABLE,
            DbalDocumentStore::ECOTONE_DOCUMENT_STORE,
            DbalHandledMessages::DEFAULT_DEDUPLICATION_TABLE,
            \Ecotone\Dbal\Database\SpansTableManager::DEFAULT_TABLE,
            \Ecotone\Dbal\Database\PulseTrackingTableManager::DEFAULT_TABLE,
            \Ecotone\Dbal\Gathering\DbalGatheredGroupStore::GROUP_TABLE,
            \Ecotone\Dbal\Gathering\DbalGatheredGroupStore::PART_TABLE,
            'persons',
            'activities',
            'warehouse_shelves',
        ]);
        foreach (self::getSchemaManager($connection)->listTableNames() as $existingTable) {
            if (in_array(strtolower(trim($existingTable, '"`')), $tablesToDrop, true)) {
                $connection->executeStatement('DROP TABLE ' . $existingTable);
            }
        }
    }

    protected function getComponentTestingWithConnection(bool $isRegistry = false): ComponentTestBuilder
    {
        return ComponentTestBuilder::create()->withReference(DbalConnectionFactory::class, $this->getConnectionFactory($isRegistry));
    }

    public function setUp(): void
    {
        /** @var ConnectionFactory $connection */
        foreach ([$this->connectionForTenantA(), $this->connectionForTenantB()] as $connection) {
            $connection = $connection->createContext()->getDbalConnection();

            self::cleanUpDbalTables($connection);
        }
    }

    public function tearDown(): void
    {
        $this->connectionForTenantA()->createContext()->getDbalConnection()->close();
        $this->connectionForTenantB()->createContext()->getDbalConnection()->close();
    }

    protected function identifiersOfOpenConnections(): array
    {
        $connection = $this->getConnection();

        return $connection->fetchFirstColumn(
            $connection->getDatabasePlatform() instanceof \Doctrine\DBAL\Platforms\PostgreSQLPlatform
                ? "SELECT pid || ' started at ' || backend_start FROM pg_stat_activity WHERE datname = current_database() AND backend_type = 'client backend'"
                : 'SELECT ID FROM information_schema.PROCESSLIST WHERE db = DATABASE()',
        );
    }

    protected function connectionsOpenedSince(array $identifiersOfConnectionsOpenBefore): int
    {
        return count(array_diff($this->identifiersOfOpenConnections(), $identifiersOfConnectionsOpenBefore));
    }

    protected static function checkIfTableExists(Connection $connection, string $table): bool
    {
        return self::getSchemaManager($connection)->tablesExist([$table]);
    }

    protected function setupUserTable(?Connection $connection = null): void
    {
        $connection ??= $this->getConnection();
        $connection->executeStatement(<<<SQL
                    DROP TABLE IF EXISTS persons
            SQL);
        $connection->executeStatement(<<<SQL
                CREATE TABLE persons (
                    person_id INTEGER PRIMARY KEY,
                    name VARCHAR(255),
                    roles VARCHAR(255) DEFAULT '[]'
                )
            SQL);
    }

    protected function setupActivityTable(): void
    {
        if (! $this->checkIfTableExists($this->getConnection(), 'activities')) {
            $this->getConnection()->executeStatement(<<<SQL
                    CREATE TABLE activities (
                        person_id VARCHAR(36) PRIMARY KEY,
                        type VARCHAR(255),
                        occurred_at TIMESTAMP
                    )
                SQL);
        }
    }

    protected function receiveImmediatelyFrom(PollableChannel $channel): ?Message
    {
        return $channel->receiveWithTimeout(PollingMetadata::create('test')->withExecutionTimeLimitInMilliseconds(100));
    }

    protected function connectionForTenantB(): ConnectionFactory
    {
        if (isset($this->tenantBConnection)) {
            return $this->tenantBConnection;
        }

        $secondaryDsn = getenv('SECONDARY_DATABASE_DSN');
        if (! $secondaryDsn) {
            $primaryDsn = getenv('DATABASE_DSN') ?: '';
            if (str_starts_with($primaryDsn, 'sqlite')) {
                $secondaryDsn = 'sqlite:///tmp/ecotone_tenant_b.db';
            } else {
                $secondaryDsn = 'mysql://ecotone:secret@localhost:3306/ecotone';
            }
        }

        $connectionFactory = DbalConnection::fromDsn($secondaryDsn);

        $this->tenantBConnection = $connectionFactory;
        return $connectionFactory;
    }

    protected function connectionForTenantA(): ConnectionFactory
    {
        $connectionFactory = self::prepareConnection();
        if (isset($this->tenantAConnection)) {
            return $this->tenantAConnection;
        }

        $this->tenantAConnection = $connectionFactory;
        return $connectionFactory;
    }

    protected function connectionForTenantAWithManagerRegistry(array $paths): EcotoneManagerRegistryConnectionFactory
    {
        return ManagerRegistryProvider::create(
            $this->connectionForTenantA()->createContext()->getDbalConnection(),
            $paths
        );
    }

    protected function connectionForTenantBWithManagerRegistry(array $paths): EcotoneManagerRegistryConnectionFactory
    {
        return ManagerRegistryProvider::create(
            $this->connectionForTenantB()->createContext()->getDbalConnection(),
            $paths
        );
    }

    private static function getSchemaManager(Connection $connection): \Doctrine\DBAL\Schema\AbstractSchemaManager
    {
        return $connection->createSchemaManager();
    }

    /**
     * @param string[] $classesToResolve
     * @param object[] $extensionObjects
     * @param string[]|null $enabledModules
     * @param array<string,mixed> $configurationVariables
     * @param string[] $namespaces
     */
    protected function bootstrapFlowTesting(
        array $classesToResolve = [],
        ContainerInterface|array $containerOrAvailableServices = [],
        array $extensionObjects = [],
        ?array $enabledModules = null,
        array $configurationVariables = [],
        ?string $pathToRootCatalog = null,
        bool $allowGatewaysToBeRegisteredInContainer = false,
        ?TestConfiguration $testConfiguration = null,
        ?DateTimeInterface $initialTime = null,
        ?string $licenceKey = null,
        array $namespaces = [],
        string $environment = 'dev',
        ?string $cacheDirectoryPath = null,
    ): FlowTestSupport {
        return EcotoneLite::bootstrapFlowTesting(
            classesToResolve: $classesToResolve,
            containerOrAvailableServices: $containerOrAvailableServices,
            extensionObjects: $extensionObjects,
            enabledModules: $enabledModules,
            configurationVariables: $configurationVariables,
            pathToRootCatalog: $pathToRootCatalog,
            allowGatewaysToBeRegisteredInContainer: $allowGatewaysToBeRegisteredInContainer,
            testConfiguration: $testConfiguration,
            initialTime: $initialTime,
            licenceKey: $licenceKey,
            namespaces: $namespaces,
            environment: $environment,
            cacheDirectoryPath: $cacheDirectoryPath,
        );
    }
}
