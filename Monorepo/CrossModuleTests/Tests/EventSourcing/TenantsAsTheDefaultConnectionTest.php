<?php

declare(strict_types=1);

namespace Monorepo\CrossModuleTests\Tests\EventSourcing;

use Doctrine\Bundle\DoctrineBundle\Registry;
use Doctrine\DBAL\Connection;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\Attribute\Reference;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\Dbal\ExtensionObject\DbalBackedMessageChannelBuilder;
use Ecotone\Api\Dbal\ExtensionObject\DbalConfiguration;
use Ecotone\Api\Dbal\ExtensionObject\MultiTenantConfiguration;
use Ecotone\Api\EventSourcing\Event;
use Ecotone\Api\EventSourcing\EventSourcingConfiguration;
use Ecotone\Api\EventSourcing\EventStore;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\Gateway\DocumentStore;
use Ecotone\Api\Laravel\LaravelConnectionReference;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Projecting\FromStream;
use Ecotone\Api\Projecting\Partitioned;
use Ecotone\Api\Projecting\Projection;
use Ecotone\Api\Symfony\SymfonyConnectionReference;
use Ecotone\Api\Tempest\TempestConnectionReference;
use Ecotone\Test\LicenceTesting;
use Illuminate\Config\Repository;
use Illuminate\Container\Container as LaravelContainer;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Container as SymfonyContainer;
use Tempest\Container\Exceptions\TaggedDependencyCouldNotBeResolved;
use Tempest\Container\GenericContainer;
use Tempest\Database\Config\DatabaseConfig;
use Tempest\Database\Config\SQLiteConfig;
use Tempest\EventBus\EventBus;
use Tempest\EventBus\EventBusConfig;
use Tempest\EventBus\GenericEventBus;
use Test\Ecotone\EventSourcing\EventSourcingMessagingTestCase;
use Test\Ecotone\EventSourcing\SecondaryTestDatabaseConnectionFactory;
use Test\Ecotone\Tempest\TempestDatabaseConfigFactory;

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
final class TenantsAsTheDefaultConnectionTest extends TestCase
{
    private string $primaryDsn;
    private string $secondaryDsn;

    protected function setUp(): void
    {
        $this->primaryDsn = getenv('DATABASE_DSN') ?: 'pgsql://ecotone:secret@127.0.0.1:5432/ecotone';
        $this->secondaryDsn = SecondaryTestDatabaseConnectionFactory::resolveDsn();
        foreach ([$this->primaryDsn, $this->secondaryDsn] as $dsn) {
            $connection = $this->connectionTo($dsn);
            EventSourcingMessagingTestCase::clearDataTables($connection);
            $connection->close();
        }
    }

    protected function tearDown(): void
    {
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
        GenericContainer::setInstance(null);
    }

