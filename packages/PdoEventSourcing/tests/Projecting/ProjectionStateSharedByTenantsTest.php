<?php

declare(strict_types=1);

namespace Test\Ecotone\EventSourcing\Projecting;

use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Converter;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\EventTag;
use Ecotone\Api\Attribute\NamedEvent;
use Ecotone\Api\Attribute\Polling;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\Attribute\Reference;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\Dbal\ErrorCode\DatabaseErrorCode;
use Ecotone\Api\Dbal\ExtensionObject\DbalBackedMessageChannelBuilder;
use Ecotone\Api\Dbal\ExtensionObject\DbalConfiguration;
use Ecotone\Api\Dbal\ExtensionObject\MultiTenantConfiguration;
use Ecotone\Api\EventSourcing\DynamicConsistencyBoundaryConfiguration;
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
use Ecotone\Api\Projecting\EventStreamingChannelAdapter;
use Ecotone\Api\Projecting\FromStream;
use Ecotone\Api\Projecting\FromTaggedStream;
use Ecotone\Api\Projecting\Partitioned;
use Ecotone\Api\Projecting\Projection;
use Ecotone\Api\Projecting\StateStorage;
use Ecotone\Api\Projecting\StreamSource as StreamSourceAttribute;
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
        self::assertStringContainsString("Projection 'parcels' reads the stream 'ecotone_event_stream' on the multi-tenant connection 'tenants' with one position for the whole stream, but its state, with that position, is kept on the default connection, which all tenants share", $exception->getMessage());
        self::assertStringContainsString('Register the tenants as the default connection, so that events and state are both kept per tenant: leave the reference name out of MultiTenantConfiguration', $exception->getMessage());
        self::assertStringContainsString("remove 'tenants' from EventSourcingConfiguration::create() and from every #[Stream] that names it", $exception->getMessage());
        self::assertStringContainsString("Register the connection that is the default one now under a name of its own instead, such as 'shared_connection': a service 'shared_connection' with new DbalConnectionFactory(\$dsn), SymfonyConnectionReference::createForConnection(\$connectionName, 'shared_connection') or, with Doctrine ORM, SymfonyConnectionReference::createForManagerRegistry(\$connectionName, referenceName: 'shared_connection'), LaravelConnectionReference::create(\$connectionName, 'shared_connection') or TempestConnectionReference::create(\$configTag, 'shared_connection')", $exception->getMessage());
        self::assertStringContainsString("such as DbalConfiguration::createWithDefaults()->withDocumentStore(connectionReference: 'shared_connection') and DbalBackedMessageChannelBuilder::create(\$channelName, 'shared_connection')", $exception->getMessage());
        self::assertStringContainsString('Then run ecotone:migration:database:setup --initialize once, and ecotone:projection:init parcels and ecotone:projection:rebuild parcels once for each tenant, with --header=tenant:<tenant>.', $exception->getMessage());
        self::assertStringContainsString('store them on a connection that is not multi-tenant', $exception->getMessage());
        self::assertStringContainsString('write a #[StateStorage] class that keeps it per tenant', $exception->getMessage());
        self::assertStringNotContainsString(DbalConnectionFactory::class, $exception->getMessage());
        self::assertStringNotContainsString('#[Partitioned]', $exception->getMessage());
        self::assertStringNotContainsString('#[Polling]', $exception->getMessage());
    }

    public function test_a_refused_polling_projection_is_told_that_its_poller_has_no_tenant(): void
    {
        $exception = $this->refusalOf(fn () => $this->bootstrap([$this->pollingParcelsProjection()]));

        self::assertSame(DbalProjectingErrorCode::ProjectionStateSharedByTenants->value, $exception->getCode());
        self::assertStringContainsString("from every #[Stream] that names it. Projection 'parcels' is #[Polling], and its poller has no tenant: with the tenants as the default connection it runs only when it is triggered with a tenant, such as by ecotone:projection:backfill parcels --header=tenant:<tenant>. Without #[Polling] it is run by the events of each tenant.", $exception->getMessage());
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
        self::assertStringContainsString("Projection '2024' reads the stream 'ecotone_event_stream'", $exception->getMessage());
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
        self::assertStringContainsString("Projection 'parcels' reads the stream 'parcel_stream' on the multi-tenant connection 'tenants'", $exception->getMessage());
    }

    public function test_a_projection_partitioned_by_aggregate_id_over_the_event_store_of_the_tenants_is_refused_at_bootstrap(): void
    {
        $exception = $this->refusalOf(fn () => $this->bootstrap([$this->parcelsProjectionPartitionedByAggregateId()]));

        self::assertSame(DbalProjectingErrorCode::ProjectionStateSharedByTenants->value, $exception->getCode());
        self::assertStringContainsString("Projection 'parcels' reads the stream 'ecotone_event_stream' on the multi-tenant connection 'tenants', but its state, with the position of each partition, is kept on the default connection, which all tenants share. Where two tenants have the same partition, such as an aggregate id or a tag value, the position of one would be taken for the other, and events would be left out. Register the tenants as the default connection", $exception->getMessage());
        self::assertStringNotContainsString('one position for the whole stream', $exception->getMessage());
    }

    public function test_a_projection_partitioned_by_a_tag_over_the_event_store_of_the_tenants_is_refused_at_bootstrap(): void
    {
        $exception = $this->refusalOf(fn () => $this->bootstrap([$this->parcelsProjectionPartitionedByTag(), $this->parcelConverter()], classes: [ParcelWasSealedForStateSharedByTenantsTest::class]));

        self::assertSame(DbalProjectingErrorCode::ProjectionStateSharedByTenants->value, $exception->getCode());
        self::assertStringContainsString("Projection 'parcels' reads the stream 'ecotone_event_stream' on the multi-tenant connection 'tenants', but its state, with the position of each partition, is kept on the default connection, which all tenants share. Where two tenants have the same partition, such as an aggregate id or a tag value, the position of one would be taken for the other, and events would be left out.", $exception->getMessage());
    }

    public function test_a_projection_partitioned_by_a_header_is_refused_by_the_stream_it_names_although_the_application_reads_it(): void
    {
        $exception = $this->refusalOf(fn () => $this->bootstrap([$this->parcelsProjectionPartitionedByHeader(), $this->streamSourceOfTheApplication()]));

        self::assertSame(DbalProjectingErrorCode::ProjectionStateSharedByTenants->value, $exception->getCode());
        self::assertStringContainsString("Projection 'parcels' reads the stream 'ecotone_event_stream' on the multi-tenant connection 'tenants', but its state, with the position of each partition, is kept on the default connection", $exception->getMessage());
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
        self::assertStringContainsString("Projection 'parcels' reads the stream 'ecotone_event_stream' on the multi-tenant connection 'tenants'", $exception->getMessage());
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
        $exception = $this->refusalOf(fn () => $this->bootstrap([], extensionObjects: [
            SimpleMessageChannelBuilder::createStreamingChannel('parcels_channel'),
            EventStreamingChannelAdapter::create(streamChannelName: 'parcels_channel', endpointId: 'parcels_feeder', fromStream: EventSourcingConfiguration::DEFAULT_EVENT_STREAM_TABLE_NAME),
        ]));

        self::assertSame(DbalProjectingErrorCode::ProjectionStateSharedByTenants->value, $exception->getCode());
        self::assertStringContainsString("EventStreamingChannelAdapter 'parcels_feeder' reads the stream 'ecotone_event_stream' on the multi-tenant connection 'tenants'", $exception->getMessage());
        self::assertStringContainsString('An EventStreamingChannelAdapter runs for no tenant, so it cannot read events that are split by tenant: store the events it is to send on a connection that is not multi-tenant.', $exception->getMessage());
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
        : new #[Projection('parcels'), Partitioned, FromStream(EventSourcingConfiguration::DEFAULT_EVENT_STREAM_TABLE_NAME, 'parcel', 'parcel_event_store')] class () {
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
            public function send(string $parcelId, #[Reference] EventStore $eventStore): void
            {
                $eventStore->appendTo(EventSourcingConfiguration::DEFAULT_EVENT_STREAM_TABLE_NAME, [Event::createWithType(eventType: 'parcel.sent', event: ['parcelId' => $parcelId], metadata: [
                    '_aggregate_type' => 'parcel',
                    '_aggregate_id' => $parcelId,
                    '_aggregate_version' => 1,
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
