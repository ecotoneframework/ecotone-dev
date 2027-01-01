<?php

declare(strict_types=1);

namespace Test\Ecotone\EventSourcing\Projecting;

use DateTimeImmutable;
use Ecotone\Api\Attribute\AggregateType;
use Ecotone\Api\Attribute\Apply;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Converter;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\EventSourcingAggregate;
use Ecotone\Api\Attribute\EventTag;
use Ecotone\Api\Attribute\Identifier;
use Ecotone\Api\Attribute\InternalHandler;
use Ecotone\Api\Attribute\NamedEvent;
use Ecotone\Api\Attribute\Polling;
use Ecotone\Api\Attribute\Reference;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\Dbal\ExtensionObject\MultiTenantConfiguration;
use Ecotone\Api\EventSourcing\DynamicConsistencyBoundaryConfiguration;
use Ecotone\Api\EventSourcing\Event;
use Ecotone\Api\EventSourcing\EventSourcingConfiguration;
use Ecotone\Api\EventSourcing\EventStore;
use Ecotone\Api\EventSourcing\Stream;
use Ecotone\Api\EventSourcing\StreamConfiguration;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\ExtensionObject\TestConfiguration;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Modelling\WithAggregateVersioning;
use Ecotone\Api\Projecting\EventStreamingChannelAdapter;
use Ecotone\Api\Projecting\FromAggregateStream;
use Ecotone\Api\Projecting\FromStream;
use Ecotone\Api\Projecting\FromTaggedStream;
use Ecotone\Api\Projecting\PartitionAggregateId;
use Ecotone\Api\Projecting\Partitioned;
use Ecotone\Api\Projecting\PartitionTagValue;
use Ecotone\Api\Projecting\Projection;
use Ecotone\Api\Projecting\ProjectionReset;
use Ecotone\Messaging\Config\ConfigurationException;
use Ecotone\Test\LicenceTesting;
use PHPUnit\Framework\Attributes\DataProvider;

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
final class ProjectionReadsConnectionOfItsStreamTest extends ProjectingTestCase
{
    private const DEFAULT_STREAM = EventSourcingConfiguration::DEFAULT_EVENT_STREAM_TABLE_NAME;
    private const SECOND_CONNECTION = 'second_connection';
    private const STARTED_AT = 1_700_000_000;

    public static function runs(): iterable
    {
        yield 'trigger' => ['trigger'];
        yield 'backfill' => ['backfill'];
        yield 'rebuild' => ['rebuild'];
    }

    #[DataProvider('runs')]
    public function test_a_partitioned_projection_reads_the_event_store_on_a_second_connection(string $run): void
    {
        $projection = $this->partitionedProjectionOverTheDefaultStream();
        $ecotone = $this->withEventStoreOnTheSecondConnection([$projection]);
        $this->append(ecotone: $this->withEverythingOnTheDefaultConnection(), stream: self::DEFAULT_STREAM, parcels: ['other-1' => 1]);
        $this->append(ecotone: $ecotone, stream: self::DEFAULT_STREAM, parcels: ['parcel-1' => 2, 'parcel-2' => 3]);

        $this->execute($ecotone, $run);

        self::assertSame(['parcel-1', 'parcel-2'], $projection->handled);
    }

    #[DataProvider('runs')]
    public function test_a_global_projection_reads_the_event_store_on_a_second_connection(string $run): void
    {
        $projection = $this->globalProjectionOverTheDefaultStream();
        $ecotone = $this->withEventStoreOnTheSecondConnection([$projection]);
        $this->append(ecotone: $this->withEverythingOnTheDefaultConnection(), stream: self::DEFAULT_STREAM, parcels: ['other-1' => 1]);
        $this->append(ecotone: $ecotone, stream: self::DEFAULT_STREAM, parcels: ['parcel-1' => 2, 'parcel-2' => 3]);

        $this->execute($ecotone, $run);

        self::assertSame(['parcel-1', 'parcel-2'], $projection->handled);
    }

