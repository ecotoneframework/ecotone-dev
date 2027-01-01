<?php

declare(strict_types=1);

namespace Test\Ecotone\EventSourcing\Projecting;

use Ecotone\Api\Attribute\AggregateType;
use Ecotone\Api\Attribute\Apply;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Converter;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\EventSourcingAggregate;
use Ecotone\Api\Attribute\EventTag;
use Ecotone\Api\Attribute\Header;
use Ecotone\Api\Attribute\Headers;
use Ecotone\Api\Attribute\Identifier;
use Ecotone\Api\Attribute\InternalHandler;
use Ecotone\Api\Attribute\NamedEvent;
use Ecotone\Api\Attribute\Polling;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\Attribute\Reference;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\Dbal\ErrorCode\DatabaseErrorCode;
use Ecotone\Api\Dbal\ExtensionObject\DbalBackedMessageChannelBuilder;
use Ecotone\Api\Dbal\ExtensionObject\DbalConfiguration;
use Ecotone\Api\Dbal\ExtensionObject\MultiTenantConfiguration;
use Ecotone\Api\Dbal\MultiTenantConnectionFactory;
use Ecotone\Api\EventSourcing\DynamicConsistencyBoundaryConfiguration;
use Ecotone\Api\EventSourcing\EmitToStream;
use Ecotone\Api\EventSourcing\ErrorCode\DbalProjectingErrorCode;
use Ecotone\Api\EventSourcing\Event;
use Ecotone\Api\EventSourcing\EventSourcingConfiguration;
use Ecotone\Api\EventSourcing\EventStore;
use Ecotone\Api\EventSourcing\Stream;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\ExtensionObject\TestConfiguration;
use Ecotone\Api\Gateway\DocumentStore;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Modelling\WithAggregateVersioning;
use Ecotone\Api\Projecting\EventStreamingChannelAdapter;
use Ecotone\Api\Projecting\FromAggregateStream;
use Ecotone\Api\Projecting\FromStream;
use Ecotone\Api\Projecting\FromTaggedStream;
use Ecotone\Api\Projecting\Partitioned;
use Ecotone\Api\Projecting\Projection;
use Ecotone\Api\Projecting\ProjectionInitialization;
use Ecotone\Api\Projecting\ProjectionReset;
use Ecotone\Api\Projecting\StateStorage;
use Ecotone\Api\Projecting\StreamSource as StreamSourceAttribute;
use Ecotone\EventSourcing\Projecting\PartitionState\DbalProjectionStateStorage;
use Ecotone\Messaging\Config\ConfigurationException;
use Ecotone\Messaging\Support\InvalidArgumentException;
use Ecotone\Projecting\NoOpTransaction;
use Ecotone\Projecting\ProjectionInitializationStatus;
use Ecotone\Projecting\ProjectionPartitionState;
use Ecotone\Projecting\ProjectionStateStorage;
use Ecotone\Projecting\StreamPage;
use Ecotone\Projecting\StreamSource;
use Ecotone\Projecting\Transaction;
use Ecotone\Test\LicenceTesting;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Container\ContainerInterface;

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
final class ProjectionStateSharedByTenantsTest extends ProjectingTestCase
{
    public function test_a_global_projection_over_the_event_store_of_the_tenants_is_refused_at_bootstrap(): void
    {
        $exception = $this->refusalOf(fn () => $this->bootstrap([$this->parcelsProjection()]));

        self::assertSame(DbalProjectingErrorCode::ProjectionStateSharedByTenants->value, $exception->getCode());
        self::assertSame(
            "Refused: projection 'parcels' (stream 'ecotone_event_stream'). "
            . "Each reads events split by tenant on the multi-tenant connection 'tenants' while its state is kept on the default connection, which all tenants share. "
            . 'The position reached for one tenant would be taken for another one, and events would be left out without an error. '
            . 'Before you change anything, read upgrade-2.0.md, "A projection over a multi-tenant connection that is not the default one is refused": it has the steps of every way out. '
            . 'The ways out: '
            . '(1) Keep the state per tenant too, by making the tenants the default connection: MultiTenantConfiguration without a reference name. '
            . '(2) Keep the state per tenant in a #[StateStorage] class of the application that takes the projection (Ecotone Enterprise). '
            . '(3) Store the events on a connection that is not multi-tenant, when they belong to no tenant.',
            $exception->getMessage(),
        );
    }

    public static function connectionsOfTheEventStore(): iterable
    {
        $onTheDefaultConnection = " Other events are on the default connection now and would move to the tenants too, without an error, so register that connection as 'shared_connection' and name it: EventSourcingConfiguration::create('shared_connection').";

        yield 'the default connection' => [DbalConnectionFactory::class, $onTheDefaultConnection];
        yield 'the connection of the tenants' => ['tenants', ''];
        yield 'another connection' => ['tenant_b_connection', ''];
    }

    #[DataProvider('connectionsOfTheEventStore')]
    public function test_the_refusal_names_the_event_store_only_when_it_would_move_from_the_default_connection_to_the_tenants(string $connectionOfTheEventStore, string $whatIsToStay): void
    {
        $stream = new #[Stream('parcel_stream', connectionReferenceName: 'tenants')] class () {
        };

        $exception = $this->refusalOf(fn () => $this->bootstrap([$this->parcelsProjectionOverTheParcelStream(), $stream], EventSourcingConfiguration::create($connectionOfTheEventStore)));

