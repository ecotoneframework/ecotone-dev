<?php

declare(strict_types=1);

namespace Test\Ecotone\EventSourcing\Projecting;

use Doctrine\DBAL\Connection;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\Header;
use Ecotone\Api\Attribute\InternalHandler;
use Ecotone\Api\Attribute\Polling;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\Attribute\Reference;
use Ecotone\Api\Attribute\WithoutDatabaseTransaction;
use Ecotone\Api\Dbal\Attribute\CurrentConnection;
use Ecotone\Api\Dbal\Attribute\DbalQuery;
use Ecotone\Api\Dbal\Attribute\DbalWrite;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\Dbal\ErrorCode\DatabaseErrorCode;
use Ecotone\Api\Dbal\ExtensionObject\DbalBackedMessageChannelBuilder;
use Ecotone\Api\Dbal\ExtensionObject\DbalConfiguration;
use Ecotone\Api\Dbal\ExtensionObject\DbalConnectionReference;
use Ecotone\Api\Dbal\ExtensionObject\MultiTenantConfiguration;
use Ecotone\Api\Dbal\FetchMode;
use Ecotone\Api\EventSourcing\EmitToStream;
use Ecotone\Api\EventSourcing\ErrorCode\DbalProjectingErrorCode;
use Ecotone\Api\EventSourcing\Event;
use Ecotone\Api\EventSourcing\EventSourcingConfiguration;
use Ecotone\Api\EventSourcing\EventStore;
use Ecotone\Api\EventSourcing\EventStreamEmitter;
use Ecotone\Api\EventSourcing\Stream;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\Gateway\DocumentStore;
use Ecotone\Api\Gateway\EventBus;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Projecting\EventStreamingChannelAdapter;
use Ecotone\Api\Projecting\FromStream;
use Ecotone\Api\Projecting\Partitioned;
use Ecotone\Api\Projecting\Projection;
use Ecotone\Api\Projecting\StateStorage;
use Ecotone\Messaging\Config\ConfigurationException;
use Ecotone\Messaging\Support\InvalidArgumentException;
use Ecotone\Projecting\NoOpTransaction;
use Ecotone\Projecting\ProjectionInitializationStatus;
use Ecotone\Projecting\ProjectionPartitionState;
use Ecotone\Projecting\ProjectionStateStorage;
use Ecotone\Projecting\Transaction;
use Ecotone\Test\LicenceTesting;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;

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
final class TenantsBecomeTheDefaultConnectionTest extends ProjectingTestCase
{
    private const TENANTS = ['tenant_a' => 'tenant_a_connection', 'tenant_b' => 'tenant_b_connection'];