    #[DataProvider('runs')]
    public function test_a_partitioned_projection_reads_one_stream_declared_on_a_second_connection(string $run): void
    {
        $projection = new #[Projection('parcels'), Partitioned, FromStream('parcel_stream', 'parcel')] class () {
            public array $handled = [];

            #[EventHandler('parcel.sent')]
            public function whenSent(array $event): void
            {
                $this->handled[] = $event['parcelId'];
            }

            #[ProjectionReset]
            public function reset(#[PartitionAggregateId] string $parcelId): void
            {
                $this->handled = array_values(array_diff($this->handled, [$parcelId]));
            }
        };
        $ecotone = $this->withParcelStreamOnTheSecondConnection($projection);
        $this->append(ecotone: $this->withParcelStreamOnTheDefaultConnection(), stream: 'parcel_stream', parcels: ['other-1' => 1]);
        $this->append(ecotone: $ecotone, stream: 'parcel_stream', parcels: ['parcel-1' => 2, 'parcel-2' => 3]);

        $this->execute($ecotone, $run);

        self::assertSame(['parcel-1', 'parcel-2'], $projection->handled);
    }

    #[DataProvider('runs')]
    public function test_a_global_projection_reads_one_stream_declared_on_a_second_connection(string $run): void
    {
        $projection = new #[Projection('parcels'), FromStream('parcel_stream')] class () {
            public array $handled = [];

            #[EventHandler('parcel.sent')]
            public function whenSent(array $event): void
            {
                $this->handled[] = $event['parcelId'];
            }

            #[ProjectionReset]
            public function reset(): void
            {
                $this->handled = [];
            }
        };
        $ecotone = $this->withParcelStreamOnTheSecondConnection($projection);
        $this->append(ecotone: $this->withParcelStreamOnTheDefaultConnection(), stream: 'parcel_stream', parcels: ['other-1' => 1]);
        $this->append(ecotone: $ecotone, stream: 'parcel_stream', parcels: ['parcel-1' => 2, 'parcel-2' => 3]);

        $this->execute($ecotone, $run);

