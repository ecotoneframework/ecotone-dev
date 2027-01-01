<?php

declare(strict_types=1);

namespace Test\Ecotone\EventSourcing\Projecting;

use Ecotone\Api\Attribute\Around;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\AsynchronousRunningEndpoint;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\Header;
use Ecotone\Api\Attribute\InternalHandler;
use Ecotone\Api\Attribute\Polling;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\Dbal\ExtensionObject\DbalConfiguration;
use Ecotone\Api\Dbal\ExtensionObject\MultiTenantConfiguration;
use Ecotone\Api\EventSourcing\Event;
use Ecotone\Api\EventSourcing\EventSourcingConfiguration;
use Ecotone\Api\EventSourcing\Stream;
use Ecotone\Api\ExtensionObject\DistributedServiceMap;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\MediaType;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\ExtensionObject\TestConfiguration;
use Ecotone\Api\Interceptor\MethodInvocation;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Messaging\Message;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Api\Projecting\FromAggregateStream;
use Ecotone\Api\Projecting\FromStream;
use Ecotone\Api\Projecting\Partitioned;
use Ecotone\Api\Projecting\Projection;
use Ecotone\Api\Projecting\ProjectionBackfill;
use Ecotone\Api\Projecting\ProjectionDeployment;
use Ecotone\Api\Projecting\ProjectionRebuild;
use Ecotone\Api\Projecting\Streaming;
use Ecotone\Api\Pulse\PulseConfiguration;
use Ecotone\Test\LicenceTesting;
use PHPUnit\Framework\Attributes\DataProvider;
use Test\Ecotone\EventSourcing\EventSourcingMessagingTestCase;
use Test\Ecotone\EventSourcing\Fixture\Ticket\Command\ChangeAssignedPerson;
use Test\Ecotone\EventSourcing\Fixture\Ticket\Command\RegisterTicket;
use Test\Ecotone\EventSourcing\Fixture\Ticket\Event\AssignedPersonWasChanged;
use Test\Ecotone\EventSourcing\Fixture\Ticket\Event\TicketWasRegistered;
use Test\Ecotone\EventSourcing\Fixture\Ticket\Ticket;
use Test\Ecotone\EventSourcing\Fixture\Ticket\TicketEventConverter;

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
final class PulseProjectionsTest extends EventSourcingMessagingTestCase
{
    private object $pulse;
    private FlowTestSupport $pulseService;
    private FlowTestSupport $orderService;

    public static function storages(): iterable
    {
        yield 'in-memory' => ['in-memory'];
        yield 'dbal' => ['dbal'];
    }