    #[TestWith(['EcotoneLite', false])]
    #[TestWith(['EcotoneLite', true])]
    #[TestWith(['Symfony', false])]
    #[TestWith(['Symfony', true])]
    #[TestWith(['Symfony with Doctrine ORM', false])]
    #[TestWith(['Symfony with Doctrine ORM', true])]
    #[TestWith(['Laravel', false])]
    #[TestWith(['Laravel', true])]
    #[TestWith(['Tempest', false])]
    #[TestWith(['Tempest', true])]
    public function test_events_and_projection_state_are_kept_per_tenant_while_what_names_the_former_default_connection_stays_shared(string $application, bool $formerDefaultConnectionLeft): void
    {
        $services = match ($application) {
            'EcotoneLite' => $this->servicesOfEcotoneLite(),
            'Symfony', 'Symfony with Doctrine ORM' => $this->servicesOfSymfony(),
            'Laravel' => $this->servicesOfLaravel(),
            'Tempest' => $this->servicesOfTempest(),
        };
        if ($application === 'Tempest') {
            $this->registerConfigurationOfTempest('main', $this->primaryDsn);
        }
        $formerDefaultConnection = ! $formerDefaultConnectionLeft ? [] : match ($application) {
            'EcotoneLite' => [],
            'Symfony' => [SymfonyConnectionReference::defaultConnection('main')],
            'Symfony with Doctrine ORM' => [SymfonyConnectionReference::defaultManagerRegistry('main')],
            'Laravel' => [LaravelConnectionReference::defaultConnection('main')],
            'Tempest' => [TempestConnectionReference::defaultConnection()],
        };
        if ($application === 'EcotoneLite' && $formerDefaultConnectionLeft) {
            $services[DbalConnectionFactory::class] = new DbalConnectionFactory($this->primaryDsn);
        }
        [$tenantA, $tenantB, $sharedConnection] = match ($application) {
            'EcotoneLite' => ['tenant_a_connection', 'tenant_b_connection', null],
            'Symfony' => [
                SymfonyConnectionReference::createForConnection('tenant_a'),
                SymfonyConnectionReference::createForConnection('tenant_b'),
                SymfonyConnectionReference::createForConnection('main', 'shared_connection'),
            ],
            'Symfony with Doctrine ORM' => [
                SymfonyConnectionReference::createForManagerRegistry('tenant_a'),
                SymfonyConnectionReference::createForManagerRegistry('tenant_b'),
                SymfonyConnectionReference::createForManagerRegistry('main', referenceName: 'shared_connection'),
            ],
            'Laravel' => [
                LaravelConnectionReference::create('tenant_a'),
                LaravelConnectionReference::create('tenant_b'),
                LaravelConnectionReference::create('main', 'shared_connection'),
            ],
            'Tempest' => [
                TempestConnectionReference::create('tenant_a'),
                TempestConnectionReference::create('tenant_b'),
                TempestConnectionReference::create('main', 'shared_connection'),
            ],
        };
        $projection = new #[Projection('parcels'), Partitioned, FromStream(EventSourcingConfiguration::DEFAULT_EVENT_STREAM_TABLE_NAME, 'parcel')] class () {
            public array $handled = [];

            #[EventHandler('parcel.sent')]
            public function whenSent(array $event): void
            {
                $this->handled[] = $event['parcelId'];
            }
        };
        $parcels = new class () {
            private array $announced = [];

            #[CommandHandler('parcel.send')]
            public function send(string $parcelId, #[Reference] EventStore $eventStore): void
            {
                $eventStore->appendTo(EventSourcingConfiguration::DEFAULT_EVENT_STREAM_TABLE_NAME, [Event::createWithType(eventType: 'parcel.sent', event: ['parcelId' => $parcelId], metadata: [
                    '_aggregate_type' => 'parcel',
                    '_aggregate_id' => $parcelId,
                    '_aggregate_version' => 1,
                ])]);
            }

            #[Asynchronous('announcements')]
            #[CommandHandler('parcel.announce', endpointId: 'parcel.announcing')]
            public function announce(string $parcelId): void
            {
                $this->announced[] = $parcelId;
            }

            #[QueryHandler('parcel.announced')]
            public function announced(): array
            {
                return $this->announced;
            }

            #[CommandHandler('depot.open')]
            public function openDepot(string $name, #[Reference] DocumentStore $documentStore): void
            {
                $documentStore->addDocument('depots', $name, '{"open":true}');
            }

            #[QueryHandler('depot.get')]
            public function depot(string $name, #[Reference] DocumentStore $documentStore): string
            {
                return $documentStore->getDocument('depots', $name);
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$projection::class, $parcels::class],
            containerOrAvailableServices: [$projection, $parcels, ...$services],
            extensionObjects: [
                MultiTenantConfiguration::create(tenantHeaderName: 'tenant', tenantToConnectionMapping: ['tenant_a' => $tenantA, 'tenant_b' => $tenantB]),
                DbalConfiguration::createWithDefaults()->withDocumentStore(connectionReference: 'shared_connection'),
                DbalBackedMessageChannelBuilder::create('announcements', 'shared_connection'),
                ...($sharedConnection === null ? [] : [$sharedConnection]),
                ...$formerDefaultConnection,
            ],
            enabledModules: [ModulePackageList::DBAL_PACKAGE, ModulePackageList::EVENT_SOURCING_PACKAGE, ...match ($application) {
                'EcotoneLite' => [],
                'Symfony', 'Symfony with Doctrine ORM' => [ModulePackageList::SYMFONY_PACKAGE],
                'Laravel' => [ModulePackageList::LARAVEL_PACKAGE],
                'Tempest' => [ModulePackageList::TEMPEST_PACKAGE],
            }],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );

        foreach (['tenant_a', 'tenant_b'] as $tenant) {
            $ecotone->sendCommandWithRouting('parcel.send', 'parcel-1', metadata: ['tenant' => $tenant]);
            $ecotone->triggerProjection('parcels', ['tenant' => $tenant]);
        }
        $ecotone->sendCommandWithRouting('depot.open', 'warsaw', metadata: ['tenant' => 'tenant_a']);
        $ecotone->sendCommandWithRouting('parcel.announce', 'parcel-1', metadata: ['tenant' => 'tenant_b']);
        $ecotone->run('announcements', ExecutionPollingMetadata::createWithTestingSetup());

        self::assertSame(['parcel-1', 'parcel-1'], $projection->handled);
        self::assertJsonStringEqualsJsonString('{"open":true}', $ecotone->sendQueryWithRouting('depot.get', 'warsaw', metadata: ['tenant' => 'tenant_b']));
        self::assertSame(['parcel-1'], $ecotone->sendQueryWithRouting('parcel.announced', metadata: ['tenant' => 'tenant_b']));
    }

    public function test_the_default_database_of_tempest_needs_a_second_configuration_with_a_tag_to_be_registered_as_the_shared_connection(): void
    {
        $this->servicesOfTempest();
        $depots = new class () {
            #[CommandHandler('depot.open')]
            public function openDepot(string $name, #[Reference] DocumentStore $documentStore): void
            {
                $documentStore->addDocument(collectionName: 'depots', documentId: $name, document: '{"open":true}');
            }

            #[QueryHandler('depot.get')]
            public function depot(string $name, #[Reference] DocumentStore $documentStore): string
            {
                return $documentStore->getDocument('depots', $name);
            }
        };
        $boot = static fn (): FlowTestSupport => EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$depots::class],
            containerOrAvailableServices: [$depots],
            extensionObjects: [
                MultiTenantConfiguration::create(tenantHeaderName: 'tenant', tenantToConnectionMapping: ['tenant_a' => TempestConnectionReference::create('tenant_a'), 'tenant_b' => TempestConnectionReference::create('tenant_b')]),
                TempestConnectionReference::create('main', 'shared_connection'),
                DbalConfiguration::createWithDefaults()->withDocumentStore(connectionReference: 'shared_connection'),
            ],
            enabledModules: [ModulePackageList::DBAL_PACKAGE, ModulePackageList::EVENT_SOURCING_PACKAGE, ModulePackageList::TEMPEST_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );

        try {
            $boot();
            self::fail();
        } catch (TaggedDependencyCouldNotBeResolved $exception) {
            self::assertStringContainsString('main', $exception->getMessage());
        }

        $this->registerConfigurationOfTempest('main', $this->primaryDsn);
        $ecotone = $boot();
        $ecotone->sendCommandWithRouting(routingKey: 'depot.open', command: 'warsaw', metadata: ['tenant' => 'tenant_a']);

        self::assertJsonStringEqualsJsonString('{"open":true}', $ecotone->sendQueryWithRouting(routingKey: 'depot.get', query: 'warsaw', metadata: ['tenant' => 'tenant_b']));
    }

    private function servicesOfEcotoneLite(): array
    {
        return [
            'tenant_a_connection' => new DbalConnectionFactory($this->primaryDsn),
            'tenant_b_connection' => new DbalConnectionFactory($this->secondaryDsn),
            'shared_connection' => new DbalConnectionFactory($this->primaryDsn),
        ];
    }

    private function servicesOfSymfony(): array
    {
        $container = new SymfonyContainer();
        $connections = [];
        foreach (['tenant_a' => $this->primaryDsn, 'tenant_b' => $this->secondaryDsn, 'main' => $this->primaryDsn] as $name => $dsn) {
            $container->set("doctrine.dbal.{$name}_connection", $this->connectionTo($dsn));
            $connections[$name] = "doctrine.dbal.{$name}_connection";
        }

        return ['doctrine' => new Registry(container: $container, connections: $connections, entityManagers: [], defaultConnection: 'main', defaultEntityManager: 'main')];
    }

    private function servicesOfLaravel(): array
    {
        $container = new LaravelContainer();
        $laravel = new Manager($container);
        foreach (['tenant_a' => $this->primaryDsn, 'tenant_b' => $this->secondaryDsn, 'main' => $this->primaryDsn] as $name => $dsn) {
            $laravel->addConnection(
                str_starts_with($dsn, 'sqlite') ? ['driver' => 'sqlite', 'database' => $this->sqliteFileOf($dsn)] : ['url' => $dsn],
                $name,
            );
        }
        $container->instance('config', new Repository(['database' => [...$container['config']['database'] ?? [], 'default' => 'main', 'connections' => $container['config']['database.connections']]]));
        $container->instance('db', $laravel->getDatabaseManager());
        Facade::setFacadeApplication($container);

        return [];
    }

    private function servicesOfTempest(): array
    {
        $container = new GenericContainer();
        GenericContainer::setInstance($container);
        $container->singleton(EventBus::class, new GenericEventBus($container, new EventBusConfig()));
        $container->singleton(DatabaseConfig::class, $this->tempestConfigurationOf($this->primaryDsn));
        $this->registerConfigurationOfTempest('tenant_a', $this->primaryDsn);
        $this->registerConfigurationOfTempest('tenant_b', $this->secondaryDsn);

        return [];
    }

    private function registerConfigurationOfTempest(string $tag, string $dsn): void
    {
        GenericContainer::instance()->singleton(DatabaseConfig::class, $this->tempestConfigurationOf($dsn, $tag), tag: $tag);
    }

    private function tempestConfigurationOf(string $dsn, ?string $tag = null): DatabaseConfig
    {
        return str_starts_with($dsn, 'sqlite') ? new SQLiteConfig(path: $this->sqliteFileOf($dsn), tag: $tag) : TempestDatabaseConfigFactory::fromDsn($dsn, $tag);
    }

    private function sqliteFileOf(string $dsn): string
    {
        $file = preg_replace('#^sqlite:/+#', '/', $dsn);
        touch($file);

        return $file;
    }

    private function connectionTo(string $dsn): Connection
    {
        return (new DbalConnectionFactory($dsn))->createContext()->getDbalConnection();
    }
}
