<?php

declare(strict_types=1);

namespace Test\Ecotone\EventSourcing\Projecting;

use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Converter;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\EventTag;
use Ecotone\Api\Attribute\NamedEvent;
use Ecotone\Api\Attribute\Reference;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\Dbal\ErrorCode\DatabaseErrorCode;
use Ecotone\Api\Dbal\ExtensionObject\MultiTenantConfiguration;
use Ecotone\Api\EventSourcing\DynamicConsistencyBoundaryConfiguration;
use Ecotone\Api\EventSourcing\ErrorCode\DbalProjectingErrorCode;
use Ecotone\Api\EventSourcing\Event;
use Ecotone\Api\EventSourcing\EventSourcingConfiguration;
use Ecotone\Api\EventSourcing\EventStore;
use Ecotone\Api\EventSourcing\Stream;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\ExtensionObject\TestConfiguration;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Projecting\EventStreamingChannelAdapter;
use Ecotone\Api\Projecting\FromStream;
use Ecotone\Api\Projecting\FromTaggedStream;
use Ecotone\Api\Projecting\Partitioned;
use Ecotone\Api\Projecting\Projection;
use Ecotone\Api\Projecting\StateStorage;
use Ecotone\Messaging\Config\ConfigurationException;
use Ecotone\Projecting\NoOpTransaction;
use Ecotone\Projecting\ProjectionInitializationStatus;
use Ecotone\Projecting\ProjectionPartitionState;
use Ecotone\Projecting\ProjectionStateStorage;
use Ecotone\Projecting\Transaction;
use Ecotone\Test\LicenceTesting;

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
        self::assertStringContainsString('store them on a connection that is not multi-tenant', $exception->getMessage());
        self::assertStringContainsString('write a #[StateStorage] class that keeps it per tenant', $exception->getMessage());
        self::assertStringNotContainsString(DbalConnectionFactory::class, $exception->getMessage());
        self::assertStringNotContainsString('#[Partitioned]', $exception->getMessage());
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

    public function test_a_projection_partitioned_by_aggregate_id_handles_the_events_of_tenants_whose_aggregate_ids_differ(): void
    {
        $projection = new #[Projection('parcels'), Partitioned, FromStream(EventSourcingConfiguration::DEFAULT_EVENT_STREAM_TABLE_NAME, 'parcel')] class () {
            public array $handled = [];

            #[EventHandler('parcel.sent')]
            public function whenSent(array $event): void
            {
                $this->handled[] = $event['parcelId'];
            }
        };
        $ecotone = $this->bootstrap([$projection]);
        $ecotone->sendCommandWithRouting(routingKey: 'parcel.send', command: 'parcel-1', metadata: ['tenant' => 'tenant_a']);
        $ecotone->sendCommandWithRouting(routingKey: 'parcel.send', command: 'parcel-2', metadata: ['tenant' => 'tenant_b']);

        $ecotone->triggerProjection('parcels', ['tenant' => 'tenant_a'])->triggerProjection('parcels', ['tenant' => 'tenant_b']);

        self::assertSame(['parcel-1', 'parcel-2'], $projection->handled);
    }

    public function test_a_projection_partitioned_by_a_tag_handles_the_events_of_tenants_whose_tag_values_differ(): void
    {
        $projection = new #[Projection('parcels'), Partitioned, FromTaggedStream('parcel')] class () {
            public array $handled = [];

            #[EventHandler]
            public function whenSealed(ParcelWasSealedForStateSharedByTenantsTest $event): void
            {
                $this->handled[] = $event->parcelId;
            }
        };
        $ecotone = $this->bootstrap([$projection, $this->parcelConverter()], classes: [ParcelWasSealedForStateSharedByTenantsTest::class]);
        $ecotone->sendCommandWithRouting(routingKey: 'parcel.seal', command: 'parcel-1', metadata: ['tenant' => 'tenant_a']);
        $ecotone->sendCommandWithRouting(routingKey: 'parcel.seal', command: 'parcel-2', metadata: ['tenant' => 'tenant_b']);

        $ecotone->triggerProjection('parcels', ['tenant' => 'tenant_a'])->triggerProjection('parcels', ['tenant' => 'tenant_b']);

        self::assertSame(['parcel-1', 'parcel-2'], $projection->handled);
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
    }

    public function test_a_projection_no_custom_state_storage_takes_is_refused_before_it_handles_an_event(): void
    {
        $projection = $this->parcelsProjection();
        $this->bootstrap([])->sendCommandWithRouting(routingKey: 'parcel.send', command: 'parcel-1', metadata: ['tenant' => 'tenant_a']);
        $ecotone = $this->bootstrap([$projection, $this->stateStorageKeptPerTenantFor('letters')], setUpTables: false);

        $exception = $this->refusalOf(fn () => $ecotone->triggerProjection('parcels', ['tenant' => 'tenant_a']));

        self::assertSame(DbalProjectingErrorCode::ProjectionStateSharedByTenants->value, $exception->getCode());
        self::assertSame([], $projection->handled);
    }

    public function test_a_projection_whose_state_a_custom_storage_keeps_per_tenant_handles_the_events_of_every_tenant(): void
    {
        $projection = $this->parcelsProjection();
        $stateStorage = $this->stateStorageKeptPerTenantFor('parcels');
        $ecotone = $this->bootstrap([$projection, $stateStorage]);

        foreach (['tenant_a' => 'parcel-1', 'tenant_b' => 'parcel-2'] as $tenant => $parcelId) {
            $stateStorage->tenant = $tenant;
            $ecotone->initializeProjection('parcels', ['tenant' => $tenant]);
            $ecotone->sendCommandWithRouting(routingKey: 'parcel.send', command: $parcelId, metadata: ['tenant' => $tenant]);
            $ecotone->triggerProjection('parcels', ['tenant' => $tenant]);
        }

        self::assertSame(['parcel-1', 'parcel-2'], $projection->handled);
    }

    public function test_two_multi_tenant_configurations_keep_their_own_refusal(): void
    {
        $exception = $this->refusalOf(fn () => $this->bootstrap([$this->parcelsProjection()], extensionObjects: [
            MultiTenantConfiguration::create('tenant', ['tenant_a' => 'tenant_a_connection', 'tenant_b' => 'tenant_b_connection']),
        ]));

        self::assertSame(DatabaseErrorCode::MultiTenantConfigurationDuplicated->value, $exception->getCode());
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

    private function bootstrap(array $services, ?EventSourcingConfiguration $configuration = null, array $extensionObjects = [], array $classes = [], bool $setUpTables = true): FlowTestSupport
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
                DbalConnectionFactory::class => $this->connectionForTenantA(),
                'tenant_a_connection' => $this->connectionForTenantA(),
                'tenant_b_connection' => $this->connectionForTenantB(),
            ],
            extensionObjects: [
                $configuration ?? EventSourcingConfiguration::create('tenants'),
                DynamicConsistencyBoundaryConfiguration::createWithDefaults(),
                MultiTenantConfiguration::create(tenantHeaderName: 'tenant', tenantToConnectionMapping: ['tenant_a' => 'tenant_a_connection', 'tenant_b' => 'tenant_b_connection'], referenceName: 'tenants'),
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