    #[DataProvider('storages')]
    public function test_the_snapshot_lists_every_projection_with_its_mode_partitioning_and_initialization(string $storage): void
    {
        $synchronous = new #[Projection('tickets_sync'), FromAggregateStream(Ticket::class)] class () {
            #[EventHandler]
            public function when(TicketWasRegistered $event): void
            {
            }
        };
        $asynchronous = new #[Projection('tickets_async'), Asynchronous('tickets_async_channel'), FromAggregateStream(Ticket::class)] class () {
            #[EventHandler]
            public function when(TicketWasRegistered $event): void
            {
            }
        };
        $partitioned = new #[Projection('tickets_partitioned'), Partitioned, ProjectionRebuild(asyncChannelName: 'tickets_rebuild_channel', batchCompletionChannelName: 'tickets_batch_completion_channel'), ProjectionBackfill(asyncChannelName: 'tickets_backfill_channel'), FromAggregateStream(Ticket::class)] class () {
            #[EventHandler]
            public function when(TicketWasRegistered $event): void
            {
            }
        };
        $polling = new #[Projection('tickets_polling'), Polling('tickets_polling_runner'), FromAggregateStream(Ticket::class)] class () {
            #[EventHandler]
            public function when(TicketWasRegistered $event): void
            {
            }
        };
        $this->bootstrap($storage, [$synchronous, $asynchronous, $partitioned, $polling]);

        $before = $this->requestSnapshot()['projections'];
        $this->orderService->sendCommand(new RegisterTicket('ticket-1', 'John', 'bug'));
        $after = $this->requestSnapshot()['projections'];

        self::assertSame(
            [
                ['name' => 'tickets_async', 'mode' => 'asynchronous', 'partitioned' => false, 'manualKickOff' => false, 'asyncChannel' => 'tickets_async_channel', 'rebuildAsyncChannel' => null, 'backfillAsyncChannel' => null, 'rebuildBatchCompletionChannel' => null, 'backfillBatchCompletionChannel' => null],
                ['name' => 'tickets_partitioned', 'mode' => 'synchronous', 'partitioned' => true, 'manualKickOff' => false, 'asyncChannel' => null, 'rebuildAsyncChannel' => 'tickets_rebuild_channel', 'backfillAsyncChannel' => 'tickets_backfill_channel', 'rebuildBatchCompletionChannel' => 'tickets_batch_completion_channel', 'backfillBatchCompletionChannel' => 'tickets_backfill_channel'],
                ['name' => 'tickets_polling', 'mode' => 'polling', 'partitioned' => false, 'manualKickOff' => false, 'asyncChannel' => null, 'rebuildAsyncChannel' => null, 'backfillAsyncChannel' => null, 'rebuildBatchCompletionChannel' => null, 'backfillBatchCompletionChannel' => null],
                ['name' => 'tickets_sync', 'mode' => 'synchronous', 'partitioned' => false, 'manualKickOff' => false, 'asyncChannel' => null, 'rebuildAsyncChannel' => null, 'backfillAsyncChannel' => null, 'rebuildBatchCompletionChannel' => null, 'backfillBatchCompletionChannel' => null],
            ],
            array_map(fn (array $projection): array => array_intersect_key($projection, array_flip(['name', 'mode', 'partitioned', 'manualKickOff', 'asyncChannel', 'rebuildAsyncChannel', 'backfillAsyncChannel', 'rebuildBatchCompletionChannel', 'backfillBatchCompletionChannel'])), $before),
        );
        self::assertSame(
            ['tickets_async' => 'prepared', 'tickets_partitioned' => 'uninitialized', 'tickets_polling' => 'prepared', 'tickets_sync' => 'prepared'],
            array_column($before, 'initialization', 'name'),
        );
        self::assertSame('initialized', array_column($after, 'initialization', 'name')['tickets_sync']);
    }

    public function test_the_event_store_tables_are_reported_under_the_event_sourcing_package(): void
    {
        $this->bootstrap('dbal', [$this->asynchronousProjection()]);

        $snapshot = $this->requestSnapshot();
        $tables = array_column($snapshot['setup']['tables'], 'package', 'feature');

        self::assertSame('eventSourcing', $tables['event_stream']);
        self::assertSame('eventSourcing', $tables['projection_state']);
        self::assertSame('dbal', $tables['dead_letter']);
        self::assertSame(['core', 'dbal', 'eventSourcing', 'test'], array_column($snapshot['packages'], 'name'));
    }

    #[DataProvider('storages')]
    public function test_the_event_store_feature_reports_where_events_are_stored_and_how_many_are_read_at_a_time(string $storage): void
    {
        $this->bootstrap($storage, []);

        $features = array_column(array_column($this->requestSnapshot()['packages'], 'features', 'name')['eventSourcing'], null, 'name');

        self::assertTrue($features['Event store']['enabled']);
        self::assertSame($storage === 'dbal' ? 'database, connection ' . DbalConnectionFactory::class : 'in memory', $features['Event store']['settings']['Storage']);
        self::assertSame('1000', $features['Event store']['settings']['Load batch size']);
        self::assertStringContainsString('read back 1000 events at a time', $features['Event store']['hint']);
    }

    public function test_the_event_store_feature_reports_the_aggregates_it_snapshots_and_how_often(): void
    {
        $this->bootstrap('dbal', [], extensionObjects: [EventSourcingConfiguration::createWithDefaults()->withSnapshotsFor(Ticket::class, thresholdTrigger: 50)]);

        $eventStore = array_column(array_column($this->requestSnapshot()['packages'], 'features', 'name')['eventSourcing'], null, 'name')['Event store'];

        self::assertSame('Ticket every 50 events, in DocumentStore', $eventStore['settings']['Snapshots']);
        self::assertStringContainsString('Ticket is loaded from its latest snapshot and only the events after it, and a new snapshot is taken every 50 events.', $eventStore['hint']);
    }

    public function test_an_event_store_without_snapshots_says_every_aggregate_is_rebuilt_from_all_its_events(): void
    {
        $this->bootstrap('dbal', []);

        $eventStore = array_column(array_column($this->requestSnapshot()['packages'], 'features', 'name')['eventSourcing'], null, 'name')['Event store'];

        self::assertSame('none', $eventStore['settings']['Snapshots']);
        self::assertStringContainsString('No aggregate is snapshotted, so each one is rebuilt from all of its events.', $eventStore['hint']);
    }

    public function test_an_asynchronous_projection_consumer_is_instantly_retried_as_it_manages_its_own_transaction(): void
    {
        $this->bootstrap('dbal', [$this->asynchronousProjection()], extensionObjects: [DbalConfiguration::createWithDefaults()->withoutTransactionOnAsynchronousEndpoints(['tickets_async_channel'])]);

        $snapshot = $this->requestSnapshot();
        $consumer = array_column($snapshot['consumers'], 'features', 'name')['tickets_async_channel'];
        $instantRetries = array_column(array_column($snapshot['packages'], 'features', 'name')['core'], null, 'name')['Instant retries on asynchronous endpoints'];

        self::assertSame('by default, to endpoints running in a database transaction', $instantRetries['settings']['Applied']);

        self::assertContains(['name' => 'Instant retries', 'value' => '3 retries on any exception, as the projection manages its own transaction', 'scope' => 'global', 'handler' => null], $consumer);
    }

    #[DataProvider('storages')]
    public function test_a_service_without_projections_reports_an_empty_projections_list(string $storage): void
    {
        $this->bootstrap($storage, []);

        self::assertSame([], $this->requestSnapshot()['projections']);
    }

    #[DataProvider('storages')]
    public function test_events_appended_and_not_yet_projected_show_as_events_behind_until_the_projection_runs(string $storage): void
    {
        $projection = new #[Projection('tickets_async'), Asynchronous('tickets_async_channel'), FromAggregateStream(Ticket::class)] class () {
            #[EventHandler]
            public function when(TicketWasRegistered $event): void
            {
            }

            #[EventHandler]
            public function whenAssigned(AssignedPersonWasChanged $event): void
            {
            }
        };
        $this->bootstrap($storage, [$projection]);

        $this->orderService->sendCommand(new RegisterTicket('ticket-1', 'John', 'bug'));
        $this->orderService->sendCommand(new RegisterTicket('ticket-2', 'Jane', 'feature'));
        $this->orderService->sendCommand(new ChangeAssignedPerson('ticket-1', 'Mark'));
        $behind = $this->requestSnapshot()['projections'][0];

        $this->orderService->run('tickets_async_channel', ExecutionPollingMetadata::createWithFinishWhenNoMessages()->withExecutionTimeLimitInMilliseconds(10000));
        $caughtUp = $this->requestSnapshot()['projections'][0];

        self::assertSame(['events' => 3, 'atLeast' => false], $behind['eventsBehind']);
        self::assertSame(['events' => 0, 'atLeast' => false], $caughtUp['eventsBehind']);
        self::assertSame('initialized', $caughtUp['initialization']);
    }

    #[DataProvider('storages')]
    public function test_events_behind_is_capped_and_says_at_least_when_more_remain(string $storage): void
    {
        $projection = new #[Projection('tickets_async'), Asynchronous('tickets_async_channel'), FromAggregateStream(Ticket::class)] class () {
            #[EventHandler]
            public function when(TicketWasRegistered $event): void
            {
            }

            #[EventHandler]
            public function whenAssigned(AssignedPersonWasChanged $event): void
            {
            }
        };
        $this->bootstrap($storage, [$projection]);

        for ($ticket = 1; $ticket <= 1001; $ticket++) {
            $this->orderService->sendCommand(new RegisterTicket("ticket-{$ticket}", 'John', 'bug'));
        }

        self::assertSame(['events' => 1000, 'atLeast' => true], $this->requestSnapshot()['projections'][0]['eventsBehind']);
    }

    public function test_partitioned_projection_reports_total_partitions_and_how_many_are_behind(): void
    {
        $storage = 'dbal';
        $projection = new #[Projection('tickets_partitioned'), Partitioned, Asynchronous('tickets_partitioned_channel'), FromAggregateStream(Ticket::class)] class () {
            #[EventHandler]
            public function when(TicketWasRegistered $event): void
            {
            }

            #[EventHandler]
            public function whenAssigned(AssignedPersonWasChanged $event): void
            {
            }
        };
        $this->bootstrap($storage, [$projection]);

        $this->orderService->sendCommand(new RegisterTicket('ticket-1', 'John', 'bug'));
        $this->orderService->sendCommand(new RegisterTicket('ticket-2', 'Jane', 'feature'));
        $behind = $this->requestSnapshot()['projections'][0];

        $this->orderService->run('tickets_partitioned_channel', ExecutionPollingMetadata::createWithFinishWhenNoMessages()->withExecutionTimeLimitInMilliseconds(10000));
        $this->orderService->sendCommand(new ChangeAssignedPerson('ticket-1', 'Mark'));
        $oneBehind = $this->requestSnapshot()['projections'][0];

        self::assertSame(['total' => 2, 'inspected' => 2, 'behind' => 2, 'atLeast' => false], $behind['partitions']);
        self::assertSame(['total' => 2, 'inspected' => 2, 'behind' => 1, 'atLeast' => false], $oneBehind['partitions']);
        self::assertNull($behind['eventsBehind']);
    }

    #[DataProvider('storages')]
    public function test_a_projection_of_two_streams_reports_one_position_per_declared_stream(string $storage): void
    {
        $projection = new #[Projection('tickets_of_two_streams'), FromAggregateStream(Ticket::class), FromStream('pulse_second_stream')] class () {
            #[EventHandler]
            public function when(TicketWasRegistered $event): void
            {
            }
        };
        $this->bootstrap($storage, [$projection, new #[Stream('pulse_second_stream')] class () {}]);
        $eventNotHandled = Event::createWithType(eventType: 'ticket.not_projected', event: ['ticketId' => 'ticket-1'], metadata: [MessageHeaders::EVENT_AGGREGATE_ID => 'ticket-1', MessageHeaders::EVENT_AGGREGATE_TYPE => 'other', MessageHeaders::EVENT_AGGREGATE_VERSION => 1]);

        $this->orderService->withEventStream('pulse_second_stream', [$eventNotHandled]);
        $this->orderService->sendCommand(new RegisterTicket(ticketId: 'ticket-1', assignedPerson: 'John', ticketType: 'bug'));
        $this->orderService->sendCommand(new RegisterTicket(ticketId: 'ticket-2', assignedPerson: 'John', ticketType: 'bug'));

        self::assertSame(
            md5('pulse_second_stream=1:;ecotone_event_stream=2:;'),
            $this->requestSnapshot()['projections'][0]['positionDigest'],
        );
    }

    #[DataProvider('storages')]
    public function test_the_position_digest_changes_only_when_the_projection_moves(string $storage): void
    {
        $projection = new #[Projection('tickets_async'), Asynchronous('tickets_async_channel'), FromAggregateStream(Ticket::class)] class () {
            #[EventHandler]
            public function when(TicketWasRegistered $event): void
            {
            }
        };
        $this->bootstrap($storage, [$projection]);

        $this->orderService->sendCommand(new RegisterTicket('ticket-1', 'John', 'bug'));
        $initial = $this->requestSnapshot()['projections'][0]['positionDigest'];
        $this->orderService->sendCommand(new RegisterTicket('ticket-2', 'Jane', 'bug'));
        $eventsAppendedProjectionIdle = $this->requestSnapshot()['projections'][0]['positionDigest'];
        $this->orderService->run('tickets_async_channel', ExecutionPollingMetadata::createWithFinishWhenNoMessages()->withExecutionTimeLimitInMilliseconds(10000));
        $afterRun = $this->requestSnapshot()['projections'][0]['positionDigest'];

        self::assertSame($initial, $eventsAppendedProjectionIdle);
        self::assertNotSame($initial, $afterRun);
    }

    #[DataProvider('storages')]
    public function test_a_streaming_projection_is_reported_with_the_reason_its_position_cannot_be_read(string $storage): void
    {
        $projection = new #[Projection('tickets_streaming'), Streaming('tickets_stream')] class () {
            #[EventHandler]
            public function when(TicketWasRegistered $event): void
            {
            }
        };
        $this->bootstrap($storage, [$projection], extensionObjects: [SimpleMessageChannelBuilder::createStreamingChannel('tickets_stream', conversionMediaType: MediaType::createApplicationXPHP())]);

        $streaming = $this->requestSnapshot()['projections'][0];

        self::assertSame('tickets_streaming', $streaming['name']);
        self::assertSame('streaming', $streaming['mode']);
        self::assertFalse($streaming['partitioned']);
        self::assertSame('tickets_stream', $streaming['asyncChannel']);
        self::assertNull($streaming['eventsBehind']);
        self::assertSame('A streaming projection keeps no position of its own: it consumes the channel tickets_stream, so how far it is behind is the depth of that channel, which the channels section reports.', $streaming['unavailable']);
    }

    public function test_partitions_inspected_are_capped_and_behind_says_at_least_when_more_remain(): void
    {
        $projection = new #[Projection('tickets_partitioned'), Partitioned, Asynchronous('tickets_partitioned_channel'), FromAggregateStream(Ticket::class)] class () {
            #[EventHandler]
            public function when(TicketWasRegistered $event): void
            {
            }
        };
        $this->bootstrap('dbal', [$projection]);

        for ($ticket = 1; $ticket <= 101; $ticket++) {
            $this->orderService->sendCommand(new RegisterTicket("ticket-{$ticket}", 'John', 'bug'));
        }

        self::assertSame(['total' => 101, 'inspected' => 100, 'behind' => 100, 'atLeast' => true], $this->requestSnapshot()['projections'][0]['partitions']);
    }

    public function test_projections_of_a_multi_tenant_service_are_left_out_of_the_snapshot_without_a_tenant(): void
    {
        $this->bootstrap('dbal', [$this->asynchronousProjection()], multiTenant: true);

        $snapshot = $this->requestSnapshot();

        self::assertSame(['header' => 'tenant', 'tenants' => ['tenant_a', 'tenant_b']], $snapshot['tenancy']);
        self::assertArrayNotHasKey('projections', $snapshot);
    }

    public function test_projections_of_a_multi_tenant_service_are_reported_from_the_event_store_of_the_tenant_asked(): void
    {
        $this->bootstrap('dbal', [$this->asynchronousProjection()], multiTenant: true);
        $this->orderService->sendCommand(new RegisterTicket('ticket-1', 'Johny', 'alert'), metadata: ['tenant' => 'tenant_a']);

        $ofTenantA = $this->requestSnapshot('tenant_a');
        $ofTenantB = $this->requestSnapshot('tenant_b');

        self::assertSame('tenant_a', $ofTenantA['tenant']);
        self::assertSame('tickets_async', $ofTenantA['projections'][0]['name']);
        self::assertNull($ofTenantA['projections'][0]['unavailable']);
        self::assertSame(['events' => 1, 'atLeast' => false], $ofTenantA['projections'][0]['eventsBehind']);
        self::assertSame(['events' => 0, 'atLeast' => false], $ofTenantB['projections'][0]['eventsBehind']);
    }

    public function test_backfilling_from_pulse_a_projection_initialized_from_the_console_projects_its_events(): void
    {
        $backfilled = new #[Projection('tickets_kick_off_backfilled'), ProjectionDeployment(manualKickOff: true), FromAggregateStream(Ticket::class)] class () {
            public int $handled = 0;

            #[EventHandler]
            public function when(TicketWasRegistered $event): void
            {
                $this->handled++;
            }
        };
        $this->bootstrap('dbal', [$backfilled], initializeProjections: false);
        self::assertSame(['tickets_kick_off_backfilled' => 'uninitialized'], array_column($this->requestSnapshot()['projections'], 'initialization', 'name'));
        self::assertSame(['tickets_kick_off_backfilled' => true], array_column($this->requestSnapshot()['projections'], 'manualKickOff', 'name'));
        $this->orderService->runConsoleCommand('ecotone:projection:init', ['name' => 'tickets_kick_off_backfilled']);
        $this->orderService->sendCommand(new RegisterTicket('ticket-1', 'Johny', 'alert'));
        self::assertSame(['tickets_kick_off_backfilled' => 'prepared'], array_column($this->requestSnapshot()['projections'], 'initialization', 'name'));

        $this->act('ecotone.pulse.projections.backfill', 'tickets_kick_off_backfilled', '1af7651916cd43dd8448eb211c80319c');

        self::assertSame(['tickets_kick_off_backfilled' => 'initialized'], array_column($this->requestSnapshot()['projections'], 'initialization', 'name'));
        self::assertSame(1, $backfilled->handled);
    }

    private function asynchronousProjection(): object
    {
        return new #[Projection('tickets_async'), Asynchronous('tickets_async_channel'), FromAggregateStream(Ticket::class)] class () {
            #[EventHandler]
            public function when(TicketWasRegistered $event): void
            {
            }
        };
    }

    public function test_asynchronous_rebuild_of_a_tenant_completes_in_that_tenants_group_and_is_listed_for_that_tenant_only(): void
    {
        $partitioned = new #[Projection('tickets_partitioned'), Partitioned, ProjectionRebuild(asyncChannelName: 'tickets_rebuild_channel', batchCompletionChannelName: 'tickets_batch_completion_channel'), FromAggregateStream(Ticket::class)] class () {
            public array $tickets = [];

            #[EventHandler]
            public function when(TicketWasRegistered $event): void
            {
                $this->tickets[] = $event->getTicketId();
            }
        };
        $this->bootstrap('dbal', [$partitioned], multiTenant: true);
        $this->orderService->sendCommand(new RegisterTicket('ticket-1', 'Johny', 'alert'), metadata: ['tenant' => 'tenant_a']);
        $partitioned->tickets = [];

        $this->act('ecotone.pulse.projections.rebuild', 'tickets_partitioned', '0af7651916cd43dd8448eb211c80319c', 'tenant_a');
        $this->orderService->run('tickets_rebuild_channel', ExecutionPollingMetadata::createWithFinishWhenNoMessages()->withExecutionTimeLimitInMilliseconds(10000));
        $this->orderService->run('tickets_batch_completion_channel', ExecutionPollingMetadata::createWithFinishWhenNoMessages()->withExecutionTimeLimitInMilliseconds(10000));

        $runsOf = static fn (array $snapshot): array => array_map(static fn (array $group): array => [$group['state'], $group['expectedSize'], $group['recorded']], array_values(array_filter($snapshot['gathering']['groups'] ?? [], static fn (array $group): bool => $group['endpointId'] === 'tickets_partitioned.rebuild')));
        self::assertSame([['released', 1, 1]], $runsOf($this->requestSnapshot('tenant_a')));
        self::assertSame([], $runsOf($this->requestSnapshot('tenant_b')));
        self::assertSame(['ticket-1'], $partitioned->tickets);
        self::assertSame([['tickets_partitioned', 'done', 1, 1]], $this->runsListedFor('tenant_a'));
        self::assertSame([], $this->runsListedFor('tenant_b'));
    }

    public function test_asynchronous_rebuild_of_a_tenant_without_partitions_completes_in_that_tenants_group(): void
    {
        $partitioned = new #[Projection('tickets_partitioned'), Partitioned, ProjectionRebuild(asyncChannelName: 'tickets_rebuild_channel', batchCompletionChannelName: 'tickets_batch_completion_channel'), FromAggregateStream(Ticket::class)] class () {
            #[EventHandler]
            public function when(TicketWasRegistered $event): void
            {
            }
        };
        $this->bootstrap('dbal', [$partitioned], multiTenant: true);
        $this->orderService->sendCommand(new RegisterTicket('ticket-1', 'Johny', 'alert'), metadata: ['tenant' => 'tenant_b']);

        $this->act('ecotone.pulse.projections.rebuild', 'tickets_partitioned', '0af7651916cd43dd8448eb211c80319c', 'tenant_a');
        $this->orderService->run('tickets_batch_completion_channel', ExecutionPollingMetadata::createWithFinishWhenNoMessages()->withExecutionTimeLimitInMilliseconds(10000));

        self::assertSame([['tickets_partitioned', 'done', 0, 0]], $this->runsListedFor('tenant_a'));
        self::assertSame([], $this->runsListedFor('tenant_b'));
    }

    public function test_metadata_of_a_rebuild_request_reaches_its_batches_while_framework_headers_do_not(): void
    {
        $partitioned = new #[Projection('tickets_partitioned'), Partitioned, ProjectionRebuild(partitionBatchSize: 1, asyncChannelName: 'tickets_rebuild_channel', batchCompletionChannelName: 'tickets_batch_completion_channel'), FromAggregateStream(Ticket::class)] class () {
            #[EventHandler]
            public function when(TicketWasRegistered $event): void
            {
            }
        };
        $batches = new class () {
            public array $headers = [];

            #[Around(pointcut: AsynchronousRunningEndpoint::class)]
            public function observe(MethodInvocation $invocation, Message $message): mixed
            {
                if ($message->getHeaders()->containsKey(MessageHeaders::POLLED_CHANNEL_NAME) && $message->getHeaders()->get(MessageHeaders::POLLED_CHANNEL_NAME) === 'tickets_rebuild_channel') {
                    $this->headers[] = $message->getHeaders()->headers();
                }

                return $invocation->proceed();
            }
        };
        $this->bootstrap('dbal', [$partitioned, $batches]);
        $this->orderService->sendCommand(new RegisterTicket('ticket-1', 'Johny', 'alert'));
        $this->orderService->sendCommand(new RegisterTicket('ticket-2', 'Anna', 'alert'));

        $this->act('ecotone.pulse.projections.rebuild', 'tickets_partitioned', '0af7651916cd43dd8448eb211c80319c', metadata: ['requestedBy' => 'operations']);
        $this->orderService->run('tickets_rebuild_channel', ExecutionPollingMetadata::createWithFinishWhenNoMessages()->withExecutionTimeLimitInMilliseconds(10000));

        self::assertCount(2, $batches->headers);
        self::assertSame(['operations', 'operations'], array_map(static fn (array $headers): ?string => $headers['requestedBy'] ?? null, $batches->headers));
        self::assertNotSame($batches->headers[0][MessageHeaders::MESSAGE_ID], $batches->headers[1][MessageHeaders::MESSAGE_ID]);
        self::assertSame([false, false], array_map(static fn (array $headers): bool => array_key_exists(MessageHeaders::PARENT_MESSAGE_ID, $headers), $batches->headers));
    }

    private function bootstrap(string $storage, array $projections, bool $multiTenant = false, array $extensionObjects = [], bool $initializeProjections = true): void
    {
        $this->pulse = new class () {
            public array $snapshots = [];
            public array $queryResults = [];

            #[InternalHandler('ecotone.pulse.snapshot_received')]
            public function received(string $snapshot): void
            {
                $this->snapshots[] = $snapshot;
            }

            #[InternalHandler('ecotone.pulse.query_result_received')]
            public function queryResult(string $result, #[Header('ecotone_pulse_query_id')] string $queryId): void
            {
                $this->queryResults[$queryId] = $result;
            }
        };
        $channels = [
            SimpleMessageChannelBuilder::createQueueChannel('order_channel'),
            SimpleMessageChannelBuilder::createQueueChannel('pulse_channel'),
            SimpleMessageChannelBuilder::createQueueChannel('tickets_async_channel'),
            SimpleMessageChannelBuilder::createQueueChannel('tickets_partitioned_channel'),
            SimpleMessageChannelBuilder::createQueueChannel('tickets_rebuild_channel'),
            SimpleMessageChannelBuilder::createQueueChannel('tickets_batch_completion_channel'),
            SimpleMessageChannelBuilder::createQueueChannel('tickets_backfill_channel'),
        ];
        $dbal = $storage === 'dbal';
        $this->orderService = $this->bootstrapFlowTesting(
            classesToResolve: [...array_map(fn (object $projection): string => $projection::class, $projections), Ticket::class, TicketEventConverter::class],
            containerOrAvailableServices: [
                ...$projections,
                new TicketEventConverter(),
                ...($multiTenant ? ['tenant_a_connection' => $this->connectionForTenantA(), 'tenant_b_connection' => $this->connectionForTenantB()] : []),
                ...($dbal && ! $multiTenant ? [DbalConnectionFactory::class => self::getConnectionFactory()] : []),
            ],
            extensionObjects: [
                ...$channels,
                ...$extensionObjects,
                DistributedServiceMap::initialize()->withCommandMapping(targetServiceName: 'ecotone_pulse', channelName: 'pulse_channel'),
                ServiceConfiguration::createWithDefaults()->withServiceName('order_service'),
                PulseConfiguration::createWithDefaults('ecotone_pulse'),
                ...($multiTenant ? [DbalConfiguration::createForTesting(), MultiTenantConfiguration::create('tenant', ['tenant_a' => 'tenant_a_connection', 'tenant_b' => 'tenant_b_connection'])] : []),
            ],
            enabledModules: $dbal ? [ModulePackageList::DBAL_PACKAGE, ModulePackageList::EVENT_SOURCING_PACKAGE] : [ModulePackageList::EVENT_SOURCING_PACKAGE],
            testConfiguration: TestConfiguration::createWithDefaults()->withDatabaseTablesSetUpOnBootstrap($initializeProjections),
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
        if (! $initializeProjections) {
            $this->orderService->setupDatabaseTables(initializeProjections: false);
        }
        $this->pulseService = $this->bootstrapFlowTesting(
            classesToResolve: [$this->pulse::class],
            containerOrAvailableServices: [$this->pulse],
            extensionObjects: [
                ...$channels,
                DistributedServiceMap::initialize()->withCommandMapping(targetServiceName: 'order_service', channelName: 'order_channel'),
                ServiceConfiguration::createWithDefaults()->withServiceName('ecotone_pulse'),
            ],
            enabledModules: [],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }

    private function act(string $routingKey, string $projection, string $tracingId, ?string $tenant = null, array $metadata = []): void
    {
        $this->pulseService->getDistributedBus()->sendMessage('order_service', $routingKey, json_encode(['projection' => $projection], JSON_THROW_ON_ERROR), MediaType::APPLICATION_JSON, metadata: [...$metadata, MessageHeaders::TRACING_ID => $tracingId, ...($tenant === null ? [] : ['tenant' => $tenant])], replyRoutingKey: 'ecotone.pulse.snapshot_received');
        $this->orderService->run('order_channel', ExecutionPollingMetadata::createWithFinishWhenNoMessages()->withExecutionTimeLimitInMilliseconds(10000));
        $this->pulseService->run('pulse_channel', ExecutionPollingMetadata::createWithFinishWhenNoMessages()->withExecutionTimeLimitInMilliseconds(10000));
    }

    private function runsListedFor(string $tenant): array
    {
        $queryId = 'query-' . (count($this->pulse->queryResults) + 1);
        $this->pulseService->getDistributedBus()->sendMessage('order_service', 'ecotone.pulse.trackings.list', json_encode(['since' => '2000-01-01T00:00:00+00:00'], JSON_THROW_ON_ERROR), MediaType::APPLICATION_JSON, metadata: ['ecotone_pulse_query_id' => $queryId, 'tenant' => $tenant], replyRoutingKey: 'ecotone.pulse.query_result_received');
        $this->orderService->run('order_channel', ExecutionPollingMetadata::createWithFinishWhenNoMessages()->withExecutionTimeLimitInMilliseconds(10000));
        $this->pulseService->run('pulse_channel', ExecutionPollingMetadata::createWithFinishWhenNoMessages()->withExecutionTimeLimitInMilliseconds(10000));

        return array_map(static fn (array $run): array => [$run['reference'], $run['state'], $run['batchesDone'], $run['batchCount']], json_decode($this->pulse->queryResults[$queryId], true, flags: JSON_THROW_ON_ERROR)['trackings']);
    }

    private function requestSnapshot(?string $tenant = null): array
    {
        $this->pulseService->getDistributedBus()->sendMessage('order_service', 'ecotone.pulse.snapshot', '{}', MediaType::APPLICATION_JSON, metadata: $tenant === null ? [] : ['tenant' => $tenant], replyRoutingKey: 'ecotone.pulse.snapshot_received');
        $this->orderService->run('order_channel', ExecutionPollingMetadata::createWithFinishWhenNoMessages()->withExecutionTimeLimitInMilliseconds(10000));
        $this->pulseService->run('pulse_channel', ExecutionPollingMetadata::createWithFinishWhenNoMessages()->withExecutionTimeLimitInMilliseconds(10000));

        return json_decode(array_pop($this->pulse->snapshots), true, flags: JSON_THROW_ON_ERROR);
    }
}