        self::assertSame(['parcel-1', 'parcel-2'], $projection->handled);
    }

    #[DataProvider('runs')]
    public function test_a_global_projection_merges_streams_of_two_connections_in_time_order(string $run): void
    {
        $projection = $this->globalProjectionOverStreamsOfTwoConnections();
        $ecotone = $this->withParcelStreamOnTheSecondConnection($projection);
        $this->append(ecotone: $this->withParcelStreamOnTheDefaultConnection(), stream: 'parcel_stream', parcels: ['other-1' => 1]);
        $this->append(ecotone: $ecotone, stream: self::DEFAULT_STREAM, parcels: ['parcel-1' => 1, 'parcel-3' => 3, 'parcel-5' => 5]);
        $this->append(ecotone: $ecotone, stream: 'parcel_stream', parcels: ['parcel-2' => 2, 'parcel-4' => 4]);

        $this->execute($ecotone, $run);
        $ecotone->triggerProjection('parcels');

        self::assertSame(['parcel-1', 'parcel-2', 'parcel-3', 'parcel-4', 'parcel-5'], $projection->handled);
    }

    #[DataProvider('runs')]
    public function test_a_projection_partitioned_by_a_tag_reads_the_event_store_on_a_second_connection(string $run): void
    {
        $projection = $this->projectionPartitionedByTheParcelTag();
        $ecotone = $this->withEventStoreOnTheSecondConnection([$projection, $this->parcelConverter()], [ParcelWasLabelledForConnectionOfStreamTest::class]);
        $this->withEverythingOnTheDefaultConnection([$this->parcelConverter()], [ParcelWasLabelledForConnectionOfStreamTest::class])
            ->getGateway(EventStore::class)->appendTo(self::DEFAULT_STREAM, [new ParcelWasLabelledForConnectionOfStreamTest('other-1')]);
        $ecotone->getGateway(EventStore::class)->appendTo(self::DEFAULT_STREAM, [new ParcelWasLabelledForConnectionOfStreamTest('parcel-1'), new ParcelWasLabelledForConnectionOfStreamTest('parcel-2')]);

        $this->execute($ecotone, $run);

        self::assertSame(['parcel-1', 'parcel-2'], $projection->handled);
    }

    #[DataProvider('runs')]
    public function test_a_global_projection_keeps_two_streams_with_one_table_name_on_two_connections_apart(string $run): void
    {
        $projection = $this->globalProjectionOverStreamsOfTwoConnections();
        $stream = new #[Stream('parcel_stream')] class () {
        };
        $ecotone = $this->bootstrap(
            services: [$projection, $stream],
            configuration: EventSourcingConfiguration::createWithDefaults()->withDefaultEventStreamTableName('parcel_stream'),
            connections: [self::SECOND_CONNECTION => $this->connectionForTenantB()],
            extensionObjects: [DynamicConsistencyBoundaryConfiguration::createWithDefaults(), StreamConfiguration::create('parcel_stream')->withConnection(self::SECOND_CONNECTION)],
        );
        $this->append(ecotone: $ecotone, stream: self::DEFAULT_STREAM, parcels: ['parcel-1' => 1, 'parcel-3' => 3]);
        $this->append(ecotone: $ecotone, stream: 'parcel_stream', parcels: ['parcel-2' => 2, 'parcel-4' => 4]);

        $this->execute($ecotone, $run);
        $ecotone->triggerProjection('parcels');

        self::assertSame(['parcel-1', 'parcel-2', 'parcel-3', 'parcel-4'], $projection->handled);
    }

    public function test_a_global_projection_looks_up_the_gaps_of_each_stream_on_its_own_connection(): void
    {
        $projection = $this->globalProjectionOverStreamsOfTwoConnections();
        $ecotone = $this->withParcelStreamOnTheSecondConnection($projection);
        foreach ([[self::DEFAULT_STREAM, $this->connectionForTenantA(), 0], ['parcel_stream', $this->connectionForTenantB(), 1]] as [$stream, $connectionFactory, $offset]) {
            $this->append(ecotone: $ecotone, stream: $stream, parcels: ["{$stream}-before" => 1 + $offset]);
            $connection = $connectionFactory->createContext()->getDbalConnection();
            $connection->beginTransaction();
            $this->append(ecotone: $ecotone, stream: $stream, parcels: ["{$stream}-rolled-back" => 3 + $offset]);
            $connection->rollBack();
            $this->append(ecotone: $ecotone, stream: $stream, parcels: ["{$stream}-after" => 5 + $offset]);
        }

        $ecotone->triggerProjection('parcels')->triggerProjection('parcels');
        $this->append(ecotone: $ecotone, stream: 'parcel_stream', parcels: ['last' => 7]);
        $ecotone->triggerProjection('parcels');

        self::assertSame([
            self::DEFAULT_STREAM . '-before', 'parcel_stream-before', self::DEFAULT_STREAM . '-after', 'parcel_stream-after', 'last',
        ], $projection->handled);
    }

    public function test_a_partitioned_projection_names_the_second_connection_when_the_event_stream_table_is_missing_there(): void
    {
        $projection = $this->partitionedProjectionOverTheDefaultStream();
        $this->withEverythingOnTheDefaultConnection([$projection]);
        $ecotone = $this->withEventStoreOnTheSecondConnection([$projection], setUpTables: false);

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage("The '" . self::DEFAULT_STREAM . "' table required by the 'event_stream' feature does not exist on connection 'second_connection'");

        $ecotone->triggerProjection('parcels');
    }

    public function test_a_global_projection_names_the_second_connection_when_the_event_stream_table_is_missing_there(): void
    {
        $projection = $this->globalProjectionOverStreamsOfTwoConnections();
        $this->withParcelStreamOnTheDefaultConnection([$projection]);
        $ecotone = $this->withParcelStreamOnTheSecondConnection($projection, setUpTables: false);

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage("The 'parcel_stream' table required by the 'event_stream' feature does not exist on connection 'second_connection'");

        $ecotone->triggerProjection('parcels');
    }

    public function test_a_projection_partitioned_by_a_tag_names_the_second_connection_when_the_tag_tables_are_missing_there(): void
    {
        $services = [$this->projectionPartitionedByTheParcelTag(), $this->parcelConverter()];
        $this->withEverythingOnTheDefaultConnection($services, [ParcelWasLabelledForConnectionOfStreamTest::class]);
        $ecotone = $this->withEventStoreOnTheSecondConnection(services: $services, classes: [ParcelWasLabelledForConnectionOfStreamTest::class], setUpTables: false);

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage("table required by the 'event_tags' feature does not exist on connection 'second_connection'");

        $ecotone->triggerProjection('parcels');
    }

    #[DataProvider('runs')]
    public function test_a_global_projection_handles_the_events_beside_an_empty_stream_on_a_second_connection(string $run): void
    {
        $projection = $this->globalProjectionOverStreamsOfTwoConnections();
        $ecotone = $this->withParcelStreamOnTheSecondConnection($projection);
        $this->append(ecotone: $ecotone, stream: self::DEFAULT_STREAM, parcels: ['parcel-1' => 1]);

        $this->execute($ecotone, $run);

        self::assertSame(['parcel-1'], $projection->handled);
    }

    #[DataProvider('runs')]
    public function test_a_partitioned_projection_finds_nothing_in_an_empty_event_store_on_a_second_connection(string $run): void
    {
        $projection = $this->partitionedProjectionOverTheDefaultStream();
        $ecotone = $this->withEventStoreOnTheSecondConnection([$projection]);
        $this->append(ecotone: $this->withEverythingOnTheDefaultConnection(), stream: self::DEFAULT_STREAM, parcels: ['other-1' => 1]);

        $this->execute($ecotone, $run);

        self::assertSame([], $projection->handled);
    }

    public function test_a_global_projection_is_run_by_the_event_of_an_aggregate_stored_on_a_second_connection(): void
    {
        $projection = new #[Projection('parcels'), FromStream('registered_parcel_stream')] class () {
            public array $handled = [];

            #[EventHandler]
            public function whenRegistered(ParcelWasRegisteredForConnectionOfStreamTest $event): void
            {
                $this->handled[] = $event->parcelId;
            }
        };
        $ecotone = $this->withParcelAggregateOnTheSecondConnection([$projection]);

        $ecotone->sendCommandWithRouting('parcel.register', 'parcel-1');
        $ecotone->sendCommandWithRouting('parcel.register', 'parcel-2');

        self::assertSame(['parcel-1', 'parcel-2'], $projection->handled);
    }

    public function test_a_partitioned_projection_is_run_by_the_event_of_an_aggregate_stored_on_a_second_connection(): void
    {
        $projection = new #[Projection('parcels'), Partitioned, FromAggregateStream(ParcelForConnectionOfStreamTest::class)] class () {
            public array $handled = [];

            #[EventHandler]
            public function whenRegistered(ParcelWasRegisteredForConnectionOfStreamTest $event): void
            {
                $this->handled[] = $event->parcelId;
            }
        };
        $ecotone = $this->withParcelAggregateOnTheSecondConnection([$projection]);

        $ecotone->sendCommandWithRouting('parcel.register', 'parcel-1');
        $ecotone->sendCommandWithRouting('parcel.register', 'parcel-2');

        self::assertSame(['parcel-1', 'parcel-2'], $projection->handled);
    }

    public function test_an_asynchronous_projection_reads_the_stream_of_a_second_connection_when_its_channel_is_consumed(): void
    {
        $projection = new #[Projection('parcels'), Asynchronous('async'), FromStream('registered_parcel_stream')] class () {
            public array $handled = [];

            #[EventHandler]
            public function whenRegistered(ParcelWasRegisteredForConnectionOfStreamTest $event): void
            {
                $this->handled[] = $event->parcelId;
            }
        };
        $ecotone = $this->withParcelAggregateOnTheSecondConnection([$projection], [SimpleMessageChannelBuilder::createQueueChannel('async')]);
        $ecotone->sendCommandWithRouting('parcel.register', 'parcel-1');
        self::assertSame([], $projection->handled);

        $ecotone->run('async', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertSame(['parcel-1'], $projection->handled);
    }

    public function test_a_polling_projection_reads_the_stream_of_a_second_connection_when_its_poller_runs(): void
    {
        $projection = new #[Projection('parcels'), Polling('parcels_poller'), FromStream('registered_parcel_stream')] class () {
            public array $handled = [];

            #[EventHandler]
            public function whenRegistered(ParcelWasRegisteredForConnectionOfStreamTest $event): void
            {
                $this->handled[] = $event->parcelId;
            }
        };
        $ecotone = $this->withParcelAggregateOnTheSecondConnection([$projection]);
        $ecotone->sendCommandWithRouting('parcel.register', 'parcel-1');
        self::assertSame([], $projection->handled);

        $ecotone->run('parcels_poller', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertSame(['parcel-1'], $projection->handled);
    }

    public function test_a_streaming_channel_is_fed_from_the_stream_of_a_second_connection(): void
    {
        $consumer = new class () {
            public array $handled = [];

            #[InternalHandler(inputChannelName: 'parcels_channel', endpointId: 'parcels_consumer')]
            public function handle(ParcelWasRegisteredForConnectionOfStreamTest $event): void
            {
                $this->handled[] = $event->parcelId;
            }
        };
        $ecotone = $this->withParcelAggregateOnTheSecondConnection([$consumer], [
            SimpleMessageChannelBuilder::createStreamingChannel('parcels_channel'),
            EventStreamingChannelAdapter::create(streamChannelName: 'parcels_channel', endpointId: 'parcels_feeder', fromStream: 'registered_parcel_stream'),
        ]);
        $ecotone->sendCommandWithRouting('parcel.register', 'parcel-1');

        $ecotone->run('parcels_feeder', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $ecotone->run('parcels_consumer', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertSame(['parcel-1'], $consumer->handled);
    }

    public static function projectionsAndRuns(): iterable
    {
        foreach (['partitioned', 'global', 'tag'] as $kind) {
            foreach (['trigger', 'backfill', 'rebuild'] as $run) {
                yield "{$kind}, {$run}" => [$kind, $run];
            }
        }
    }

    #[DataProvider('projectionsAndRuns')]
    public function test_a_projection_reads_the_events_of_the_active_tenant(string $kind, string $run): void
    {
        $projection = match ($kind) {
            'partitioned' => $this->partitionedProjectionOverTheDefaultStream(),
            'global' => $this->globalProjectionOverTheDefaultStream(),
            'tag' => $this->projectionPartitionedByTheParcelTag(),
        };
        $sender = new class () {
            #[CommandHandler('parcel.send')]
            public function send(string $parcelId, #[Reference] EventStore $eventStore): void
            {
                $eventStore->appendTo(EventSourcingConfiguration::DEFAULT_EVENT_STREAM_TABLE_NAME, [Event::createWithType(eventType: 'parcel.sent', event: ['parcelId' => $parcelId], metadata: [
                    '_aggregate_type' => 'parcel',
                    '_aggregate_id' => $parcelId,
                    '_aggregate_version' => 1,
                ])]);
            }

            #[CommandHandler('parcel.label')]
            public function label(string $parcelId, #[Reference] EventStore $eventStore): void
            {
                $eventStore->appendTo(EventSourcingConfiguration::DEFAULT_EVENT_STREAM_TABLE_NAME, [new ParcelWasLabelledForConnectionOfStreamTest($parcelId)]);
            }
        };
        $services = [$projection, $sender, $this->parcelConverter()];
        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [...array_map(get_class(...), $services), ParcelWasLabelledForConnectionOfStreamTest::class],
            containerOrAvailableServices: [...$services, 'tenant_a_connection' => $this->connectionForTenantA(), 'tenant_b_connection' => $this->connectionForTenantB()],
            extensionObjects: [
                EventSourcingConfiguration::createWithDefaults(),
                DynamicConsistencyBoundaryConfiguration::createWithDefaults(),
                MultiTenantConfiguration::create('tenant', ['tenant_a' => 'tenant_a_connection', 'tenant_b' => 'tenant_b_connection']),
            ],
            enabledModules: [ModulePackageList::DBAL_PACKAGE, ModulePackageList::EVENT_SOURCING_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
        $command = $kind === 'tag' ? 'parcel.label' : 'parcel.send';
        $ecotone->sendCommandWithRouting(routingKey: $command, command: 'parcel-1', metadata: ['tenant' => 'tenant_a']);
        $ecotone->sendCommandWithRouting(routingKey: $command, command: 'parcel-1', metadata: ['tenant' => 'tenant_b']);
        $ecotone->sendCommandWithRouting(routingKey: $command, command: 'parcel-2', metadata: ['tenant' => 'tenant_b']);

        $this->execute(ecotone: $ecotone, run: $run, tenant: 'tenant_a');
        self::assertSame(['parcel-1'], $projection->handled);
        $projection->handled = [];

        $this->execute(ecotone: $ecotone, run: $run, tenant: 'tenant_b');
        self::assertSame(['parcel-1', 'parcel-2'], $projection->handled);
    }

    private function projectionPartitionedByTheParcelTag(): object
    {
        return new #[Projection('parcels'), Partitioned, FromTaggedStream('parcel')] class () {
            public array $handled = [];

            #[EventHandler]
            public function whenLabelled(ParcelWasLabelledForConnectionOfStreamTest $event): void
            {
                $this->handled[] = $event->parcelId;
            }

            #[ProjectionReset]
            public function reset(#[PartitionTagValue] string $parcelId): void
            {
                $this->handled = array_values(array_diff($this->handled, [$parcelId]));
            }
        };
    }

    private function globalProjectionOverStreamsOfTwoConnections(): object
    {
        return new #[Projection('parcels'), FromStream(EventSourcingConfiguration::DEFAULT_EVENT_STREAM_TABLE_NAME), FromStream('parcel_stream')] class () {
            public array $handled = [];

            #[EventHandler('parcel.sent')]
            public function whenSent(array $event): void
            {
                $this->handled[] = $event['parcelId'];
            }

            #[ProjectionReset]
            public function reset(): void
            {
                $this->handled = [];
            }
        };
    }

    private function parcelConverter(): object
    {
        return new class () {
            #[Converter]
            public function from(ParcelWasLabelledForConnectionOfStreamTest $event): array
            {
                return ['parcelId' => $event->parcelId];
            }

            #[Converter]
            public function to(array $event): ParcelWasLabelledForConnectionOfStreamTest
            {
                return new ParcelWasLabelledForConnectionOfStreamTest($event['parcelId']);
            }
        };
    }

    private function partitionedProjectionOverTheDefaultStream(): object
    {
        return new #[Projection('parcels'), Partitioned, FromStream(EventSourcingConfiguration::DEFAULT_EVENT_STREAM_TABLE_NAME, 'parcel')] class () {
            public array $handled = [];

            #[EventHandler('parcel.sent')]
            public function whenSent(array $event): void
            {
                $this->handled[] = $event['parcelId'];
            }

            #[ProjectionReset]
            public function reset(#[PartitionAggregateId] string $parcelId): void
            {
                $this->handled = array_values(array_diff($this->handled, [$parcelId]));
            }
        };
    }

    private function globalProjectionOverTheDefaultStream(): object
    {
        return new #[Projection('parcels'), FromStream(EventSourcingConfiguration::DEFAULT_EVENT_STREAM_TABLE_NAME)] class () {
            public array $handled = [];

            #[EventHandler('parcel.sent')]
            public function whenSent(array $event): void
            {
                $this->handled[] = $event['parcelId'];
            }

            #[ProjectionReset]
            public function reset(): void
            {
                $this->handled = [];
            }
        };
    }

    private function execute(FlowTestSupport $ecotone, string $run, ?string $tenant = null): void
    {
        if ($run === 'trigger') {
            $ecotone->triggerProjection('parcels', $tenant === null ? [] : ['tenant' => $tenant]);

            return;
        }

        $ecotone->runConsoleCommand("ecotone:projection:{$run}", ['name' => 'parcels', ...($tenant === null ? [] : ['header' => ["tenant:{$tenant}"]])]);
    }

    private function append(FlowTestSupport $ecotone, string $stream, array $parcels): void
    {
        foreach ($parcels as $parcelId => $timestamp) {
            $ecotone->getGateway(EventStore::class)->appendTo($stream, [Event::createWithType(eventType: 'parcel.sent', event: ['parcelId' => $parcelId], metadata: [
                'timestamp' => self::STARTED_AT + $timestamp,
                '_aggregate_type' => 'parcel',
                '_aggregate_id' => $parcelId,
                '_aggregate_version' => 1,
            ])]);
        }
    }

    private function withParcelAggregateOnTheSecondConnection(array $services, array $extensionObjects = []): FlowTestSupport
    {
        $converter = new class () {
            #[Converter]
            public function from(ParcelWasRegisteredForConnectionOfStreamTest $event): array
            {
                return ['parcelId' => $event->parcelId];
            }

            #[Converter]
            public function to(array $event): ParcelWasRegisteredForConnectionOfStreamTest
            {
                return new ParcelWasRegisteredForConnectionOfStreamTest($event['parcelId']);
            }
        };

        return $this->bootstrap(
            services: [...$services, $converter],
            configuration: EventSourcingConfiguration::createWithDefaults(),
            connections: [self::SECOND_CONNECTION => $this->connectionForTenantB()],
            classes: [ParcelForConnectionOfStreamTest::class, ParcelWasRegisteredForConnectionOfStreamTest::class],
            extensionObjects: [StreamConfiguration::create('registered_parcel_stream')->withConnection(self::SECOND_CONNECTION), ...$extensionObjects],
        );
    }

    private function withParcelStreamOnTheSecondConnection(object $projection, bool $setUpTables = true): FlowTestSupport
    {
        $stream = new #[Stream('parcel_stream')] class () {
        };

        return $this->bootstrap(
            services: [$projection, $stream],
            configuration: EventSourcingConfiguration::createWithDefaults(),
            connections: [self::SECOND_CONNECTION => $this->connectionForTenantB()],
            extensionObjects: [DynamicConsistencyBoundaryConfiguration::createWithDefaults(), StreamConfiguration::create('parcel_stream')->withConnection(self::SECOND_CONNECTION)],
            setUpTables: $setUpTables,
        );
    }

    private function withParcelStreamOnTheDefaultConnection(array $services = []): FlowTestSupport
    {
        $stream = new #[Stream('parcel_stream')] class () {
        };

        return $this->bootstrap(services: [...$services, $stream], configuration: EventSourcingConfiguration::createWithDefaults(), connections: []);
    }

    private function withEverythingOnTheDefaultConnection(array $services = [], array $classes = []): FlowTestSupport
    {
        return $this->bootstrap(services: $services, configuration: EventSourcingConfiguration::createWithDefaults(), connections: [], classes: $classes);
    }

    private function withEventStoreOnTheSecondConnection(array $services, array $classes = [], bool $setUpTables = true): FlowTestSupport
    {
        return $this->bootstrap(
            services: $services,
            configuration: EventSourcingConfiguration::create(self::SECOND_CONNECTION),
            connections: [self::SECOND_CONNECTION => $this->connectionForTenantB()],
            classes: $classes,
            setUpTables: $setUpTables,
        );
    }

    private function bootstrap(array $services, EventSourcingConfiguration $configuration, array $connections, array $classes = [], ?array $extensionObjects = null, bool $setUpTables = true): FlowTestSupport
    {
        return EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [...array_map(get_class(...), $services), ...$classes],
            containerOrAvailableServices: [...$services, DbalConnectionFactory::class => $this->connectionForTenantA(), ...$connections],
            extensionObjects: [$configuration, ...($extensionObjects ?? [DynamicConsistencyBoundaryConfiguration::createWithDefaults()])],
            enabledModules: [ModulePackageList::DBAL_PACKAGE, ModulePackageList::EVENT_SOURCING_PACKAGE],
            initialTime: new DateTimeImmutable('@' . (self::STARTED_AT + 60)),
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
#[NamedEvent('parcel.labelled')]
final readonly class ParcelWasLabelledForConnectionOfStreamTest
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
#[NamedEvent('parcel.registered')]
final readonly class ParcelWasRegisteredForConnectionOfStreamTest
{
    public function __construct(public string $parcelId)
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
#[AggregateType('registered_parcel')]
#[Stream('registered_parcel_stream')]
final class ParcelForConnectionOfStreamTest
{
    use WithAggregateVersioning;

    #[Identifier]
    private string $parcelId;

    #[CommandHandler('parcel.register')]
    public static function register(string $parcelId): array
    {
        return [new ParcelWasRegisteredForConnectionOfStreamTest($parcelId)];
    }

    #[Apply]
    public function whenRegistered(ParcelWasRegisteredForConnectionOfStreamTest $event): void
    {
        $this->parcelId = $event->parcelId;
    }
}