        self::assertStringContainsString("MultiTenantConfiguration without a reference name.{$whatIsToStay} (2)", $exception->getMessage());
    }

    public function test_the_refusal_names_every_declared_stream_that_would_move_from_the_default_connection_to_the_tenants(): void
    {
        $depots = new #[Stream('depot_stream')] class () {
        };
        $couriers = new #[Stream('courier_stream', connectionReferenceName: 'tenant_b_connection')] class () {
        };
        $notices = new #[Projection('notices'), FromStream('depot_stream'), EmitToStream('notice_stream')] class () {
            #[EventHandler('depot.opened')]
            public function whenOpened(array $event): void
            {
            }
        };

        $exception = $this->refusalOf(fn () => $this->bootstrap([$this->parcelsProjection(), $depots, $couriers, $notices]));

        self::assertStringContainsString("name it: connectionReferenceName: 'shared_connection' in the #[Stream] or #[EmitToStream] of 'depot_stream', 'notice_stream'. (2)", $exception->getMessage());
    }

    public function test_every_refused_projection_is_named(): void
    {
        $letters = new #[Projection('letters'), Partitioned, FromStream(EventSourcingConfiguration::DEFAULT_EVENT_STREAM_TABLE_NAME, 'letter')] class () {
            #[EventHandler('letter.sent')]
            public function whenSent(array $event): void
            {
            }
        };

        $exception = $this->refusalOf(fn () => $this->bootstrap([$this->parcelsProjection(), $letters]));

        self::assertStringContainsString("Refused: projection 'parcels' (stream 'ecotone_event_stream'), projection 'letters' (stream 'ecotone_event_stream'). ", $exception->getMessage());
    }

    public function test_a_projection_a_stream_source_reads_for_every_tenant_is_not_named_beside_a_refused_one(): void
    {
        $letters = new #[Projection('letters'), FromStream(EventSourcingConfiguration::DEFAULT_EVENT_STREAM_TABLE_NAME)] class () {
            #[EventHandler('letter.sent')]
            public function whenSent(array $event): void
            {
            }
        };
        $services = [$letters, $this->parcelsProjectionPartitionedByTenant(), $this->streamSourceOfEveryTenant()];

        $atBootstrap = $this->refusalOf(fn () => $this->bootstrap($services));
        $ecotone = $this->bootstrap([...$services, $this->stateStorageKeptPerTenantFor('invoices')], setUpTables: false);
        $atTheFirstRun = $this->refusalOf(fn () => $ecotone->triggerProjection('letters', ['tenant' => 'tenant_a']));

        self::assertStringContainsString("Refused: projection 'letters' (stream 'ecotone_event_stream'). ", $atBootstrap->getMessage());
        self::assertSame($atBootstrap->getMessage(), $atTheFirstRun->getMessage());
    }

    public function test_a_projection_partitioned_by_the_header_of_the_tenant_is_refused_at_bootstrap_when_no_stream_source_of_the_application_is_declared(): void
    {
        $exception = $this->refusalOf(fn () => $this->bootstrap([$this->parcelsProjectionPartitionedByTenant()]));

        self::assertSame(DbalProjectingErrorCode::ProjectionStateSharedByTenants->value, $exception->getCode());
        self::assertStringContainsString("Refused: projection 'parcels' (stream 'ecotone_event_stream'). ", $exception->getMessage());
        self::assertStringContainsString("(4) For #[Partitioned('tenant')]: a #[StreamSource] of the application that takes the projection and reads the events of one tenant for each partition.", $exception->getMessage());
    }

    #[TestWith(['trigger'])]
    #[TestWith(['init'])]
    #[TestWith(['backfill'])]
    #[TestWith(['rebuild'])]
    public function test_a_projection_partitioned_by_the_header_of_the_tenant_is_refused_at_its_first_run_when_the_stream_source_of_the_application_reads_another_projection(string $run): void
    {
        $sourceOfLetters = new #[StreamSourceAttribute] class () implements StreamSource {
            public function canHandle(string $projectionName): bool
            {
                return $projectionName === 'letters';
            }

            public function load(string $projectionName, ?string $lastPosition, int $count, ?string $partitionKey = null): StreamPage
            {
                return new StreamPage([], '');
            }
        };
        $projection = $this->parcelsProjectionPartitionedByTenant();
        $this->bootstrap([])->sendCommandWithRouting(routingKey: 'parcel.send', command: 'parcel-1', metadata: ['tenant' => 'tenant_a']);
        $ecotone = $this->bootstrap([$projection, $sourceOfLetters], setUpTables: false);

        $exception = $this->refusalOf(fn () => $run === 'trigger'
            ? $ecotone->publishEventWithRouting(routingKey: 'parcel.sent', event: ['parcelId' => 'parcel-1'], metadata: ['tenant' => 'tenant_a'])
            : $ecotone->runConsoleCommand("ecotone:projection:{$run}", ['name' => 'parcels', 'header' => ['tenant:tenant_a']]));

        self::assertSame(DbalProjectingErrorCode::ProjectionStateSharedByTenants->value, $exception->getCode());
        self::assertStringContainsString("(4) For #[Partitioned('tenant')]: a #[StreamSource] of the application that takes the projection and reads the events of one tenant for each partition.", $exception->getMessage());
        self::assertSame([], $projection->handled);
    }

    #[TestWith([true, 'parcels'])]
    #[TestWith([false, 'parcels'])]
    #[TestWith([false, null])]
    public function test_a_state_storage_of_the_application_can_wrap_the_one_of_ecotone(bool $withTenants, ?string $takenProjectionName): void
    {
        $projection = $this->parcelsProjection();
        $ecotone = $this->bootstrapWithStateStorageWrappingTheOneOfEcotone(projection: $projection, withTenants: $withTenants, takenProjectionName: $takenProjectionName);

        $ecotone->runConsoleCommand('ecotone:projection:init', ['name' => 'parcels', 'header' => ['tenant:tenant_a']]);
        $ecotone->sendCommandWithRouting(routingKey: 'parcel.store', command: 'parcel-1', metadata: ['tenant' => 'tenant_a']);
        $ecotone->triggerProjection('parcels', ['tenant' => 'tenant_a']);

        self::assertSame(['parcel-1'], $projection->handled);
    }

    #[TestWith(['trigger'])]
    #[TestWith(['init'])]
    #[TestWith(['backfill'])]
    #[TestWith(['rebuild'])]
    #[TestWith(['delete'])]
    public function test_a_projection_over_tenants_is_refused_when_a_state_storage_of_the_application_leaves_the_choice_of_projections_to_the_one_of_ecotone(string $run): void
    {
        $projection = $this->parcelsProjection();
        $ecotone = $this->bootstrapWithStateStorageWrappingTheOneOfEcotone(projection: $projection, withTenants: true, takenProjectionName: null);
        $ecotone->sendCommandWithRouting(routingKey: 'parcel.store', command: 'parcel-1', metadata: ['tenant' => 'tenant_a']);

        $exception = $this->refusalOf(fn () => $run === 'trigger'
            ? $ecotone->triggerProjection('parcels', ['tenant' => 'tenant_a'])
            : $ecotone->runConsoleCommand("ecotone:projection:{$run}", ['name' => 'parcels', 'header' => ['tenant:tenant_a']]));

        self::assertSame(DbalProjectingErrorCode::ProjectionStateSharedByTenants->value, $exception->getCode());
        self::assertSame([], $projection->handled);
    }

    public function test_only_the_projection_that_runs_is_named_when_a_state_storage_of_the_application_is_declared(): void
    {
        $letters = new #[Projection('letters'), FromStream(EventSourcingConfiguration::DEFAULT_EVENT_STREAM_TABLE_NAME)] class () {
            #[EventHandler('letter.sent')]
            public function whenSent(array $event): void
            {
            }
        };
        $ecotone = $this->bootstrap([$this->parcelsProjection(), $letters, $this->stateStorageKeptPerTenantFor('invoices')], extensionObjects: $this->feederOfParcels(), setUpTables: false);
        $ecotone->runConsoleCommand('ecotone:migration:database:setup', ['initialize' => true]);

        $ofTheProjection = $this->refusalOf(fn () => $ecotone->triggerProjection('parcels', ['tenant' => 'tenant_a']));
        $ofTheAdapter = $this->refusalOf(fn () => $ecotone->run('parcels_feeder', ExecutionPollingMetadata::createWithTestingSetup()));

        self::assertStringContainsString("Refused: projection 'parcels' (stream 'ecotone_event_stream'). ", $ofTheProjection->getMessage());
        self::assertStringContainsString("Refused: EventStreamingChannelAdapter 'parcels_feeder' (stream 'ecotone_event_stream'). ", $ofTheAdapter->getMessage());
    }

    public function test_an_adapter_over_the_events_of_the_tenants_is_named_beside_a_refused_projection(): void
    {
        $exception = $this->refusalOf(fn () => $this->bootstrap([$this->parcelsProjection()], extensionObjects: $this->feederOfParcels()));

        self::assertStringContainsString("Refused: projection 'parcels' (stream 'ecotone_event_stream'), EventStreamingChannelAdapter 'parcels_feeder' (stream 'ecotone_event_stream'). ", $exception->getMessage());
        self::assertStringContainsString(' The ways out: (1) ', $exception->getMessage());
        self::assertStringEndsWith(' An EventStreamingChannelAdapter runs for no tenant: store the events it sends on a connection that is not multi-tenant.', $exception->getMessage());
    }

    public function test_a_projection_over_the_stream_of_an_aggregate_on_the_connection_of_the_tenants_is_refused_at_bootstrap(): void
    {
        $projection = new #[Projection('pallets'), Partitioned, FromAggregateStream(PalletForStateSharedByTenantsTest::class)] class () {
            #[EventHandler('pallet.packed')]
            public function whenPacked(array $event): void
            {
            }
        };

        $exception = $this->refusalOf(fn () => $this->bootstrap([$projection], EventSourcingConfiguration::createWithDefaults(), classes: [PalletForStateSharedByTenantsTest::class]));

        self::assertSame(DbalProjectingErrorCode::ProjectionStateSharedByTenants->value, $exception->getCode());
        self::assertStringContainsString("projection 'pallets' (stream 'pallet_stream')", $exception->getMessage());
    }

    #[TestWith(['global'])]
    #[TestWith(['partitioned'])]
    public function test_a_projection_named_with_digits_only_is_refused_by_its_name(string $kind): void
    {
        $projection = match ($kind) {
            'global' => new #[Projection('2024'), FromStream(EventSourcingConfiguration::DEFAULT_EVENT_STREAM_TABLE_NAME)] class () {
                #[EventHandler('parcel.sent')]
                public function whenSent(array $event): void
                {
                }
            },
            'partitioned' => new #[Projection('2024'), Partitioned, FromStream(EventSourcingConfiguration::DEFAULT_EVENT_STREAM_TABLE_NAME, 'parcel')] class () {
                #[EventHandler('parcel.sent')]
                public function whenSent(array $event): void
                {
                }
            },
        };

        $exception = $this->refusalOf(fn () => $this->bootstrap([$projection]));

        self::assertSame(DbalProjectingErrorCode::ProjectionStateSharedByTenants->value, $exception->getCode());
        self::assertStringContainsString("projection '2024' (stream 'ecotone_event_stream')", $exception->getMessage());
    }

    public function test_a_polling_projection_over_tenants_as_the_default_connection_runs_only_when_triggered_with_a_tenant(): void
    {
        $projection = $this->pollingParcelsProjection();
        $ecotone = $this->bootstrap([$projection], EventSourcingConfiguration::create(), multiTenantConfigurations: [self::tenantsRegisteredAs(DbalConnectionFactory::class)], plainConnectionName: 'shared_connection');
        $ecotone->sendCommandWithRouting(routingKey: 'parcel.send', command: 'parcel-1', metadata: ['tenant' => 'tenant_a']);
        $ecotone->sendCommandWithRouting(routingKey: 'parcel.send', command: 'parcel-1', metadata: ['tenant' => 'tenant_b']);

        try {
            $ecotone->run('parcels_poller', ExecutionPollingMetadata::createWithTestingSetup());
            self::fail();
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('Lack of context about tenant', $exception->getMessage());
        }
        self::assertSame([], $projection->handled);

        foreach (['tenant_a', 'tenant_b'] as $tenant) {
            $ecotone->runConsoleCommand('ecotone:projection:backfill', ['name' => 'parcels', 'header' => ["tenant:{$tenant}"]]);
        }

        self::assertSame(['parcel-1', 'parcel-1'], $projection->handled);
    }

    public function test_a_projection_over_events_all_tenants_share_handles_them_once_for_each_tenant_when_the_tenants_are_the_default_connection(): void
    {
        $projection = $this->parcelsProjection();
        $ecotone = $this->bootstrap([$projection], EventSourcingConfiguration::create('shared_connection'), multiTenantConfigurations: [self::tenantsRegisteredAs(DbalConnectionFactory::class)], plainConnectionName: 'shared_connection');
        $ecotone->sendCommandWithRouting(routingKey: 'parcel.send', command: 'parcel-1', metadata: ['tenant' => 'tenant_a']);
        $ecotone->sendCommandWithRouting(routingKey: 'parcel.send', command: 'parcel-2', metadata: ['tenant' => 'tenant_b']);

        $ecotone->triggerProjection('parcels', ['tenant' => 'tenant_a'])->triggerProjection('parcels', ['tenant' => 'tenant_b']);

        self::assertSame(['parcel-1', 'parcel-2', 'parcel-1', 'parcel-2'], $projection->handled);
    }

    public function test_one_of_several_streams_on_the_connection_of_the_tenants_is_enough_to_refuse_the_projection(): void
    {
        $stream = new #[Stream('parcel_stream', connectionReferenceName: 'tenants')] class () {
        };
        $projection = new #[Projection('parcels'), FromStream(EventSourcingConfiguration::DEFAULT_EVENT_STREAM_TABLE_NAME), FromStream('parcel_stream')] class () {
            #[EventHandler('parcel.sent')]
            public function whenSent(array $event): void
            {
            }
        };

        $exception = $this->refusalOf(fn () => $this->bootstrap([$projection, $stream], EventSourcingConfiguration::createWithDefaults()));

        self::assertSame(DbalProjectingErrorCode::ProjectionStateSharedByTenants->value, $exception->getCode());
        self::assertStringContainsString("projection 'parcels' (stream 'parcel_stream')", $exception->getMessage());
    }

    public function test_a_projection_partitioned_by_aggregate_id_over_the_event_store_of_the_tenants_is_refused_at_bootstrap(): void
    {
        $exception = $this->refusalOf(fn () => $this->bootstrap([$this->parcelsProjectionPartitionedByAggregateId()]));

        self::assertSame(DbalProjectingErrorCode::ProjectionStateSharedByTenants->value, $exception->getCode());
        self::assertStringContainsString("Refused: projection 'parcels' (stream 'ecotone_event_stream'). Each reads events split by tenant on the multi-tenant connection 'tenants' while its state is kept on the default connection, which all tenants share. The position reached for one tenant would be taken for another one, and events would be left out without an error. A partitioned projection is refused too, because Ecotone cannot check that no two tenants have the same partition, such as an aggregate id. ", $exception->getMessage());
    }

    public function test_a_projection_partitioned_by_a_tag_over_the_event_store_of_the_tenants_is_refused_at_bootstrap(): void
    {
        $exception = $this->refusalOf(fn () => $this->bootstrap([$this->parcelsProjectionPartitionedByTag(), $this->parcelConverter()], classes: [ParcelWasSealedForStateSharedByTenantsTest::class]));

        self::assertSame(DbalProjectingErrorCode::ProjectionStateSharedByTenants->value, $exception->getCode());
        self::assertStringContainsString("Refused: projection 'parcels' (stream 'ecotone_event_stream'). Each reads events split by tenant on the multi-tenant connection 'tenants' while its state is kept on the default connection, which all tenants share. The position reached for one tenant would be taken for another one, and events would be left out without an error. A partitioned projection is refused too, because Ecotone cannot check that no two tenants have the same partition, such as an aggregate id. ", $exception->getMessage());
    }

    public function test_a_projection_partitioned_by_a_header_is_refused_by_the_stream_it_names_although_the_application_reads_it(): void
    {
        $exception = $this->refusalOf(fn () => $this->bootstrap([$this->parcelsProjectionPartitionedByHeader(), $this->streamSourceOfTheApplication()]));

        self::assertSame(DbalProjectingErrorCode::ProjectionStateSharedByTenants->value, $exception->getCode());
        self::assertStringContainsString("Refused: projection 'parcels' (stream 'ecotone_event_stream'). Each reads events split by tenant on the multi-tenant connection 'tenants' while its state is kept on the default connection, which all tenants share. The position reached for one tenant would be taken for another one, and events would be left out without an error. A partitioned projection is refused too, because Ecotone cannot check that no two tenants have the same partition, such as an aggregate id. ", $exception->getMessage());
        self::assertStringContainsString("(4) Partition the projection by the tenant, #[Partitioned('tenant')], when a #[StreamSource] of the application reads its events, those of one tenant for each partition.", $exception->getMessage());
    }

    public function test_a_projection_partitioned_by_the_header_of_the_tenant_keeps_a_position_for_every_tenant(): void
    {
        $projection = $this->parcelsProjectionPartitionedByTenant();
        $source = $this->streamSourceOfEveryTenant();
        $ecotone = $this->bootstrap([$projection, $source]);

        foreach (['tenant_a' => ['parcel-1', 'parcel-2'], 'tenant_b' => ['parcel-1']] as $tenant => $parcels) {
            $source->events[$tenant] = $parcels;
            $ecotone->publishEventWithRouting(routingKey: 'parcel.sent', event: ['parcelId' => 'parcel-1'], metadata: ['tenant' => $tenant]);
        }
        $source->events['tenant_b'][] = 'parcel-3';
        $ecotone->publishEventWithRouting(routingKey: 'parcel.sent', event: ['parcelId' => 'parcel-3'], metadata: ['tenant' => 'tenant_b']);

        self::assertSame(['tenant_a parcel-1', 'tenant_a parcel-2', 'tenant_b parcel-1', 'tenant_b parcel-3'], $projection->handled);
        self::assertSame(1, $projection->initialized);
    }

    public function test_deleting_a_projection_partitioned_by_the_header_of_the_tenant_in_one_tenant_removes_the_positions_of_all(): void
    {
        $projection = $this->parcelsProjectionPartitionedByTenant();
        $source = $this->streamSourceOfEveryTenant();
        $source->events = ['tenant_a' => ['parcel-1'], 'tenant_b' => ['parcel-1']];
        $ecotone = $this->bootstrap([$projection, $source]);
        $ecotone->publishEventWithRouting(routingKey: 'parcel.sent', event: ['parcelId' => 'parcel-1'], metadata: ['tenant' => 'tenant_b']);

        $ecotone->runConsoleCommand('ecotone:projection:delete', ['name' => 'parcels', 'header' => ['tenant:tenant_a']]);
        $ecotone->runConsoleCommand('ecotone:projection:init', ['name' => 'parcels']);
        $ecotone->publishEventWithRouting(routingKey: 'parcel.sent', event: ['parcelId' => 'parcel-1'], metadata: ['tenant' => 'tenant_b']);

        self::assertSame(['tenant_b parcel-1', 'tenant_b parcel-1'], $projection->handled);
    }

    public function test_a_projection_partitioned_by_a_header_handles_what_the_application_reads_when_the_stream_it_names_is_outside_the_connection_of_the_tenants(): void
    {
        $projection = $this->parcelsProjectionPartitionedByHeader();
        $ecotone = $this->bootstrap([$projection, $this->streamSourceOfTheApplication()], EventSourcingConfiguration::createWithDefaults());

        $ecotone->publishEventWithRouting('parcel.sent', ['parcelId' => 'parcel-1'], metadata: ['tenantId' => 'tenant_a']);

        self::assertSame(['parcel-1'], $projection->handled);
    }

    public function test_a_projection_is_not_refused_when_the_event_store_is_kept_in_memory(): void
    {
        $stream = new #[Stream('parcel_stream', connectionReferenceName: 'tenants')] class () {
        };
        $projection = new #[Projection('parcels'), FromStream('parcel_stream')] class () {
            public array $handled = [];

            #[EventHandler('parcel.sent')]
            public function whenSent(array $event): void
            {
                $this->handled[] = $event['parcelId'];
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$projection::class, $stream::class],
            containerOrAvailableServices: [$projection, $stream, 'tenant_a_connection' => $this->connectionForTenantA(), 'tenant_b_connection' => $this->connectionForTenantB()],
            extensionObjects: [self::tenantsRegisteredAs('tenants')],
            enabledModules: [ModulePackageList::DBAL_PACKAGE, ModulePackageList::EVENT_SOURCING_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );

        $ecotone->withEventStream('parcel_stream', [Event::createWithType(eventType: 'parcel.sent', event: ['parcelId' => 'parcel-1'])])->triggerProjection('parcels');

        self::assertSame(['parcel-1'], $projection->handled);
    }

    #[TestWith(['global'])]
    #[TestWith(['partitioned by aggregate id'])]
    #[TestWith(['partitioned by a tag'])]
    public function test_a_refused_projection_handles_the_events_of_every_tenant_once_the_tenants_are_the_default_connection(string $kind): void
    {
        $projection = match ($kind) {
            'global' => $this->parcelsProjection(),
            'partitioned by aggregate id' => $this->parcelsProjectionPartitionedByAggregateId(),
            'partitioned by a tag' => $this->parcelsProjectionPartitionedByTag(),
        };
        $command = $kind === 'partitioned by a tag' ? 'parcel.seal' : 'parcel.send';
        $classes = [ParcelWasSealedForStateSharedByTenantsTest::class];
        $ecotone = $this->bootstrap([$this->parcelConverter()], classes: $classes);
        $ecotone->sendCommandWithRouting(routingKey: $command, command: 'parcel-1', metadata: ['tenant' => 'tenant_a']);
        $ecotone->sendCommandWithRouting(routingKey: $command, command: 'parcel-1', metadata: ['tenant' => 'tenant_b']);
        $ecotone->getGateway(DocumentStore::class)->addDocument('depots', 'warsaw', '{"open":true}');

        $ecotone = $this->bootstrap(
            [$projection, $this->parcelConverter()],
            EventSourcingConfiguration::create(),
            extensionObjects: [
                DbalConfiguration::createWithDefaults()->withDocumentStore(connectionReference: 'shared_connection'),
                DbalBackedMessageChannelBuilder::create('parcels_channel', 'shared_connection'),
            ],
            classes: $classes,
            setUpTables: false,
            multiTenantConfigurations: [MultiTenantConfiguration::create('tenant', ['tenant_a' => 'tenant_a_connection', 'tenant_b' => 'tenant_b_connection'])],
            plainConnectionName: 'shared_connection',
        );
        $ecotone->runConsoleCommand('ecotone:migration:database:setup', ['initialize' => true]);
        foreach (['tenant_a', 'tenant_b'] as $tenant) {
            $ecotone->runConsoleCommand('ecotone:projection:init', ['name' => 'parcels', 'header' => ["tenant:{$tenant}"]]);
            $ecotone->runConsoleCommand('ecotone:projection:rebuild', ['name' => 'parcels', 'header' => ["tenant:{$tenant}"]]);
        }

        self::assertSame(['parcel-1', 'parcel-1'], $projection->handled);
        self::assertJsonStringEqualsJsonString('{"open":true}', $ecotone->sendQueryWithRouting('depot.get', 'warsaw', metadata: ['tenant' => 'tenant_b']));
    }

    #[TestWith(['global'])]
    #[TestWith(['partitioned'])]
    public function test_a_projection_that_reads_an_event_store_under_another_reference_name_is_refused_by_the_connection_of_its_stream(string $kind): void
    {
        $exception = $this->refusalOf(fn () => $this->bootstrapWithEventStoreUnderAnotherName($this->parcelsProjectionReadingParcelEventStore($kind), eventStoreConnection: 'tenants'));

        self::assertSame(DbalProjectingErrorCode::ProjectionStateSharedByTenants->value, $exception->getCode());
        self::assertStringContainsString("projection 'parcels' (stream 'ecotone_event_stream')", $exception->getMessage());
    }

    #[TestWith(['global'])]
    #[TestWith(['partitioned'])]
    public function test_a_projection_that_reads_an_event_store_under_another_reference_name_outside_the_connection_of_the_tenants_handles_its_events(string $kind): void
    {
        $projection = $this->parcelsProjectionReadingParcelEventStore($kind);
        $ecotone = $this->bootstrapWithEventStoreUnderAnotherName($projection, eventStoreConnection: DbalConnectionFactory::class);
        $ecotone->sendCommandWithRouting('parcel.store', 'parcel-1');

        $ecotone->triggerProjection('parcels');

        self::assertSame(['parcel-1'], $projection->handled);
    }

    public function test_a_partitioned_projection_over_a_stream_outside_the_connection_of_the_tenants_handles_its_events(): void
    {
        $projection = $this->parcelsProjectionPartitionedByAggregateId();
        $ecotone = $this->bootstrap([$projection], EventSourcingConfiguration::createWithDefaults());
        $ecotone->sendCommandWithRouting('parcel.send', 'parcel-1');

        $ecotone->triggerProjection('parcels');

        self::assertSame(['parcel-1'], $projection->handled);
    }

    public function test_a_global_projection_over_a_stream_outside_the_connection_of_the_tenants_handles_its_events(): void
    {
        $projection = $this->parcelsProjection();
        $ecotone = $this->bootstrap([$projection], EventSourcingConfiguration::createWithDefaults());
        $ecotone->sendCommandWithRouting('parcel.send', 'parcel-1');

        $ecotone->triggerProjection('parcels');

        self::assertSame(['parcel-1'], $projection->handled);
    }

    public function test_a_streaming_channel_fed_from_the_event_store_of_the_tenants_is_refused_at_bootstrap(): void
    {
        $exception = $this->refusalOf(fn () => $this->bootstrap([], extensionObjects: $this->feederOfParcels()));

        self::assertSame(DbalProjectingErrorCode::ProjectionStateSharedByTenants->value, $exception->getCode());
        self::assertSame(
            "Refused: EventStreamingChannelAdapter 'parcels_feeder' (stream 'ecotone_event_stream'). "
            . "Each reads events split by tenant on the multi-tenant connection 'tenants' while its state is kept on the default connection, which all tenants share. "
            . 'The position reached for one tenant would be taken for another one, and events would be left out without an error. '
            . 'Before you change anything, read upgrade-2.0.md, "A projection over a multi-tenant connection that is not the default one is refused": it has the steps of every way out. '
            . 'An EventStreamingChannelAdapter runs for no tenant: store the events it sends on a connection that is not multi-tenant.',
            $exception->getMessage(),
        );
    }

    public function test_a_streaming_channel_fed_from_a_stream_outside_the_connection_of_the_tenants_passes_its_events_on(): void
    {
        $consumer = new class () {
            public array $handled = [];

            #[InternalHandler(inputChannelName: 'parcels_channel', endpointId: 'parcels_consumer')]
            public function whenSent(array $event): void
            {
                $this->handled[] = $event['parcelId'];
            }
        };
        $ecotone = $this->bootstrap([$consumer], EventSourcingConfiguration::createWithDefaults(), extensionObjects: $this->feederOfParcels());
        $ecotone->sendCommandWithRouting(routingKey: 'parcel.send', command: 'parcel-1', metadata: ['tenant' => 'tenant_a']);
        $ecotone->sendCommandWithRouting(routingKey: 'parcel.send', command: 'parcel-2', metadata: ['tenant' => 'tenant_b']);

        foreach (['parcels_feeder', 'parcels_feeder', 'parcels_consumer'] as $endpointId) {
            $ecotone->run($endpointId, ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        }

        self::assertSame(['parcel-1', 'parcel-2'], $consumer->handled);
    }

    public static function projectionsAndRuns(): iterable
    {
        foreach (['global', 'partitioned'] as $kind) {
            foreach (['trigger', 'init', 'backfill', 'rebuild', 'delete'] as $run) {
                yield "{$kind}, {$run}" => [$kind, $run];
            }
        }
    }

    #[DataProvider('projectionsAndRuns')]
    public function test_a_projection_no_custom_state_storage_takes_is_refused_before_it_handles_an_event(string $kind, string $run): void
    {
        $projection = $kind === 'global' ? $this->parcelsProjection() : $this->parcelsProjectionPartitionedByAggregateId();
        $this->bootstrap([])->sendCommandWithRouting(routingKey: 'parcel.send', command: 'parcel-1', metadata: ['tenant' => 'tenant_a']);
        $ecotone = $this->bootstrap([$projection, $this->stateStorageKeptPerTenantFor('letters')], setUpTables: false);

        $exception = $this->refusalOf(fn () => $run === 'trigger'
            ? $ecotone->triggerProjection('parcels', ['tenant' => 'tenant_a'])
            : $ecotone->runConsoleCommand("ecotone:projection:{$run}", ['name' => 'parcels', 'header' => ['tenant:tenant_a']]));

        self::assertSame(DbalProjectingErrorCode::ProjectionStateSharedByTenants->value, $exception->getCode());
        self::assertSame([], $projection->handled);
    }

    #[TestWith(['global'])]
    #[TestWith(['partitioned'])]
    public function test_a_projection_whose_state_a_custom_storage_keeps_per_tenant_handles_the_events_of_every_tenant(string $kind): void
    {
        $projection = $kind === 'global' ? $this->parcelsProjection() : $this->parcelsProjectionPartitionedByAggregateId();
        $stateStorage = $this->stateStorageKeptPerTenantFor('parcels');
        $ecotone = $this->bootstrap([$projection, $stateStorage]);

        foreach (['tenant_a' => 'parcel-1', 'tenant_b' => 'parcel-1'] as $tenant => $parcelId) {
            $stateStorage->tenant = $tenant;
            $ecotone->initializeProjection('parcels', ['tenant' => $tenant]);
            $ecotone->sendCommandWithRouting(routingKey: 'parcel.send', command: $parcelId, metadata: ['tenant' => $tenant]);
            $ecotone->triggerProjection('parcels', ['tenant' => $tenant]);
        }

        self::assertSame(['parcel-1', 'parcel-1'], $projection->handled);
    }

    #[TestWith([true, [['tenant_a', 'parcel-1'], ['tenant_b', 'parcel-1'], ['tenant_a', 'parcel-2']]])]
    #[TestWith([false, [['tenant_b', 'parcel-1'], ['tenant_a', 'parcel-2']]])]
    public function test_one_read_model_for_all_tenants_keeps_the_rows_of_each_when_its_reset_removes_those_of_the_active_tenant_only(bool $resetsTheActiveTenantOnly, array $expected): void
    {
        $projection = new #[Projection('parcels'), FromStream(EventSourcingConfiguration::DEFAULT_EVENT_STREAM_TABLE_NAME)] class ($resetsTheActiveTenantOnly) {
            public array $rows = [['tenant_a', 'parcel-1'], ['tenant_b', 'parcel-1']];

            public function __construct(private bool $resetsTheActiveTenantOnly)
            {
            }

            #[EventHandler('parcel.sent')]
            public function whenSent(array $event, #[Header('tenant')] string $tenant): void
            {
                $this->rows[] = [$tenant, $event['parcelId']];
            }

            #[ProjectionReset]
            public function reset(#[Reference('tenants')] MultiTenantConnectionFactory $tenants): void
            {
                $this->rows = array_values(array_filter($this->rows, fn (array $row): bool => $this->resetsTheActiveTenantOnly && $row[0] !== $tenants->currentActiveTenant()));
            }
        };
        $history = $this->bootstrap([]);
        foreach (['tenant_a', 'tenant_b'] as $tenant) {
            $history->sendCommandWithRouting(routingKey: 'parcel.send', command: 'parcel-1', metadata: ['tenant' => $tenant]);
        }

        $stateStorage = $this->stateStorageKeptPerTenantFor('parcels');
        $ecotone = $this->bootstrap([$projection, $stateStorage], setUpTables: false);
        foreach (['tenant_a', 'tenant_b'] as $tenant) {
            $stateStorage->tenant = $tenant;
            $ecotone->runConsoleCommand('ecotone:projection:init', ['name' => 'parcels', 'header' => ["tenant:{$tenant}"]]);
            $ecotone->runConsoleCommand('ecotone:projection:rebuild', ['name' => 'parcels', 'header' => ["tenant:{$tenant}"]]);
        }
        $stateStorage->tenant = 'tenant_a';
        $ecotone->sendCommandWithRouting(routingKey: 'parcel.send', command: 'parcel-2', metadata: ['tenant' => 'tenant_a']);
        $ecotone->triggerProjection('parcels', ['tenant' => 'tenant_a']);

        self::assertSame($expected, $projection->rows);
    }

    public function test_the_poller_of_a_projection_whose_state_a_custom_storage_keeps_per_tenant_has_no_tenant_so_a_backfill_runs_it(): void
    {
        $projection = $this->pollingParcelsProjection();
        $ecotone = $this->bootstrap([$projection, $this->stateStorageKeptPerTenantFor('parcels')]);
        $ecotone->sendCommandWithRouting(routingKey: 'parcel.send', command: 'parcel-1', metadata: ['tenant' => 'tenant_b']);

        try {
            $ecotone->run('parcels_poller', ExecutionPollingMetadata::createWithTestingSetup());
            self::fail();
        } catch (InvalidArgumentException $exception) {
            self::assertSame(DatabaseErrorCode::MultiTenantHeaderMissing->value, $exception->getCode());
        }
        $ecotone->runConsoleCommand('ecotone:projection:backfill', ['name' => 'parcels', 'header' => ['tenant:tenant_b']]);

        self::assertSame(['parcel-1'], $projection->handled);
    }

    public static function pairsOfMultiTenantConfigurations(): iterable
    {
        $tenantsOfEvents = self::tenantsRegisteredAs('tenants');
        $tenantsOfState = self::tenantsRegisteredAs(DbalConnectionFactory::class);

        yield 'the tenants of the events first' => [[$tenantsOfEvents, $tenantsOfState]];
        yield 'the tenants of the state first' => [[$tenantsOfState, $tenantsOfEvents]];
    }

    /**
     * @param MultiTenantConfiguration[] $multiTenantConfigurations
     */
    #[DataProvider('pairsOfMultiTenantConfigurations')]
    public function test_events_and_state_on_two_multi_tenant_connections_are_refused_as_a_second_configuration(array $multiTenantConfigurations): void
    {
        $exception = $this->refusalOf(fn () => $this->bootstrap([$this->parcelsProjectionPartitionedByAggregateId()], multiTenantConfigurations: $multiTenantConfigurations));

        self::assertSame(DatabaseErrorCode::MultiTenantConfigurationDuplicated->value, $exception->getCode());
    }

    private static function tenantsRegisteredAs(string $referenceName): MultiTenantConfiguration
    {
        return MultiTenantConfiguration::create(tenantHeaderName: 'tenant', tenantToConnectionMapping: ['tenant_a' => 'tenant_a_connection', 'tenant_b' => 'tenant_b_connection'], referenceName: $referenceName);
    }

    private function refusalOf(callable $operation): ConfigurationException
    {
        try {
            $operation();
        } catch (ConfigurationException $exception) {
            return $exception;
        }

        self::fail();
    }

    private function parcelsProjection(): object
    {
        return new #[Projection('parcels'), FromStream(EventSourcingConfiguration::DEFAULT_EVENT_STREAM_TABLE_NAME)] class () {
            public array $handled = [];

            #[EventHandler('parcel.sent')]
            public function whenSent(array $event): void
            {
                $this->handled[] = $event['parcelId'];
            }
        };
    }

    private function parcelsProjectionReadingParcelEventStore(string $kind): object
    {
        return $kind === 'global'
            ? new #[Projection('parcels'), FromStream(EventSourcingConfiguration::DEFAULT_EVENT_STREAM_TABLE_NAME, eventStoreReferenceName: 'parcel_event_store')] class () {
                public array $handled = [];

                #[EventHandler('parcel.sent')]
                public function whenSent(array $event): void
                {
                    $this->handled[] = $event['parcelId'];
                }
            }
        : new #[Projection('parcels'), Partitioned, FromStream(EventSourcingConfiguration::DEFAULT_EVENT_STREAM_TABLE_NAME, aggregateType: 'parcel', eventStoreReferenceName: 'parcel_event_store')] class () {
            public array $handled = [];

            #[EventHandler('parcel.sent')]
            public function whenSent(array $event): void
            {
                $this->handled[] = $event['parcelId'];
            }
        };
    }

    private function bootstrapWithEventStoreUnderAnotherName(object $projection, string $eventStoreConnection): FlowTestSupport
    {
        $sender = new class () {
            #[CommandHandler('parcel.store')]
            public function store(string $parcelId, #[Reference('parcel_event_store')] EventStore $eventStore): void
            {
                $eventStore->appendTo(EventSourcingConfiguration::DEFAULT_EVENT_STREAM_TABLE_NAME, [Event::createWithType(eventType: 'parcel.sent', event: ['parcelId' => $parcelId], metadata: [
                    '_aggregate_type' => 'parcel',
                    '_aggregate_id' => $parcelId,
                    '_aggregate_version' => 1,
                ])]);
            }
        };

        return EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$projection::class, $sender::class],
            containerOrAvailableServices: [
                $projection,
                $sender,
                DbalConnectionFactory::class => $this->connectionForTenantA(),
                'tenant_a_connection' => $this->connectionForTenantA(),
                'tenant_b_connection' => $this->connectionForTenantB(),
            ],
            extensionObjects: [
                EventSourcingConfiguration::create($eventStoreConnection, 'parcel_event_store'),
                self::tenantsRegisteredAs('tenants'),
            ],
            enabledModules: [ModulePackageList::DBAL_PACKAGE, ModulePackageList::EVENT_SOURCING_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }

    private function bootstrapWithStateStorageWrappingTheOneOfEcotone(object $projection, bool $withTenants, ?string $takenProjectionName): FlowTestSupport
    {
        $sender = new class () {
            #[CommandHandler('parcel.store')]
            public function store(string $parcelId, #[Reference] EventStore $eventStore): void
            {
                $eventStore->appendTo(EventSourcingConfiguration::DEFAULT_EVENT_STREAM_TABLE_NAME, [Event::createWithType(eventType: 'parcel.sent', event: ['parcelId' => $parcelId])]);
            }
        };
        $application = new class (services: [
            $projection::class => $projection,
            $sender::class => $sender,
            DbalConnectionFactory::class => $this->connectionForTenantA(),
            'tenant_a_connection' => $this->connectionForTenantA(),
            'tenant_b_connection' => $this->connectionForTenantB(),
        ], takenProjectionName: $takenProjectionName) implements ContainerInterface {
            public ?ContainerInterface $ecotone = null;

            public function __construct(private array $services, private ?string $takenProjectionName)
            {
            }

            public function has(string $id): bool
            {
                return isset($this->services[$id]) || $id === StateStorageWrappingTheOneOfEcotoneForStateSharedByTenantsTest::class;
            }

            public function get(string $id): mixed
            {
                return $this->services[$id] ?? new StateStorageWrappingTheOneOfEcotoneForStateSharedByTenantsTest($this->ecotone->get(DbalProjectionStateStorage::class), $this->takenProjectionName);
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$projection::class, $sender::class, StateStorageWrappingTheOneOfEcotoneForStateSharedByTenantsTest::class],
            containerOrAvailableServices: $application,
            extensionObjects: $withTenants ? [EventSourcingConfiguration::create('tenants'), self::tenantsRegisteredAs('tenants')] : [],
            enabledModules: [ModulePackageList::DBAL_PACKAGE, ModulePackageList::EVENT_SOURCING_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
            testConfiguration: TestConfiguration::createWithDefaults()->withDatabaseTablesSetUpOnBootstrap(false),
        );
        $application->ecotone = $ecotone->getServiceFromContainer(ContainerInterface::class);
        $ecotone->runConsoleCommand('ecotone:migration:database:setup', ['initialize' => true]);

        return $ecotone;
    }

    private function parcelsProjectionOverTheParcelStream(): object
    {
        return new #[Projection('parcels'), FromStream('parcel_stream')] class () {
            #[EventHandler('parcel.sent')]
            public function whenSent(array $event): void
            {
            }
        };
    }

    private function pollingParcelsProjection(): object
    {
        return new #[Projection('parcels'), Polling('parcels_poller'), FromStream(EventSourcingConfiguration::DEFAULT_EVENT_STREAM_TABLE_NAME)] class () {
            public array $handled = [];

            #[EventHandler('parcel.sent')]
            public function whenSent(array $event): void
            {
                $this->handled[] = $event['parcelId'];
            }
        };
    }

    private function parcelsProjectionPartitionedByAggregateId(): object
    {
        return new #[Projection('parcels'), Partitioned, FromStream(EventSourcingConfiguration::DEFAULT_EVENT_STREAM_TABLE_NAME, 'parcel')] class () {
            public array $handled = [];

            #[EventHandler('parcel.sent')]
            public function whenSent(array $event): void
            {
                $this->handled[] = $event['parcelId'];
            }
        };
    }

    private function parcelsProjectionPartitionedByHeader(): object
    {
        return new #[Projection('parcels'), Partitioned('tenantId'), FromStream(EventSourcingConfiguration::DEFAULT_EVENT_STREAM_TABLE_NAME, 'parcel')] class () {
            public array $handled = [];

            #[EventHandler('parcel.sent')]
            public function whenSent(array $event): void
            {
                $this->handled[] = $event['parcelId'];
            }
        };
    }

    private function parcelsProjectionPartitionedByTenant(): object
    {
        return new #[Projection('parcels'), Partitioned('tenant'), FromStream(EventSourcingConfiguration::DEFAULT_EVENT_STREAM_TABLE_NAME, 'parcel')] class () {
            public array $handled = [];
            public int $initialized = 0;

            #[ProjectionInitialization]
            public function initialize(): void
            {
                $this->initialized++;
            }

            #[EventHandler('parcel.sent')]
            public function whenSent(array $event): void
            {
                $this->handled[] = "{$event['tenant']} {$event['parcelId']}";
            }
        };
    }

    private function streamSourceOfEveryTenant(): object
    {
        return new #[StreamSourceAttribute] class () implements StreamSource {
            public array $events = [];

            public function canHandle(string $projectionName): bool
            {
                return $projectionName === 'parcels';
            }

            public function load(string $projectionName, ?string $lastPosition, int $count, ?string $partitionKey = null): StreamPage
            {
                $events = array_slice($this->events[$partitionKey], (int) $lastPosition, $count);

                return new StreamPage(
                    array_map(static fn (string $parcelId): Event => Event::createWithType(eventType: 'parcel.sent', event: ['tenant' => $partitionKey, 'parcelId' => $parcelId]), $events),
                    (string) ((int) $lastPosition + count($events)),
                );
            }
        };
    }

    private function feederOfParcels(): array
    {
        return [
            SimpleMessageChannelBuilder::createStreamingChannel('parcels_channel'),
            EventStreamingChannelAdapter::create(streamChannelName: 'parcels_channel', endpointId: 'parcels_feeder', fromStream: EventSourcingConfiguration::DEFAULT_EVENT_STREAM_TABLE_NAME),
        ];
    }

    private function streamSourceOfTheApplication(): object
    {
        return new #[StreamSourceAttribute] class () implements StreamSource {
            public function canHandle(string $projectionName): bool
            {
                return $projectionName === 'parcels';
            }

            public function load(string $projectionName, ?string $lastPosition, int $count, ?string $partitionKey = null): StreamPage
            {
                return new StreamPage($lastPosition === null || $lastPosition === '' ? [Event::createWithType(eventType: 'parcel.sent', event: ['parcelId' => 'parcel-1'])] : [], '1');
            }
        };
    }

    private function parcelsProjectionPartitionedByTag(): object
    {
        return new #[Projection('parcels'), Partitioned, FromTaggedStream('parcel')] class () {
            public array $handled = [];

            #[EventHandler]
            public function whenSealed(ParcelWasSealedForStateSharedByTenantsTest $event): void
            {
                $this->handled[] = $event->parcelId;
            }
        };
    }

    private function stateStorageKeptPerTenantFor(string $projectionName): object
    {
        return new #[StateStorage] class ($projectionName) implements ProjectionStateStorage {
            public string $tenant = '';
            private array $states = [];

            public function __construct(private string $projectionName)
            {
            }

            public function canHandle(string $projectionName): bool
            {
                return $projectionName === $this->projectionName;
            }

            public function loadPartition(string $projectionName, ?string $partitionKey = null): ?ProjectionPartitionState
            {
                return $this->states[$this->tenant . $partitionKey] ?? null;
            }

            public function initPartition(string $projectionName, ?string $partitionKey = null): ?ProjectionPartitionState
            {
                if (isset($this->states[$this->tenant . $partitionKey])) {
                    return null;
                }

                return $this->states[$this->tenant . $partitionKey] = new ProjectionPartitionState(projectionName: $projectionName, partitionKey: $partitionKey, lastPosition: null, userState: null, status: ProjectionInitializationStatus::UNINITIALIZED, version: 0);
            }

            public function savePartition(ProjectionPartitionState $projectionState): void
            {
                $this->states[$this->tenant . $projectionState->partitionKey] = $projectionState;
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

    private function parcelConverter(): object
    {
        return new class () {
            #[Converter]
            public function from(ParcelWasSealedForStateSharedByTenantsTest $event): array
            {
                return ['parcelId' => $event->parcelId];
            }

            #[Converter]
            public function to(array $event): ParcelWasSealedForStateSharedByTenantsTest
            {
                return new ParcelWasSealedForStateSharedByTenantsTest($event['parcelId']);
            }
        };
    }

    private function bootstrap(array $services, ?EventSourcingConfiguration $configuration = null, array $extensionObjects = [], array $classes = [], bool $setUpTables = true, ?array $multiTenantConfigurations = null, string $plainConnectionName = DbalConnectionFactory::class): FlowTestSupport
    {
        $services[] = new class () {
            #[CommandHandler('parcel.send')]
            public function send(string $parcelId, #[Reference] EventStore $eventStore, #[Headers] array $headers): void
            {
                $eventStore->appendTo(EventSourcingConfiguration::DEFAULT_EVENT_STREAM_TABLE_NAME, [Event::createWithType(eventType: 'parcel.sent', event: ['parcelId' => $parcelId], metadata: [
                    '_aggregate_type' => 'parcel',
                    '_aggregate_id' => $parcelId,
                    '_aggregate_version' => 1,
                    ...array_intersect_key($headers, ['tenant' => true]),
                ])]);
            }

            #[QueryHandler('depot.get')]
            public function depot(string $name, #[Reference] DocumentStore $documentStore): string
            {
                return $documentStore->getDocument('depots', $name);
            }

            #[CommandHandler('parcel.seal')]
            public function seal(string $parcelId, #[Reference] EventStore $eventStore): void
            {
                $eventStore->appendTo(EventSourcingConfiguration::DEFAULT_EVENT_STREAM_TABLE_NAME, [new ParcelWasSealedForStateSharedByTenantsTest($parcelId)]);
            }
        };

        return EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [...array_map(get_class(...), $services), ...$classes],
            containerOrAvailableServices: [
                ...$services,
                $plainConnectionName => $this->connectionForTenantA(),
                'tenant_a_connection' => $this->connectionForTenantA(),
                'tenant_b_connection' => $this->connectionForTenantB(),
            ],
            extensionObjects: [
                $configuration ?? EventSourcingConfiguration::create('tenants'),
                DynamicConsistencyBoundaryConfiguration::createWithDefaults(),
                ...$multiTenantConfigurations ?? [self::tenantsRegisteredAs('tenants')],
                ...$extensionObjects,
            ],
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
#[NamedEvent('parcel.sealed')]
final readonly class ParcelWasSealedForStateSharedByTenantsTest
{
    public function __construct(#[EventTag('parcel')] public string $parcelId)
    {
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
#[EventSourcingAggregate]
#[AggregateType('pallet')]
#[Stream('pallet_stream', connectionReferenceName: 'tenants')]
final class PalletForStateSharedByTenantsTest
{
    use WithAggregateVersioning;

    #[Identifier]
    private string $palletId;

    #[Apply]
    public function whenSealed(ParcelWasSealedForStateSharedByTenantsTest $event): void
    {
        $this->palletId = $event->parcelId;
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
#[StateStorage]
final class StateStorageWrappingTheOneOfEcotoneForStateSharedByTenantsTest implements ProjectionStateStorage
{
    public function __construct(private ProjectionStateStorage $storageOfEcotone, private ?string $takenProjectionName)
    {
    }

    public function canHandle(string $projectionName): bool
    {
        return $this->takenProjectionName === null ? $this->storageOfEcotone->canHandle($projectionName) : $projectionName === $this->takenProjectionName;
    }

    public function loadPartition(string $projectionName, ?string $partitionKey = null): ?ProjectionPartitionState
    {
        return $this->storageOfEcotone->loadPartition($projectionName, $partitionKey);
    }

    public function initPartition(string $projectionName, ?string $partitionKey = null): ?ProjectionPartitionState
    {
        return $this->storageOfEcotone->initPartition($projectionName, $partitionKey);
    }

    public function savePartition(ProjectionPartitionState $projectionState): void
    {
        $this->storageOfEcotone->savePartition($projectionState);
    }

    public function delete(string $projectionName): void
    {
        $this->storageOfEcotone->delete($projectionName);
    }

    public function init(string $projectionName): void
    {
        $this->storageOfEcotone->init($projectionName);
    }

    public function beginTransaction(): Transaction
    {
        return $this->storageOfEcotone->beginTransaction();
    }
}
