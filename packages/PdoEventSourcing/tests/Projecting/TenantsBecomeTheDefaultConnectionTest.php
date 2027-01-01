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
use Ecotone\Api\Dbal\MultiTenantConnectionFactory;
use Ecotone\Api\ErrorCode\ProjectingErrorCode;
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
use Ecotone\Api\ExtensionObject\TestConfiguration;
use Ecotone\Api\Gateway\DocumentStore;
use Ecotone\Api\Gateway\EventBus;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Projecting\EventStreamingChannelAdapter;
use Ecotone\Api\Projecting\FromStream;
use Ecotone\Api\Projecting\PartitionAggregateId;
use Ecotone\Api\Projecting\Partitioned;
use Ecotone\Api\Projecting\PartitionProvider as PartitionProviderAttribute;
use Ecotone\Api\Projecting\Projection;
use Ecotone\Api\Projecting\ProjectionReset;
use Ecotone\Api\Projecting\StateStorage;
use Ecotone\Api\Projecting\StreamSource as StreamSourceAttribute;
use Ecotone\Messaging\Config\ConfigurationException;
use Ecotone\Messaging\Support\InvalidArgumentException;
use Ecotone\Projecting\NoOpTransaction;
use Ecotone\Projecting\PartitionProvider;
use Ecotone\Projecting\ProjectionInitializationStatus;
use Ecotone\Projecting\ProjectionPartitionState;
use Ecotone\Projecting\ProjectionStateStorage;
use Ecotone\Projecting\StreamFilter;
use Ecotone\Projecting\StreamPage;
use Ecotone\Projecting\StreamSource;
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
        $before->sendCommandWithRouting(routingKey: 'depot.open', command: 'depot-1', metadata: ['tenant' => 'tenant_a']);
        $before->sendCommandWithRouting(routingKey: 'parcel.send', command: 'parcel-1', metadata: ['tenant' => 'tenant_a']);
        $before->sendCommandWithRouting(routingKey: 'parcel.send', command: 'parcel-1', metadata: ['tenant' => 'tenant_b']);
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
            $after->sendCommandWithRouting(routingKey: 'depot.open', command: $depot, metadata: ['tenant' => $tenant]);
            $after->sendCommandWithRouting(routingKey: 'parcel.send', command: 'parcel-2', metadata: ['tenant' => $tenant]);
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
        $this->assertFailsWithoutTenant($poller, DbalConfiguration::createWithDefaults()->withDeduplication(connectionReference: 'shared_connection'));
    }

    public function test_an_adapter_over_a_shared_stream_needs_the_deduplication_on_the_shared_connection_too(): void
    {
        $this->assertFailsWithoutTenant('depots_feeder', DbalConfiguration::createWithDefaults()->withoutTransactionOnAsynchronousEndpoints(['depots_feeder']));
    }

    public function test_a_polling_projection_over_a_shared_stream_is_rebuilt_without_a_tenant_when_console_commands_run_without_a_transaction(): void
    {
        $depots = $this->pollingDepots();
        $before = $this->beforeTheMove([$depots]);
        $before->sendCommandWithRouting(routingKey: 'depot.open', command: 'depot-1', metadata: ['tenant' => 'tenant_b']);
        $before->run('depots_poller', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        $after = $this->afterTheMove([$depots], $this->withoutTransactionsOfPollersOverSharedStreams()->withTransactionOnConsoleCommands(false));
        $after->runConsoleCommand('ecotone:migration:database:setup', ['initialize' => true]);
        $after->runConsoleCommand('ecotone:projection:rebuild', ['name' => 'depots']);
        $after->run('depots_poller', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertSame(['depot-1', 'depot-1'], $depots->handled);
    }

    public function test_an_event_driven_projection_over_a_shared_stream_fails_until_it_is_initialized_and_then_handles_every_event_once_for_each_tenant(): void
    {
        $depots = $this->eventDrivenDepots();
        $this->beforeTheMove([$depots])->sendCommandWithRouting(routingKey: 'depot.open', command: 'depot-1', metadata: ['tenant' => 'tenant_a']);
        self::assertSame(['depot-1'], $depots->handled);

        $after = $this->afterTheMove([$depots]);
        $after->runConsoleCommand('ecotone:migration:database:setup', ['initialize' => true]);
        try {
            $after->triggerProjection('depots', ['tenant' => 'tenant_a']);
            self::fail();
        } catch (ConfigurationException $exception) {
            self::assertSame(ProjectingErrorCode::ProjectionNotInitialized->value, $exception->getCode());
        }
        self::assertSame(['depot-1'], $depots->handled);

        foreach (['tenant_a', 'tenant_b'] as $tenant) {
            $after->runConsoleCommand('ecotone:projection:init', ['name' => 'depots', 'header' => ["tenant:{$tenant}"]]);
            $after->runConsoleCommand('ecotone:projection:rebuild', ['name' => 'depots', 'header' => ["tenant:{$tenant}"]]);
            self::assertSame(['depot-1'], $depots->handled);
        }

        $after->sendCommandWithRouting(routingKey: 'depot.open', command: 'depot-2', metadata: ['tenant' => 'tenant_a']);
        self::assertSame(['depot-1', 'depot-2'], $depots->handled);

        $after->sendCommandWithRouting(routingKey: 'depot.open', command: 'depot-3', metadata: ['tenant' => 'tenant_b']);
        self::assertSame(['depot-1', 'depot-2', 'depot-2', 'depot-3'], $depots->handled);
    }

    public function test_a_command_fails_and_its_event_stays_when_it_runs_an_event_driven_projection_over_a_shared_stream_that_is_not_initialized_for_its_tenant(): void
    {
        $depots = $this->eventDrivenDepots();
        $after = $this->afterTheMove([$depots]);
        $after->runConsoleCommand('ecotone:migration:database:setup', ['initialize' => true]);

        try {
            $after->sendCommandWithRouting(routingKey: 'depot.open', command: 'depot-1', metadata: ['tenant' => 'tenant_a']);
            self::fail();
        } catch (ConfigurationException $exception) {
            self::assertSame(ProjectingErrorCode::ProjectionNotInitialized->value, $exception->getCode());
        }

        self::assertSame(['depot-1'], $after->sendQueryWithRouting('depot.opened', metadata: ['tenant' => 'tenant_a']));
    }

    public function test_a_shared_stream_that_does_not_name_the_shared_connection_moves_to_the_tenants_and_a_rebuild_finds_none_of_the_events_stored_before(): void
    {
        $this->beforeTheMove([$this->eventDrivenDepots()])->sendCommandWithRouting(routingKey: 'depot.open', command: 'depot-1', metadata: ['tenant' => 'tenant_a']);

        $depots = $this->eventDrivenDepots();
        $ecotone = $this->boot(
            services: [$depots, new #[Stream('depot_stream')] class () {
            }, $this->sender('parcel_stream', 'depot_stream')],
            connections: ['shared_connection' => $this->sharedConnection],
            extensionObjects: [MultiTenantConfiguration::create('tenant', self::TENANTS)],
            setUpTables: false,
        );
        $ecotone->runConsoleCommand('ecotone:migration:database:setup', ['initialize' => true]);
        foreach (['tenant_a', 'tenant_b'] as $tenant) {
            $ecotone->runConsoleCommand('ecotone:projection:init', ['name' => 'depots', 'header' => ["tenant:{$tenant}"]]);
            $ecotone->runConsoleCommand('ecotone:projection:rebuild', ['name' => 'depots', 'header' => ["tenant:{$tenant}"]]);
        }
        $ecotone->sendCommandWithRouting(routingKey: 'depot.open', command: 'depot-2', metadata: ['tenant' => 'tenant_a']);

        self::assertSame(['depot-2'], $depots->handled);
        self::assertSame(['depot-2'], $ecotone->sendQueryWithRouting('depot.opened', metadata: ['tenant' => 'tenant_a']));
        self::assertSame([], $ecotone->sendQueryWithRouting('depot.opened', metadata: ['tenant' => 'tenant_b']));
    }

    #[TestWith(['global'])]
    #[TestWith(['partitioned'])]
    public function test_an_event_driven_projection_over_a_shared_stream_handles_every_event_once_when_a_state_storage_of_the_application_is_filled_by_one_rebuild_for_all_tenants(string $kind): void
    {
        $depots = $kind === 'global' ? $this->eventDrivenDepots() : $this->partitionedDepots();
        $before = $this->beforeTheMove([$depots]);
        $before->sendCommandWithRouting(routingKey: 'depot.open', command: 'depot-1', metadata: ['tenant' => 'tenant_a']);
        $before->triggerProjection('depots');
        self::assertSame(['depot-1'], $depots->handled);

        $after = $this->afterTheMove([$depots, $this->stateStorageSharedByTenants()]);
        $after->runConsoleCommand('ecotone:migration:database:setup', ['initialize' => true]);
        $after->runConsoleCommand('ecotone:projection:init', ['name' => 'depots', 'header' => ['tenant:tenant_a']]);
        $after->runConsoleCommand('ecotone:projection:rebuild', ['name' => 'depots', 'header' => ['tenant:tenant_a']]);
        self::assertSame(['depot-1'], $depots->handled);

        foreach (['tenant_a' => 'depot-2', 'tenant_b' => 'depot-3'] as $tenant => $depot) {
            $after->sendCommandWithRouting(routingKey: 'depot.open', command: $depot, metadata: ['tenant' => $tenant]);
            $after->triggerProjection('depots', ['tenant' => $tenant]);
        }
        self::assertSame(['depot-1', 'depot-2', 'depot-3'], $depots->handled);
    }

    public function test_an_event_driven_projection_over_a_shared_stream_counts_its_history_twice_when_the_state_storage_of_the_application_is_initialized_only(): void
    {
        $depots = $this->eventDrivenDepots();
        $this->beforeTheMove([$depots])->sendCommandWithRouting(routingKey: 'depot.open', command: 'depot-1', metadata: ['tenant' => 'tenant_a']);

        $after = $this->afterTheMove([$depots, $this->stateStorageSharedByTenants()]);
        $after->runConsoleCommand('ecotone:migration:database:setup', ['initialize' => true]);
        $after->runConsoleCommand('ecotone:projection:init', ['name' => 'depots', 'header' => ['tenant:tenant_a']]);
        $after->sendCommandWithRouting(routingKey: 'depot.open', command: 'depot-2', metadata: ['tenant' => 'tenant_a']);

        self::assertSame(['depot-1', 'depot-1', 'depot-2'], $depots->handled);
    }

    public function test_a_projection_partitioned_by_the_tenant_is_rebuilt_by_a_partition_provider_that_returns_the_active_tenant(): void
    {
        $parcels = $this->parcelsPartitionedByTenant();
        $source = $this->streamSourceOfEveryTenant(['tenant_a' => ['parcel-1'], 'tenant_b' => ['parcel-1']]);
        $before = $this->beforeTheMove([$parcels, $source]);
        foreach (['tenant_a', 'tenant_b'] as $tenant) {
            $before->publishEventWithRouting(routingKey: 'parcel.sent', event: ['parcelId' => 'parcel-1'], metadata: ['tenant' => $tenant]);
        }
        self::assertSame(['tenant_a' => ['parcel-1'], 'tenant_b' => ['parcel-1']], $parcels->handled);

        $activeTenant = $this->partitionProviderOfTheActiveTenant(['tenant_a' => ['tenant_a'], 'tenant_b' => ['tenant_b']]);
        $after = $this->afterTheMove([$parcels, $source, $activeTenant]);
        $activeTenant->tenants = $after->getServiceFromContainer(MultiTenantConnectionFactory::class);
        $after->runConsoleCommand('ecotone:migration:database:setup', ['initialize' => true]);
        foreach (['tenant_a', 'tenant_b'] as $tenant) {
            $after->runConsoleCommand('ecotone:projection:init', ['name' => 'parcels', 'header' => ["tenant:{$tenant}"]]);
            $after->runConsoleCommand('ecotone:projection:rebuild', ['name' => 'parcels', 'header' => ["tenant:{$tenant}"]]);
        }
        self::assertSame(['tenant_a' => ['parcel-1'], 'tenant_b' => ['parcel-1']], $parcels->handled);

        $source->parcels['tenant_b'][] = 'parcel-2';
        $after->publishEventWithRouting(routingKey: 'parcel.sent', event: ['parcelId' => 'parcel-2'], metadata: ['tenant' => 'tenant_b']);
        self::assertSame(['tenant_a' => ['parcel-1'], 'tenant_b' => ['parcel-1', 'parcel-2']], $parcels->handled);
    }

    public function test_a_projection_partitioned_by_another_header_is_rebuilt_by_a_partition_provider_that_returns_the_partitions_of_the_active_tenant(): void
    {
        $regions = ['tenant_a' => ['north', 'east'], 'tenant_b' => ['south']];
        $parcels = new #[Projection('parcels'), Partitioned('region'), FromStream('depot_stream', 'parcel')] class () {
            public array $handled = [];

            #[EventHandler('parcel.sent')]
            public function whenSent(array $event): void
            {
                $this->handled[] = $event['parcelId'];
            }
        };
        $source = $this->streamSourceOfEveryTenant(['north' => ['parcel-1'], 'east' => ['parcel-2'], 'south' => ['parcel-3']]);
        $activeTenant = $this->partitionProviderOfTheActiveTenant($regions);
        $after = $this->afterTheMove([$parcels, $source, $activeTenant]);
        $activeTenant->tenants = $after->getServiceFromContainer(MultiTenantConnectionFactory::class);
        $after->runConsoleCommand('ecotone:migration:database:setup', ['initialize' => true]);
        foreach (['tenant_a', 'tenant_b'] as $tenant) {
            $after->runConsoleCommand('ecotone:projection:init', ['name' => 'parcels', 'header' => ["tenant:{$tenant}"]]);
            $after->runConsoleCommand('ecotone:projection:rebuild', ['name' => 'parcels', 'header' => ["tenant:{$tenant}"]]);
        }
        self::assertSame(['parcel-1', 'parcel-2', 'parcel-3'], $parcels->handled);

        $source->parcels['south'][] = 'parcel-4';
        $after->publishEventWithRouting(routingKey: 'parcel.sent', event: ['parcelId' => 'parcel-4'], metadata: ['tenant' => 'tenant_b', 'region' => 'south']);
        self::assertSame(['parcel-1', 'parcel-2', 'parcel-3', 'parcel-4'], $parcels->handled);
    }

    public function test_a_projection_partitioned_by_the_tenant_handles_its_history_again_with_the_next_event_when_no_partition_provider_returns_the_tenant(): void
    {
        $parcels = $this->parcelsPartitionedByTenant();
        $source = $this->streamSourceOfEveryTenant(['tenant_a' => ['parcel-1'], 'tenant_b' => ['parcel-1']]);
        $this->beforeTheMove([$parcels, $source])->publishEventWithRouting(routingKey: 'parcel.sent', event: ['parcelId' => 'parcel-1'], metadata: ['tenant' => 'tenant_a']);

        $after = $this->afterTheMove([$parcels, $source]);
        $after->runConsoleCommand('ecotone:migration:database:setup', ['initialize' => true]);
        $after->runConsoleCommand('ecotone:projection:init', ['name' => 'parcels', 'header' => ['tenant:tenant_a']]);
        $after->runConsoleCommand('ecotone:projection:rebuild', ['name' => 'parcels', 'header' => ['tenant:tenant_a']]);
        self::assertSame(['tenant_a' => ['parcel-1']], $parcels->handled);

        $source->parcels['tenant_a'][] = 'parcel-2';
        $after->publishEventWithRouting(routingKey: 'parcel.sent', event: ['parcelId' => 'parcel-2'], metadata: ['tenant' => 'tenant_a']);
        self::assertSame(['tenant_a' => ['parcel-1', 'parcel-1', 'parcel-2']], $parcels->handled);
    }

    public function test_a_projection_that_becomes_partitioned_by_the_tenant_starts_with_the_first_event_of_every_tenant(): void
    {
        $source = $this->streamSourceOfEveryTenant(['north' => ['parcel-1'], 'tenant_a' => ['parcel-1']]);
        $byRegion = new #[Projection('parcels'), Partitioned('region'), FromStream('depot_stream', 'parcel')] class () {
            public array $handled = [];

            #[EventHandler('parcel.sent')]
            public function whenSent(array $event): void
            {
                $this->handled[] = $event['parcelId'];
            }
        };
        $this->beforeTheMove([$byRegion, $source])->publishEventWithRouting(routingKey: 'parcel.sent', event: ['parcelId' => 'parcel-1'], metadata: ['tenant' => 'tenant_a', 'region' => 'north']);
        self::assertSame(['parcel-1'], $byRegion->handled);

        $byTenant = $this->parcelsPartitionedByTenant();
        $this->beforeTheMove([$byTenant, $source], setUpTables: false)->publishEventWithRouting(routingKey: 'parcel.sent', event: ['parcelId' => 'parcel-1'], metadata: ['tenant' => 'tenant_a', 'region' => 'north']);

        self::assertSame(['tenant_a' => ['parcel-1']], $byTenant->handled);
    }

    public function test_naming_another_stream_leaves_out_events_when_the_partitions_a_stream_source_reads_are_not_unique_over_all_tenants(): void
    {
        $source = new #[StreamSourceAttribute] class () implements StreamSource {
            public array $parcelsOfTheActiveTenant = [];

            public function canHandle(string $projectionName): bool
            {
                return $projectionName === 'parcels';
            }

            public function load(string $projectionName, ?string $lastPosition, int $count, ?string $partitionKey = null): StreamPage
            {
                $parcels = array_slice($this->parcelsOfTheActiveTenant, (int) $lastPosition, $count);

                return new StreamPage(
                    array_map(static fn (string $parcelId): Event => Event::createWithType(eventType: 'parcel.sent', event: ['parcelId' => $parcelId]), $parcels),
                    (string) ((int) $lastPosition + count($parcels)),
                );
            }
        };
        $parcels = new #[Projection('parcels'), Partitioned('region'), FromStream('depot_stream', 'parcel')] class () {
            public array $handled = [];

            #[EventHandler('parcel.sent')]
            public function whenSent(array $event): void
            {
                $this->handled[] = $event['parcelId'];
            }
        };
        $ecotone = $this->beforeTheMove([$parcels, $source]);

        foreach (['tenant_a' => 'parcel-1', 'tenant_b' => 'parcel-2'] as $tenant => $parcelId) {
            $source->parcelsOfTheActiveTenant = [$parcelId];
            $ecotone->publishEventWithRouting(routingKey: 'parcel.sent', event: ['parcelId' => $parcelId], metadata: ['tenant' => $tenant, 'region' => 'north']);
        }

        self::assertSame(['parcel-1'], $parcels->handled);
    }

    public function test_a_tenant_that_is_not_configured_writes_to_the_shared_database_when_the_tenants_fall_back_to_it(): void
    {
        $withoutFallback = $this->boot(
            services: [new #[Stream('parcel_stream')] class () {
            }, $this->sender('parcel_stream', null)],
            connections: ['shared_connection' => $this->sharedConnection],
            extensionObjects: [MultiTenantConfiguration::create(tenantHeaderName: 'tenant', tenantToConnectionMapping: self::TENANTS)],
            setUpTables: false,
        );
        $withoutFallback->runConsoleCommand('ecotone:migration:database:setup', ['initialize' => true]);
        try {
            $withoutFallback->sendCommandWithRouting(routingKey: 'parcel.send', command: 'parcel-1', metadata: ['tenant' => 'tenant_c']);
            self::fail();
        } catch (InvalidArgumentException $exception) {
            self::assertSame(DatabaseErrorCode::MultiTenantMappingMissing->value, $exception->getCode());
        }

        $withFallback = $this->afterTheMove([]);
        $withFallback->runConsoleCommand('ecotone:migration:database:setup', ['initialize' => true]);
        $withFallback->sendCommandWithRouting(routingKey: 'parcel.send', command: 'parcel-1', metadata: ['tenant' => 'tenant_c']);

        self::assertSame(['parcel-1'], $withFallback->sendQueryWithRouting('parcel.sent'));
        self::assertSame([], $withFallback->sendQueryWithRouting('parcel.sent', metadata: ['tenant' => 'tenant_a']));
        self::assertSame([], $withFallback->sendQueryWithRouting('parcel.sent', metadata: ['tenant' => 'tenant_b']));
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
        $ecotone = $this->afterTheMove([$parcels], DbalConfiguration::createWithDefaults()->withoutTransactionOnAsynchronousEndpoints(['parcels_poller'])->withTransactionOnConsoleCommands(false));
        $ecotone->runConsoleCommand('ecotone:migration:database:setup', ['initialize' => true]);
        $ecotone->runConsoleCommand('ecotone:projection:init', ['name' => 'parcels']);
        $ecotone->runConsoleCommand('ecotone:projection:init', ['name' => 'parcels', 'header' => ['tenant:tenant_a']]);
        $ecotone->sendCommandWithRouting(routingKey: 'parcel.send', command: 'parcel-1', metadata: ['tenant' => 'tenant_a']);

        $ecotone->run('parcels_poller', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        self::assertSame([], $parcels->handled);

        $ecotone->runConsoleCommand('ecotone:projection:backfill', ['name' => 'parcels', 'header' => ['tenant:tenant_a']]);
        self::assertSame(['parcel-1'], $parcels->handled);
    }

    #[TestWith(['global'])]
    #[TestWith(['partitioned'])]
    #[TestWith(['adapter'])]
    public function test_every_new_event_is_handled_when_a_stream_moves_to_a_connection_that_is_not_multi_tenant_under_a_new_name(string $reader): void
    {
        self::assertSame(['new-1', 'new-2', 'new-3', 'new-4'], $this->handledAfterTheParcelStreamMoved(reader: $reader, streamName: 'shared_parcel_stream'));
    }

    #[TestWith(['global', []])]
    #[TestWith(['partitioned', []])]
    #[TestWith(['partitioned', ['rebuild']])]
    #[TestWith(['adapter', []])]
    public function test_new_events_are_left_out_when_a_stream_moves_to_a_connection_that_is_not_multi_tenant_under_the_same_name(string $reader, array $commands): void
    {
        self::assertSame(['new-4'], $this->handledAfterTheParcelStreamMoved(reader: $reader, streamName: 'parcel_stream', commands: $commands));
    }

    #[TestWith(['global'])]
    #[TestWith(['partitioned'])]
    #[TestWith(['adapter'])]
    public function test_every_new_event_is_handled_when_a_stream_moves_under_the_same_name_once_its_reader_is_deleted_and_initialized(string $reader): void
    {
        self::assertSame(['new-1', 'new-2', 'new-3', 'new-4'], $this->handledAfterTheParcelStreamMoved(reader: $reader, streamName: 'parcel_stream', commands: ['delete', 'init']));
    }

    public function test_the_event_store_stays_shared_beside_streams_of_the_tenants_when_it_names_the_shared_connection(): void
    {
        $before = $this->boot(
            services: [new #[Stream('parcel_stream', connectionReferenceName: 'tenants')] class () {
            }, $this->sender('parcel_stream', EventSourcingConfiguration::DEFAULT_EVENT_STREAM_TABLE_NAME)],
            connections: [DbalConnectionFactory::class => $this->sharedConnection],
            extensionObjects: [MultiTenantConfiguration::create(tenantHeaderName: 'tenant', tenantToConnectionMapping: self::TENANTS, referenceName: 'tenants')],
        );
        $before->sendCommandWithRouting(routingKey: 'depot.open', command: 'depot-1', metadata: ['tenant' => 'tenant_a']);
        $before->sendCommandWithRouting(routingKey: 'parcel.send', command: 'parcel-1', metadata: ['tenant' => 'tenant_b']);

        $after = $this->boot(
            services: [new #[Stream('parcel_stream')] class () {
            }, $this->sender('parcel_stream', EventSourcingConfiguration::DEFAULT_EVENT_STREAM_TABLE_NAME)],
            connections: ['shared_connection' => $this->sharedConnection],
            extensionObjects: [MultiTenantConfiguration::create('tenant', self::TENANTS), EventSourcingConfiguration::create('shared_connection')],
            setUpTables: false,
        );
        $after->runConsoleCommand('ecotone:migration:database:setup', ['initialize' => true]);
        $after->sendCommandWithRouting(routingKey: 'depot.open', command: 'depot-2', metadata: ['tenant' => 'tenant_b']);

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
            services: [$couriers, $this->sender(EventSourcingConfiguration::DEFAULT_EVENT_STREAM_TABLE_NAME, null), ...$projections],
            connections: [DbalConnectionFactory::class => $this->sharedConnection],
            extensionObjects: [
                MultiTenantConfiguration::create(tenantHeaderName: 'tenant', tenantToConnectionMapping: self::TENANTS, referenceName: 'tenants'),
                EventSourcingConfiguration::create('tenants'),
                DbalConfiguration::createWithDefaults()
                    ->withDefaultConnectionReferenceNames([DbalConnectionReference::DEFAULT, 'tenants'])
                    ->withDeadLetter(true, DbalConnectionReference::DEFAULT)
                    ->withDeduplication(connectionReference: DbalConnectionReference::DEFAULT),
                DbalBackedMessageChannelBuilder::create('couriers_channel', 'tenants'),
            ],
            classes: [CouriersOfTheNamedTenants::class],
        );
        $before = $named([]);
        foreach (['tenant_a', 'tenant_b'] as $tenant) {
            $before->sendCommandWithRouting('couriers.set_up', metadata: ['tenant' => $tenant]);
            $before->sendCommandWithRouting(routingKey: 'parcel.send', command: 'parcel-1', metadata: ['tenant' => $tenant]);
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
            services: [$couriers, $emitting, $this->sender(EventSourcingConfiguration::DEFAULT_EVENT_STREAM_TABLE_NAME, null)],
            connections: ['shared_connection' => $this->sharedConnection],
            extensionObjects: [
                MultiTenantConfiguration::create('tenant', self::TENANTS),
                EventSourcingConfiguration::create(),
                $this->transactionsOnBothConnections(),
                DbalBackedMessageChannelBuilder::create('couriers_channel', 'shared_connection'),
            ],
            classes: [CouriersOfTheDefaultConnection::class],
            setUpTables: false,
        );
        $after->runConsoleCommand('ecotone:migration:database:setup', ['initialize' => true]);
        foreach (['tenant_a', 'tenant_b'] as $tenant) {
            $after->runConsoleCommand('ecotone:projection:init', ['name' => 'parcels', 'header' => ["tenant:{$tenant}"]]);
            $after->runConsoleCommand('ecotone:projection:rebuild', ['name' => 'parcels', 'header' => ["tenant:{$tenant}"]]);
            $after->sendCommandWithRouting(routingKey: 'parcel.send', command: 'parcel-2', metadata: ['tenant' => $tenant]);
            $after->triggerProjection('parcels', ['tenant' => $tenant]);
        }
        $after->sendCommandWithRouting(routingKey: 'courier.hire', command: 'Ann', metadata: ['tenant' => 'tenant_b']);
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
                $documentStore->addDocument(collectionName: 'depots', documentId: $depot, document: '{"open":false}');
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
            services: [$handler],
            connections: ['shared_connection' => $this->sharedConnection],
            extensionObjects: [MultiTenantConfiguration::create('tenant', self::TENANTS), $this->transactionsOnBothConnections()],
            setUpTables: false,
        );
        $ecotone->runConsoleCommand('ecotone:migration:database:setup', ['initialize' => true]);

        try {
            $ecotone->sendCommandWithRouting(routingKey: 'depot.close', command: 'warsaw', metadata: ['tenant' => 'tenant_b']);
            self::fail();
        } catch (RuntimeException $exception) {
            self::assertSame('closing failed', $exception->getMessage());
        }

        self::assertSame([null, []], $ecotone->sendQueryWithRouting(routingKey: 'depot.stored', query: 'warsaw', metadata: ['tenant' => 'tenant_b']));
    }

    public function test_the_former_default_connection_left_registered_as_it_was_changes_nothing_for_the_tenants(): void
    {
        $parcels = $this->parcelsOfTenants();
        $ecotone = $this->boot(
            services: [$parcels, new #[Stream('parcel_stream')] class () {
            }, $this->sender('parcel_stream', null)],
            connections: [DbalConnectionFactory::class => $this->sharedConnection, 'shared_connection' => $this->sharedConnection],
            extensionObjects: [MultiTenantConfiguration::create('tenant', self::TENANTS)],
            setUpTables: false,
        );
        $ecotone->runConsoleCommand('ecotone:migration:database:setup', ['initialize' => true]);

        foreach (['tenant_a', 'tenant_b'] as $tenant) {
            $ecotone->runConsoleCommand('ecotone:projection:init', ['name' => 'parcels', 'header' => ["tenant:{$tenant}"]]);
            $ecotone->sendCommandWithRouting(routingKey: 'parcel.send', command: 'parcel-1', metadata: ['tenant' => $tenant]);
            $ecotone->triggerProjection('parcels', ['tenant' => $tenant]);
        }

        self::assertSame(['parcel-1', 'parcel-1'], $parcels->handled);
    }

    /**
     * @param string[] $commands
     * @return string[]
     */
    private function handledAfterTheParcelStreamMoved(string $reader, string $streamName, array $commands = []): array
    {
        $this->sendParcelsAndReadThem(reader: $reader, streamName: 'parcel_stream', stream: new #[Stream('parcel_stream', connectionReferenceName: 'tenant_a_connection')] class () {
        }, parcels: ['old-1', 'old-2', 'old-3']);

        return $this->sendParcelsAndReadThem(reader: $reader, streamName: $streamName, stream: $streamName === 'parcel_stream' ? new #[Stream('parcel_stream')] class () {
        } : new #[Stream('shared_parcel_stream')] class () {
        }, parcels: ['new-1', 'new-2', 'new-3', 'new-4'], commands: $commands);
    }

    /**
     * @param string[] $parcels
     * @param string[] $commands
     * @return string[]
     */
    private function sendParcelsAndReadThem(string $reader, string $streamName, object $stream, array $parcels, array $commands = ['init']): array
    {
        $consumer = match ("{$reader} {$streamName}") {
            'global parcel_stream' => new #[Projection('parcels'), FromStream('parcel_stream')] class () {
                public array $handled = [];

                #[EventHandler('parcel.sent')]
                public function whenSent(array $event): void
                {
                    $this->handled[] = $event['parcelId'];
                }
            },
            'global shared_parcel_stream' => new #[Projection('parcels'), FromStream('shared_parcel_stream')] class () {
                public array $handled = [];

                #[EventHandler('parcel.sent')]
                public function whenSent(array $event): void
                {
                    $this->handled[] = $event['parcelId'];
                }
            },
            'partitioned parcel_stream' => new #[Projection('parcels'), Partitioned, FromStream('parcel_stream', 'parcel')] class () {
                public array $handled = [];

                #[EventHandler('parcel.sent')]
                public function whenSent(array $event): void
                {
                    $this->handled[] = $event['parcelId'];
                }
            },
            'partitioned shared_parcel_stream' => new #[Projection('parcels'), Partitioned, FromStream('shared_parcel_stream', 'parcel')] class () {
                public array $handled = [];

                #[EventHandler('parcel.sent')]
                public function whenSent(array $event): void
                {
                    $this->handled[] = $event['parcelId'];
                }
            },
            default => new class () {
                public array $handled = [];

                #[InternalHandler(inputChannelName: 'parcels_feed', endpointId: 'parcels_consumer')]
                public function whenSent(array $event): void
                {
                    $this->handled[] = $event['parcelId'];
                }
            },
        };
        $sender = new class ($streamName) {
            public function __construct(private string $streamName)
            {
            }

            #[CommandHandler('parcels.send')]
            public function send(array $parcels, #[Reference] EventStore $eventStore): void
            {
                foreach ($parcels as $index => $parcelId) {
                    $eventStore->appendTo($this->streamName, [Event::createWithType(eventType: 'parcel.sent', event: ['parcelId' => $parcelId], metadata: ['_aggregate_type' => 'parcel', '_aggregate_id' => 'parcels-of-ann', '_aggregate_version' => $index + 1])]);
                }
            }
        };
        $ecotone = $this->boot(
            services: [$consumer, $sender, $stream],
            connections: [DbalConnectionFactory::class => $this->sharedConnection],
            extensionObjects: [
                MultiTenantConfiguration::create(tenantHeaderName: 'tenant', tenantToConnectionMapping: self::TENANTS, referenceName: 'tenants'),
                ...($reader === 'adapter' ? [
                    SimpleMessageChannelBuilder::createStreamingChannel('parcels_feed'),
                    EventStreamingChannelAdapter::create(streamChannelName: 'parcels_feed', endpointId: 'parcels_feeder', fromStream: $streamName),
                ] : []),
            ],
            setUpTables: false,
        );
        $ecotone->runConsoleCommand('ecotone:migration:database:setup', ['initialize' => true]);
        foreach ($commands as $command) {
            $ecotone->runConsoleCommand("ecotone:projection:{$command}", ['name' => $reader === 'adapter' ? 'event_streaming_channel_adapter_parcels_feeder' : 'parcels']);
        }
        $ecotone->sendCommandWithRouting('parcels.send', $parcels);
        if ($reader === 'adapter') {
            foreach ([...array_fill(0, count($parcels), 'parcels_feeder'), 'parcels_consumer'] as $endpointId) {
                $ecotone->run($endpointId, ExecutionPollingMetadata::createWithFinishWhenNoMessages());
            }
        } else {
            $ecotone->triggerProjection('parcels');
        }

        return $consumer->handled;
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

    private function assertFailsWithoutTenant(string $poller, DbalConfiguration $configuration): void
    {
        $ecotone = $this->afterTheMove([$this->pollingDepots()], $configuration);
        $ecotone->runConsoleCommand('ecotone:migration:database:setup', ['initialize' => true]);

        try {
            $ecotone->run($poller, ExecutionPollingMetadata::createWithTestingSetup());
            self::fail();
        } catch (InvalidArgumentException $exception) {
            self::assertSame(DatabaseErrorCode::MultiTenantHeaderMissing->value, $exception->getCode());
        }
    }

    private function beforeTheMove(array $services, bool $setUpTables = true): FlowTestSupport
    {
        return $this->boot(
            services: [...$services, new #[Stream('parcel_stream', connectionReferenceName: 'tenants')] class () {
            }, new #[Stream('depot_stream')] class () {
            }, $this->sender('parcel_stream', 'depot_stream')],
            connections: [DbalConnectionFactory::class => $this->sharedConnection],
            extensionObjects: [MultiTenantConfiguration::create(tenantHeaderName: 'tenant', tenantToConnectionMapping: self::TENANTS, referenceName: 'tenants'), ...$this->feederOfDepots()],
            setUpTables: $setUpTables,
        );
    }

    private function afterTheMove(array $services, ?DbalConfiguration $configuration = null): FlowTestSupport
    {
        return $this->boot(
            services: [...$services, new #[Stream('parcel_stream')] class () {
            }, new #[Stream('depot_stream', connectionReferenceName: 'shared_connection')] class () {
            }, $this->sender('parcel_stream', 'depot_stream')],
            connections: ['shared_connection' => $this->sharedConnection],
            extensionObjects: [
                MultiTenantConfiguration::createWithDefaultConnection(tenantHeaderName: 'tenant', tenantToConnectionMapping: self::TENANTS, defaultConnectionName: 'shared_connection'),
                $configuration ?? DbalConfiguration::createWithDefaults(),
                ...$this->feederOfDepots(),
            ],
            setUpTables: false,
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

            #[ProjectionReset]
            public function reset(): void
            {
                $this->handled = [];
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

    private function partitionedDepots(): object
    {
        return new #[Projection('depots'), Partitioned, FromStream('depot_stream', 'depot')] class () {
            public array $handled = [];

            #[EventHandler('depot.opened')]
            public function whenOpened(array $event): void
            {
                $this->handled[] = $event['depot'];
            }

            #[ProjectionReset]
            public function reset(#[PartitionAggregateId] string $depot): void
            {
                $this->handled = array_values(array_diff($this->handled, [$depot]));
            }
        };
    }

    private function parcelsPartitionedByTenant(): object
    {
        return new #[Projection('parcels'), Partitioned('tenant'), FromStream('parcel_stream', 'parcel')] class () {
            public array $handled = [];

            #[EventHandler('parcel.sent')]
            public function whenSent(array $event): void
            {
                $this->handled[$event['tenant']][] = $event['parcelId'];
            }

            #[ProjectionReset]
            public function reset(#[Reference] MultiTenantConnectionFactory $tenants): void
            {
                $this->handled[$tenants->currentActiveTenant()] = [];
            }
        };
    }

    private function streamSourceOfEveryTenant(array $parcels): object
    {
        return new #[StreamSourceAttribute] class ($parcels) implements StreamSource {
            public function __construct(public array $parcels)
            {
            }

            public function canHandle(string $projectionName): bool
            {
                return $projectionName === 'parcels';
            }

            public function load(string $projectionName, ?string $lastPosition, int $count, ?string $partitionKey = null): StreamPage
            {
                $parcels = array_slice($this->parcels[$partitionKey], (int) $lastPosition, $count);

                return new StreamPage(
                    array_map(static fn (string $parcelId): Event => Event::createWithType(eventType: 'parcel.sent', event: ['tenant' => $partitionKey, 'parcelId' => $parcelId]), $parcels),
                    (string) ((int) $lastPosition + count($parcels)),
                );
            }
        };
    }

    private function partitionProviderOfTheActiveTenant(array $partitionsOfTenants): object
    {
        return new #[PartitionProviderAttribute] class ($partitionsOfTenants) implements PartitionProvider {
            public MultiTenantConnectionFactory $tenants;

            public function __construct(private array $partitionsOfTenants)
            {
            }

            public function canHandle(string $projectionName): bool
            {
                return $projectionName === 'parcels';
            }

            public function count(StreamFilter $filter): int
            {
                return count($this->partitionsOfTenants[$this->tenants->currentActiveTenant()]);
            }

            public function partitions(StreamFilter $filter, ?int $limit = null, int $offset = 0): iterable
            {
                yield from array_slice($this->partitionsOfTenants[$this->tenants->currentActiveTenant()], $offset, $limit);
            }
        };
    }

    private function stateStorageSharedByTenants(): object
    {
        return new #[StateStorage] class () implements ProjectionStateStorage {
            private array $states = [];

            public function canHandle(string $projectionName): bool
            {
                return $projectionName === 'depots';
            }

            public function loadPartition(string $projectionName, ?string $partitionKey = null): ?ProjectionPartitionState
            {
                return $this->states[$partitionKey ?? ''] ?? null;
            }

            public function initPartition(string $projectionName, ?string $partitionKey = null): ?ProjectionPartitionState
            {
                return $this->states[$partitionKey ?? ''] ??= new ProjectionPartitionState(projectionName: $projectionName, partitionKey: $partitionKey, lastPosition: null, userState: null, status: ProjectionInitializationStatus::UNINITIALIZED, version: 0);
            }

            public function savePartition(ProjectionPartitionState $projectionState): void
            {
                $this->states[$projectionState->partitionKey ?? ''] = $projectionState;
            }

            public function delete(string $projectionName): void
            {
                $this->states = [];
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
                $eventStore->appendTo($this->depotStream, [Event::createWithType(eventType: 'depot.opened', event: ['depot' => $depot], metadata: ['_aggregate_type' => 'depot', '_aggregate_id' => $depot, '_aggregate_version' => 1])]);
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

    private function boot(array $services, array $connections, array $extensionObjects, array $classes = [], bool $setUpTables = true): FlowTestSupport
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
            testConfiguration: TestConfiguration::createWithDefaults()->withDatabaseTablesSetUpOnBootstrap($setUpTables),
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