    private string $sharedDatabaseFile;
    private DbalConnectionFactory $sharedConnection;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sharedDatabaseFile = tempnam(sys_get_temp_dir(), 'ecotone_shared_');
        $this->sharedConnection = new DbalConnectionFactory('sqlite:///' . $this->sharedDatabaseFile);
    }

    protected function tearDown(): void
    {
        $this->sharedConnection->createContext()->getDbalConnection()->close();
        unlink($this->sharedDatabaseFile);
        parent::tearDown();
    }

    #[TestWith(['event-driven'])]
    #[TestWith(['polling'])]
    public function test_every_event_is_handled_once_when_projections_over_a_shared_stream_are_polling_and_the_tenants_fall_back_to_the_shared_connection(string $kindBefore): void
    {
        $before = $this->beforeTheMove([$kindBefore === 'polling' ? $this->pollingDepots() : $this->eventDrivenDepots()]);
        $before->sendCommandWithRouting('depot.open', 'depot-1', metadata: ['tenant' => 'tenant_a']);
        $before->sendCommandWithRouting('parcel.send', 'parcel-1', metadata: ['tenant' => 'tenant_a']);
        $before->sendCommandWithRouting('parcel.send', 'parcel-1', metadata: ['tenant' => 'tenant_b']);
        if ($kindBefore === 'polling') {
            $before->run('depots_poller', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        }
        $before->run('depots_feeder', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        $depots = $this->pollingDepots();
        $parcels = $this->parcelsOfTenants();
        $feed = $this->feedOfDepots();
        $after = $this->afterTheMove([$depots, $parcels, $feed], $this->withoutTransactionsOfPollersOverSharedStreams());
        $after->runConsoleCommand('ecotone:migration:database:setup', ['initialize' => true]);
        foreach (['tenant_a', 'tenant_b'] as $tenant) {
            $after->runConsoleCommand('ecotone:projection:init', ['name' => 'parcels', 'header' => ["tenant:{$tenant}"]]);
            $after->runConsoleCommand('ecotone:projection:rebuild', ['name' => 'parcels', 'header' => ["tenant:{$tenant}"]]);
        }
        foreach (['tenant_a' => 'depot-2', 'tenant_b' => 'depot-3'] as $tenant => $depot) {
            $after->sendCommandWithRouting('depot.open', $depot, metadata: ['tenant' => $tenant]);
            $after->sendCommandWithRouting('parcel.send', 'parcel-2', metadata: ['tenant' => $tenant]);
            $after->triggerProjection('parcels', ['tenant' => $tenant]);
        }
        foreach (['depots_poller', 'depots_poller', 'depots_feeder', 'depots_feeder', 'feed_consumer'] as $poller) {
            $after->run($poller, ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        }

        self::assertSame(['depot-2', 'depot-3'], $depots->handled);
        self::assertSame(['depot-2', 'depot-3'], $feed->handled);
        self::assertSame(['parcel-1', 'parcel-1', 'parcel-2', 'parcel-2'], $parcels->handled);
    }

    #[TestWith(['depots_poller'])]
    #[TestWith(['depots_feeder'])]
    public function test_a_poller_over_a_shared_stream_needs_its_transaction_turned_off_when_the_tenants_fall_back_to_the_shared_connection(string $poller): void
    {
        $ecotone = $this->afterTheMove([$this->pollingDepots()]);

        try {
            $ecotone->run($poller, ExecutionPollingMetadata::createWithTestingSetup());
            self::fail();
        } catch (InvalidArgumentException $exception) {
            self::assertSame(DatabaseErrorCode::MultiTenantHeaderMissing->value, $exception->getCode());
        }
    }

    public function test_a_polling_projection_over_a_shared_stream_is_rebuilt_without_a_tenant_when_console_commands_run_without_a_transaction(): void
    {
        $depots = $this->pollingDepots();
        $ecotone = $this->afterTheMove([$depots], $this->withoutTransactionsOfPollersOverSharedStreams()->withTransactionOnConsoleCommands(false));
        $ecotone->runConsoleCommand('ecotone:migration:database:setup', ['initialize' => true]);
        $ecotone->sendCommandWithRouting('depot.open', 'depot-1', metadata: ['tenant' => 'tenant_b']);
        $ecotone->run('depots_poller', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        $ecotone->runConsoleCommand('ecotone:projection:rebuild', ['name' => 'depots']);
        $ecotone->run('depots_poller', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertSame(['depot-1', 'depot-1'], $depots->handled);
    }

    public function test_an_event_driven_projection_over_a_shared_stream_handles_every_event_once_for_each_tenant_also_when_the_tenants_fall_back_to_the_shared_connection(): void
    {
        $this->beforeTheMove([$this->eventDrivenDepots()])->sendCommandWithRouting('depot.open', 'depot-1', metadata: ['tenant' => 'tenant_a']);

        $depots = $this->eventDrivenDepots();
        $ecotone = $this->afterTheMove([$depots]);
        $ecotone->runConsoleCommand('ecotone:migration:database:setup', ['initialize' => true]);
        $ecotone->sendCommandWithRouting('depot.open', 'depot-2', metadata: ['tenant' => 'tenant_a']);
        $ecotone->sendCommandWithRouting('depot.open', 'depot-3', metadata: ['tenant' => 'tenant_b']);

        self::assertSame(['depot-1', 'depot-2', 'depot-1', 'depot-2', 'depot-3'], $depots->handled);
    }

    public function test_a_shared_stream_that_does_not_name_the_shared_connection_moves_to_the_tenants_and_a_rebuild_finds_none_of_the_events_stored_before(): void
    {
        $this->beforeTheMove([$this->eventDrivenDepots()])->sendCommandWithRouting('depot.open', 'depot-1', metadata: ['tenant' => 'tenant_a']);

        $depots = $this->eventDrivenDepots();
        $ecotone = $this->boot(
            [$depots, new #[Stream('depot_stream')] class () {
            }, $this->sender('parcel_stream', 'depot_stream')],
            ['shared_connection' => $this->sharedConnection],
            [MultiTenantConfiguration::create('tenant', self::TENANTS)],
        );
        $ecotone->runConsoleCommand('ecotone:migration:database:setup', ['initialize' => true]);
        foreach (['tenant_a', 'tenant_b'] as $tenant) {
            $ecotone->runConsoleCommand('ecotone:projection:init', ['name' => 'depots', 'header' => ["tenant:{$tenant}"]]);
            $ecotone->runConsoleCommand('ecotone:projection:rebuild', ['name' => 'depots', 'header' => ["tenant:{$tenant}"]]);
        }
        $ecotone->sendCommandWithRouting('depot.open', 'depot-2', metadata: ['tenant' => 'tenant_a']);

        self::assertSame(['depot-2'], $depots->handled);
        self::assertSame(['depot-2'], $ecotone->sendQueryWithRouting('depot.opened', metadata: ['tenant' => 'tenant_a']));
        self::assertSame([], $ecotone->sendQueryWithRouting('depot.opened', metadata: ['tenant' => 'tenant_b']));
    }

    public function test_an_event_driven_projection_over_a_shared_stream_handles_every_event_once_when_a_state_storage_of_the_application_keeps_its_position_for_all_tenants(): void
    {
        $depots = $this->eventDrivenDepots();
        $ecotone = $this->afterTheMove([$depots, $this->stateStorageSharedByTenants()]);
        $ecotone->runConsoleCommand('ecotone:migration:database:setup', ['initialize' => true]);
        $ecotone->initializeProjection('depots');
        $ecotone->sendCommandWithRouting('depot.open', 'depot-1', metadata: ['tenant' => 'tenant_a']);
        $ecotone->sendCommandWithRouting('depot.open', 'depot-2', metadata: ['tenant' => 'tenant_b']);

        self::assertSame(['depot-1', 'depot-2'], $depots->handled);
    }

    public function test_a_poller_over_the_events_of_tenants_reads_the_shared_database_when_the_tenants_fall_back_to_the_shared_connection(): void
    {
        $parcels = new #[Projection('parcels'), Polling('parcels_poller'), FromStream('parcel_stream')] class () {
            public array $handled = [];

            #[EventHandler('parcel.sent')]
            public function whenSent(array $event): void
            {
                $this->handled[] = $event['parcelId'];
            }
        };
        $ecotone = $this->afterTheMove([$parcels], DbalConfiguration::createWithDefaults()->withoutTransactionOnAsynchronousEndpoints(['parcels_poller']));
        $ecotone->runConsoleCommand('ecotone:migration:database:setup', ['initialize' => true]);
        $ecotone->sendCommandWithRouting('parcel.send', 'parcel-1', metadata: ['tenant' => 'tenant_a']);

        $ecotone->run('parcels_poller', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        self::assertSame([], $parcels->handled);

        $ecotone->runConsoleCommand('ecotone:projection:backfill', ['name' => 'parcels', 'header' => ['tenant:tenant_a']]);
        self::assertSame(['parcel-1'], $parcels->handled);
    }

    public function test_the_event_store_stays_shared_beside_streams_of_the_tenants_when_it_names_the_shared_connection(): void
    {
        $before = $this->boot(
            [new #[Stream('parcel_stream', connectionReferenceName: 'tenants')] class () {
            }, $this->sender('parcel_stream', EventSourcingConfiguration::DEFAULT_EVENT_STREAM_TABLE_NAME)],
            [DbalConnectionFactory::class => $this->sharedConnection],
            [MultiTenantConfiguration::create('tenant', self::TENANTS, 'tenants')],
        );
        $before->sendCommandWithRouting('depot.open', 'depot-1', metadata: ['tenant' => 'tenant_a']);
        $before->sendCommandWithRouting('parcel.send', 'parcel-1', metadata: ['tenant' => 'tenant_b']);

        $after = $this->boot(
            [new #[Stream('parcel_stream')] class () {
            }, $this->sender('parcel_stream', EventSourcingConfiguration::DEFAULT_EVENT_STREAM_TABLE_NAME)],
            ['shared_connection' => $this->sharedConnection],
            [MultiTenantConfiguration::create('tenant', self::TENANTS), EventSourcingConfiguration::create('shared_connection')],
        );
        $after->runConsoleCommand('ecotone:migration:database:setup', ['initialize' => true]);
        $after->sendCommandWithRouting('depot.open', 'depot-2', metadata: ['tenant' => 'tenant_b']);

        self::assertSame(['depot-1', 'depot-2'], $after->sendQueryWithRouting('depot.opened', metadata: ['tenant' => 'tenant_a']));
        self::assertSame([], $after->sendQueryWithRouting('parcel.sent', metadata: ['tenant' => 'tenant_a']));
        self::assertSame(['parcel-1'], $after->sendQueryWithRouting('parcel.sent', metadata: ['tenant' => 'tenant_b']));
    }

    public function test_an_application_naming_the_tenants_everywhere_works_once_the_name_is_removed_everywhere(): void
    {
        $couriers = new class () {
            #[WithoutDatabaseTransaction]
            #[CommandHandler('couriers.set_up')]
            public function setUp(#[CurrentConnection('tenants')] Connection $connection): void
            {
                $connection->executeStatement('CREATE TABLE couriers (name VARCHAR(50))');
            }

            #[Asynchronous('couriers_channel')]
            #[CommandHandler('courier.hire', endpointId: 'courier.hiring')]
            public function hire(string $name, #[Reference] CouriersOfTheNamedTenants $couriers): void
            {
                $couriers->add($name);
            }
        };
        $emitting = new #[Projection('parcels'), Partitioned, FromStream(EventSourcingConfiguration::DEFAULT_EVENT_STREAM_TABLE_NAME, 'parcel'), EmitToStream('parcel_notices', connectionReferenceName: 'tenants')] class () {
            #[EventHandler('parcel.sent')]
            public function whenSent(array $event, EventStreamEmitter $emitter): void
            {
                $emitter->emit([Event::createWithType('parcel.noticed', ['parcelId' => $event['parcelId']])]);
            }
        };
        $named = fn (array $projections): FlowTestSupport => $this->boot(
            [$couriers, $this->sender(EventSourcingConfiguration::DEFAULT_EVENT_STREAM_TABLE_NAME, null), ...$projections],
            [DbalConnectionFactory::class => $this->sharedConnection],
            [
                MultiTenantConfiguration::create('tenant', self::TENANTS, 'tenants'),
                EventSourcingConfiguration::create('tenants'),
                DbalConfiguration::createWithDefaults()
                    ->withDefaultConnectionReferenceNames([DbalConnectionReference::DEFAULT, 'tenants'])
                    ->withDeadLetter(true, DbalConnectionReference::DEFAULT)
                    ->withDeduplication(connectionReference: DbalConnectionReference::DEFAULT),
                DbalBackedMessageChannelBuilder::create('couriers_channel', 'tenants'),
            ],
            [CouriersOfTheNamedTenants::class],
        );
        $before = $named([]);
        foreach (['tenant_a', 'tenant_b'] as $tenant) {
            $before->sendCommandWithRouting('couriers.set_up', metadata: ['tenant' => $tenant]);
            $before->sendCommandWithRouting('parcel.send', 'parcel-1', metadata: ['tenant' => $tenant]);
        }
        try {
            $named([$emitting]);
            self::fail();
        } catch (ConfigurationException $exception) {
            self::assertSame(DbalProjectingErrorCode::ProjectionStateSharedByTenants->value, $exception->getCode());
        }

        $couriers = new class () {
            #[Asynchronous('couriers_channel')]
            #[CommandHandler('courier.hire', endpointId: 'courier.hiring')]
            public function hire(string $name, #[Reference] CouriersOfTheDefaultConnection $couriers): void
            {
                $couriers->add($name);
            }

            #[QueryHandler('courier.names')]
            public function names(#[Reference] CouriersOfTheDefaultConnection $couriers): array
            {
                return $couriers->names();
            }

            #[QueryHandler('courier.count')]
            public function count(#[CurrentConnection] Connection $connection): int
            {
                return (int) $connection->fetchOne('SELECT COUNT(*) FROM couriers');
            }

            #[QueryHandler('parcel.noticed')]
            public function noticed(#[Reference] EventStore $eventStore): array
            {
                return array_map(static fn (Event $event): string => $event->getPayload()['parcelId'], [...$eventStore->load('parcel_notices')]);
            }
        };
        $emitting = new #[Projection('parcels'), Partitioned, FromStream(EventSourcingConfiguration::DEFAULT_EVENT_STREAM_TABLE_NAME, 'parcel'), EmitToStream('parcel_notices')] class () {
            #[EventHandler('parcel.sent')]
            public function whenSent(array $event, EventStreamEmitter $emitter): void
            {
                $emitter->emit([Event::createWithType('parcel.noticed', ['parcelId' => $event['parcelId']])]);
            }
        };
        $after = $this->boot(
            [$couriers, $emitting, $this->sender(EventSourcingConfiguration::DEFAULT_EVENT_STREAM_TABLE_NAME, null)],
            ['shared_connection' => $this->sharedConnection],
            [
                MultiTenantConfiguration::create('tenant', self::TENANTS),
                EventSourcingConfiguration::create(),
                $this->transactionsOnBothConnections(),
                DbalBackedMessageChannelBuilder::create('couriers_channel', 'shared_connection'),
            ],
            [CouriersOfTheDefaultConnection::class],
        );
        $after->runConsoleCommand('ecotone:migration:database:setup', ['initialize' => true]);
        foreach (['tenant_a', 'tenant_b'] as $tenant) {
            $after->runConsoleCommand('ecotone:projection:init', ['name' => 'parcels', 'header' => ["tenant:{$tenant}"]]);
            $after->runConsoleCommand('ecotone:projection:rebuild', ['name' => 'parcels', 'header' => ["tenant:{$tenant}"]]);
            $after->sendCommandWithRouting('parcel.send', 'parcel-2', metadata: ['tenant' => $tenant]);
            $after->triggerProjection('parcels', ['tenant' => $tenant]);
        }
        $after->sendCommandWithRouting('courier.hire', 'Ann', metadata: ['tenant' => 'tenant_b']);
        $after->run('couriers_channel', ExecutionPollingMetadata::createWithTestingSetup());

        self::assertSame(['Ann'], $after->sendQueryWithRouting('courier.names', metadata: ['tenant' => 'tenant_b']));
        self::assertSame(0, $after->sendQueryWithRouting('courier.count', metadata: ['tenant' => 'tenant_a']));
        foreach (['tenant_a', 'tenant_b'] as $tenant) {
            self::assertContains('parcel-2', $after->sendQueryWithRouting('parcel.noticed', metadata: ['tenant' => $tenant]));
        }
    }

    public function test_what_a_failing_handler_stored_on_either_connection_is_rolled_back_when_transactions_name_both(): void
    {
        $handler = new class () {
            #[CommandHandler('depot.close')]
            public function close(string $depot, #[Reference] DocumentStore $documentStore, #[Reference] EventStore $eventStore): void
            {
                $documentStore->addDocument('depots', $depot, '{"open":false}');
                $eventStore->appendTo(EventSourcingConfiguration::DEFAULT_EVENT_STREAM_TABLE_NAME, [Event::createWithType('depot.closed', ['depot' => $depot])]);

                throw new RuntimeException('closing failed');
            }

            #[QueryHandler('depot.stored')]
            public function stored(string $depot, #[Reference] DocumentStore $documentStore, #[Reference] EventStore $eventStore): array
            {
                return [$documentStore->findDocument('depots', $depot), [...$eventStore->load(EventSourcingConfiguration::DEFAULT_EVENT_STREAM_TABLE_NAME)]];
            }
        };
        $ecotone = $this->boot(
            [$handler],
            ['shared_connection' => $this->sharedConnection],
            [MultiTenantConfiguration::create('tenant', self::TENANTS), $this->transactionsOnBothConnections()],
        );

        try {
            $ecotone->sendCommandWithRouting('depot.close', 'warsaw', metadata: ['tenant' => 'tenant_b']);
            self::fail();
        } catch (RuntimeException $exception) {
            self::assertSame('closing failed', $exception->getMessage());
        }

        self::assertSame([null, []], $ecotone->sendQueryWithRouting('depot.stored', 'warsaw', metadata: ['tenant' => 'tenant_b']));
    }

    public function test_the_former_default_connection_left_registered_as_it_was_changes_nothing_for_the_tenants(): void
    {
        $parcels = $this->parcelsOfTenants();
        $ecotone = $this->boot(
            [$parcels, new #[Stream('parcel_stream')] class () {
            }, $this->sender('parcel_stream', null)],
            [DbalConnectionFactory::class => $this->sharedConnection, 'shared_connection' => $this->sharedConnection],
            [MultiTenantConfiguration::create('tenant', self::TENANTS)],
        );

        foreach (['tenant_a', 'tenant_b'] as $tenant) {
            $ecotone->sendCommandWithRouting('parcel.send', 'parcel-1', metadata: ['tenant' => $tenant]);
            $ecotone->triggerProjection('parcels', ['tenant' => $tenant]);
        }

        self::assertSame(['parcel-1', 'parcel-1'], $parcels->handled);
    }

    private function transactionsOnBothConnections(): DbalConfiguration
    {
        return DbalConfiguration::createWithDefaults()
            ->withDefaultConnectionReferenceNames(['shared_connection', DbalConnectionReference::DEFAULT])
            ->withDocumentStore(connectionReference: 'shared_connection')
            ->withDeadLetter(true, 'shared_connection')
            ->withDeduplication(connectionReference: 'shared_connection');
    }

    private function withoutTransactionsOfPollersOverSharedStreams(): DbalConfiguration
    {
        return DbalConfiguration::createWithDefaults()
            ->withoutTransactionOnAsynchronousEndpoints(['depots_poller', 'depots_feeder', 'feed_consumer'])
            ->withDeduplication(connectionReference: 'shared_connection');
    }

    private function beforeTheMove(array $services): FlowTestSupport
    {
        return $this->boot(
            [...$services, new #[Stream('parcel_stream', connectionReferenceName: 'tenants')] class () {
            }, new #[Stream('depot_stream')] class () {
            }, $this->sender('parcel_stream', 'depot_stream')],
            [DbalConnectionFactory::class => $this->sharedConnection],
            [MultiTenantConfiguration::create('tenant', self::TENANTS, 'tenants'), ...$this->feederOfDepots()],
        );
    }

    private function afterTheMove(array $services, ?DbalConfiguration $configuration = null): FlowTestSupport
    {
        return $this->boot(
            [...$services, new #[Stream('parcel_stream')] class () {
            }, new #[Stream('depot_stream', connectionReferenceName: 'shared_connection')] class () {
            }, $this->sender('parcel_stream', 'depot_stream')],
            ['shared_connection' => $this->sharedConnection],
            [
                MultiTenantConfiguration::createWithDefaultConnection('tenant', self::TENANTS, 'shared_connection'),
                $configuration ?? DbalConfiguration::createWithDefaults(),
                ...$this->feederOfDepots(),
            ],
        );
    }

    private function feederOfDepots(): array
    {
        return [
            SimpleMessageChannelBuilder::createStreamingChannel('depots_feed'),
            EventStreamingChannelAdapter::create(streamChannelName: 'depots_feed', endpointId: 'depots_feeder', fromStream: 'depot_stream'),
        ];
    }

    private function feedOfDepots(): object
    {
        return new class () {
            public array $handled = [];

            #[InternalHandler(inputChannelName: 'depots_feed', endpointId: 'feed_consumer')]
            public function whenOpened(array $event): void
            {
                $this->handled[] = $event['depot'];
            }
        };
    }

    private function pollingDepots(): object
    {
        return new #[Projection('depots'), Polling('depots_poller'), FromStream('depot_stream')] class () {
            public array $handled = [];

            #[EventHandler('depot.opened')]
            public function whenOpened(array $event): void
            {
                $this->handled[] = $event['depot'];
            }
        };
    }

    private function eventDrivenDepots(): object
    {
        return new #[Projection('depots'), FromStream('depot_stream')] class () {
            public array $handled = [];

            #[EventHandler('depot.opened')]
            public function whenOpened(array $event): void
            {
                $this->handled[] = $event['depot'];
            }
        };
    }

    private function parcelsOfTenants(): object
    {
        return new #[Projection('parcels'), Partitioned, FromStream('parcel_stream', 'parcel')] class () {
            public array $handled = [];

            #[EventHandler('parcel.sent')]
            public function whenSent(array $event): void
            {
                $this->handled[] = $event['parcelId'];
            }
        };
    }

    private function stateStorageSharedByTenants(): object
    {
        return new #[StateStorage] class () implements ProjectionStateStorage {
            private ?ProjectionPartitionState $state = null;

            public function canHandle(string $projectionName): bool
            {
                return $projectionName === 'depots';
            }

            public function loadPartition(string $projectionName, ?string $partitionKey = null): ?ProjectionPartitionState
            {
                return $this->state;
            }

            public function initPartition(string $projectionName, ?string $partitionKey = null): ?ProjectionPartitionState
            {
                return $this->state ??= new ProjectionPartitionState(projectionName: $projectionName, partitionKey: $partitionKey, lastPosition: null, userState: null, status: ProjectionInitializationStatus::UNINITIALIZED, version: 0);
            }

            public function savePartition(ProjectionPartitionState $projectionState): void
            {
                $this->state = $projectionState;
            }

            public function delete(string $projectionName): void
            {
                $this->state = null;
            }

            public function init(string $projectionName): void
            {
            }

            public function beginTransaction(): Transaction
            {
                return new NoOpTransaction();
            }
        };
    }

    private function sender(string $parcelStream, ?string $depotStream): object
    {
        return new class ($parcelStream, $depotStream) {
            public function __construct(private string $parcelStream, private ?string $depotStream)
            {
            }

            #[CommandHandler('parcel.send')]
            public function send(string $parcelId, #[Header('tenant')] string $tenant, #[Reference] EventStore $eventStore): void
            {
                $eventStore->appendTo($this->parcelStream, [Event::createWithType(eventType: 'parcel.sent', event: ['parcelId' => $parcelId], metadata: ['_aggregate_type' => 'parcel', '_aggregate_id' => $parcelId, '_aggregate_version' => 1, 'tenant' => $tenant])]);
            }

            #[CommandHandler('depot.open')]
            public function open(string $depot, #[Reference] EventStore $eventStore, EventBus $eventBus): void
            {
                $eventStore->appendTo($this->depotStream, [Event::createWithType(eventType: 'depot.opened', event: ['depot' => $depot])]);
                $eventBus->publishWithRouting('depot.opened', ['depot' => $depot]);
            }

            #[QueryHandler('parcel.sent')]
            public function parcels(#[Reference] EventStore $eventStore): array
            {
                return array_map(static fn (Event $event): string => $event->getPayload()['parcelId'], [...$eventStore->load($this->parcelStream)]);
            }

            #[QueryHandler('depot.opened')]
            public function depots(#[Reference] EventStore $eventStore): array
            {
                return array_map(static fn (Event $event): string => $event->getPayload()['depot'], [...$eventStore->load($this->depotStream)]);
            }
        };
    }

    private function boot(array $services, array $connections, array $extensionObjects, array $classes = []): FlowTestSupport
    {
        return EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [...array_map(get_class(...), $services), ...$classes],
            containerOrAvailableServices: [
                ...$services,
                ...$connections,
                'tenant_a_connection' => $this->connectionForTenantA(),
                'tenant_b_connection' => $this->connectionForTenantB(),
            ],
            extensionObjects: $extensionObjects,
            enabledModules: [ModulePackageList::DBAL_PACKAGE, ModulePackageList::EVENT_SOURCING_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }
}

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
interface CouriersOfTheNamedTenants
{
    #[DbalWrite('INSERT INTO couriers VALUES (:name)', 'tenants')]
    public function add(string $name): void;
}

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
interface CouriersOfTheDefaultConnection
{
    #[DbalWrite('INSERT INTO couriers VALUES (:name)')]
    public function add(string $name): void;

    #[DbalQuery('SELECT name FROM couriers', fetchMode: FetchMode::FIRST_COLUMN)]
    public function names(): array;
}
