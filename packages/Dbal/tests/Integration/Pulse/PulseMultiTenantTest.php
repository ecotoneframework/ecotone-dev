<?php

declare(strict_types=1);

namespace Test\Ecotone\Dbal\Integration\Pulse;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Cache\QueryCacheProfile;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Result;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\Header;
use Ecotone\Api\Attribute\Headers;
use Ecotone\Api\Attribute\InternalHandler;
use Ecotone\Api\Attribute\PartitionDeadLetter;
use Ecotone\Api\Dbal\DbalConnection;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\Dbal\ExtensionObject\DbalBackedMessageChannelBuilder;
use Ecotone\Api\Dbal\ExtensionObject\DbalConfiguration;
use Ecotone\Api\Dbal\ExtensionObject\DbalConnectionReference;
use Ecotone\Api\Dbal\ExtensionObject\MultiTenantConfiguration;
use Ecotone\Api\Dbal\Tracing\FlowTrackingConfiguration;
use Ecotone\Api\EventSourcing\Event;
use Ecotone\Api\ExtensionObject\DistributedServiceMap;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\MediaType;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\ExtensionObject\TestConfiguration;
use Ecotone\Api\Gateway\DistributedBusHeader;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Api\Projecting\FromStream;
use Ecotone\Api\Projecting\Projection;
use Ecotone\Api\Projecting\ProjectionDeployment;
use Ecotone\Api\Pulse\PulseConfiguration;
use Ecotone\Api\Tracing\SpanContext;
use Ecotone\Api\Tracing\TracingConfiguration;
use Ecotone\Api\Tracing\TracingLevel;
use Ecotone\Messaging\Config\ConfigurationException;
use Ecotone\Messaging\Support\InvalidArgumentException;
use Ecotone\Projecting\ProjectionOperations;
use Ecotone\Test\LicenceTesting;
use Interop\Queue\ConnectionFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Test\Ecotone\Dbal\DbalMessagingTestCase;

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
final class PulseMultiTenantTest extends DbalMessagingTestCase
{
    private const TRACE_OF_TENANT_A = '0af7651916cd43dd8448eb211c80319c';
    private const TRACE_OF_TENANT_B = '1bf7651916cd43dd8448eb211c80319d';
    private const CALLER_SPAN = 'b7ad6b7169203331';

    private object $pulse;
    private object $projection;
    private object $kickoffProjection;
    private object $orders;
    private FlowTestSupport $orderService;
    private FlowTestSupport $pulseService;

    public function test_a_snapshot_request_without_a_tenant_advertises_the_tenants_and_leaves_out_the_tenant_scoped_sections(): void
    {
        $this->bootstrap();

        $snapshot = $this->requestSnapshot();

        self::assertSame(['header' => 'tenant', 'tenants' => ['tenant_a', 'tenant_b']], $snapshot['tenancy']);
        self::assertArrayHasKey('overview', $snapshot);
        self::assertArrayHasKey('flowGraph', $snapshot);
        self::assertSame(['enabled' => true], $snapshot['deadLetter']);
        self::assertSame('dbal', $snapshot['tracing']['storage']);
        self::assertArrayNotHasKey('deadLetters', $snapshot);
        self::assertArrayNotHasKey('flowTypes', $snapshot['tracing']);
        self::assertArrayNotHasKey('tenant', $snapshot);
    }

    public function test_the_multi_tenant_connections_feature_lists_the_tenants_and_their_header(): void
    {
        $this->bootstrap();

        $features = array_column(array_column($this->requestSnapshot()['packages'], 'features', 'name')['dbal'], null, 'name');

        self::assertTrue($features['Multi-tenant connections']['enabled']);
        self::assertSame(['tenant_a, tenant_b (header tenant)'], array_values($features['Multi-tenant connections']['settings']));
    }

    public function test_a_snapshot_request_with_a_tenant_carries_the_dead_letters_of_that_tenant_only(): void
    {
        $this->bootstrap();
        $this->failOrder('milk', 'tenant_a');
        $this->failOrder('bread', 'tenant_b');
        $this->failOrder('eggs', 'tenant_b');

        $ofTenantA = $this->requestSnapshot('tenant_a');
        $ofTenantB = $this->requestSnapshot('tenant_b');

        self::assertSame('tenant_a', $ofTenantA['tenant']);
        self::assertSame(1, $ofTenantA['deadLetters']['total']);
        self::assertSame(['milk'], array_column($ofTenantA['deadLetters']['recent'], 'payload'));
        self::assertSame('tenant_b', $ofTenantB['tenant']);
        self::assertSame(2, $ofTenantB['deadLetters']['total']);
        self::assertEqualsCanonicalizing(['bread', 'eggs'], array_column($ofTenantB['deadLetters']['recent'], 'payload'));
        self::assertArrayNotHasKey('tenancy', $ofTenantA);
        self::assertArrayNotHasKey('overview', $ofTenantA);
    }

    public function test_a_snapshot_request_with_a_tenant_carries_the_flow_types_of_that_tenant_only(): void
    {
        $this->bootstrap();
        $this->orderService->sendCommandWithRouting('ticket.create', 'first', metadata: ['tenant' => 'tenant_a', MessageHeaders::TRACEPARENT => (new SpanContext(self::TRACE_OF_TENANT_A, self::CALLER_SPAN))->toTraceparent()]);

        $ofTenantA = $this->requestSnapshot('tenant_a');
        $ofTenantB = $this->requestSnapshot('tenant_b');

        self::assertSame(['ticket.create'], array_column($ofTenantA['tracing']['flowTypes'], 'flowType'));
        self::assertSame([], $ofTenantB['tracing']['flowTypes']);
        self::assertArrayNotHasKey('storage', $ofTenantA['tracing']);
    }

    public function test_only_the_tenant_whose_dead_letters_changed_sends_them_again(): void
    {
        $this->bootstrap();
        $this->failOrder('milk', 'tenant_a');
        $this->failOrder('bread', 'tenant_b');
        $heldOfTenantA = $this->requestSnapshot('tenant_a')['digests'];
        $heldOfTenantB = $this->requestSnapshot('tenant_b')['digests'];

        $this->failOrder('eggs', 'tenant_b');
        $ofTenantA = $this->ask('ecotone.pulse.snapshot', json_encode(['known' => $heldOfTenantA], JSON_THROW_ON_ERROR), 'tenant_a');
        $ofTenantB = $this->ask('ecotone.pulse.snapshot', json_encode(['known' => $heldOfTenantB], JSON_THROW_ON_ERROR), 'tenant_b');

        self::assertSame('tenant_a', $ofTenantA['tenant']);
        self::assertArrayNotHasKey('deadLetters', $ofTenantA);
        self::assertSame($heldOfTenantA['deadLetters'], $ofTenantA['digests']['deadLetters']);
        self::assertSame('tenant_b', $ofTenantB['tenant']);
        self::assertSame(2, $ofTenantB['deadLetters']['total']);
        self::assertNotSame($heldOfTenantB['deadLetters'], $ofTenantB['digests']['deadLetters']);
    }

    public function test_an_action_in_a_tenant_replies_with_only_the_sections_of_that_tenant_it_changed(): void
    {
        $this->bootstrap();
        $this->failOrder('milk', 'tenant_a');
        $this->failOrder('bread', 'tenant_b');

        $reply = $this->ask('ecotone.pulse.dead_letter.delete', json_encode(['filter' => ['messageName' => 'order.place']], JSON_THROW_ON_ERROR), 'tenant_b');

        self::assertSame('tenant_b', $reply['tenant']);
        self::assertTrue($reply['partial']);
        self::assertSame(0, $reply['deadLetters']['total']);
        self::assertEqualsCanonicalizing(['channels', 'deadLetters'], array_keys($reply['digests']));
        self::assertSame([], array_intersect(['tracing', 'setup', 'projections', 'overview', 'flowGraph'], array_keys($reply)));
        self::assertSame(1, $this->requestSnapshot('tenant_a')['deadLetters']['total']);
    }

    public function test_replaying_dead_letters_by_ids_replays_them_in_the_tenant_that_was_asked(): void
    {
        $this->bootstrap();
        $this->failOrder('milk', 'tenant_a');
        $this->failOrder('bread', 'tenant_b');
        $messageId = $this->requestSnapshot('tenant_a')['deadLetters']['recent'][0]['messageId'];

        $this->orders->failing = false;
        $snapshot = $this->ask('ecotone.pulse.dead_letter.replay', json_encode(['messageIds' => [$messageId], 'targetChannel' => 'async']), 'tenant_a');
        $this->consumeAsync(1);

        self::assertSame([['milk', 'tenant_a']], $this->orders->replayed);
        self::assertSame('tenant_a', $snapshot['tenant']);
        self::assertSame(0, $snapshot['deadLetters']['total']);
        self::assertSame(1, $this->requestSnapshot('tenant_b')['deadLetters']['total']);
    }

    public function test_replaying_dead_letters_by_filter_replays_them_in_the_tenant_that_was_asked(): void
    {
        $this->bootstrap();
        $this->failOrder('milk', 'tenant_a');
        $this->failOrder('bread', 'tenant_b');
        $this->failOrder('eggs', 'tenant_b');

        $this->orders->failing = false;
        $snapshot = $this->ask('ecotone.pulse.dead_letter.replay', json_encode(['filter' => ['exceptionClass' => RuntimeException::class], 'targetChannel' => 'async']), 'tenant_b');
        $this->consumeAsync(2);

        self::assertEqualsCanonicalizing([['bread', 'tenant_b'], ['eggs', 'tenant_b']], $this->orders->replayed);
        self::assertSame(0, $snapshot['deadLetters']['total']);
        self::assertSame(1, $this->requestSnapshot('tenant_a')['deadLetters']['total']);
    }

    public function test_a_partition_key_is_held_and_replayed_in_order_in_the_tenant_whose_message_failed(): void
    {
        $this->bootstrap();
        $this->orderService->sendCommandWithRouting('order.place', 'milk', metadata: ['tenant' => 'tenant_a', 'orderId' => '1']);
        $this->consumeAsync(1);
        $this->orders->failing = false;
        $this->orderService->sendCommandWithRouting('order.place', 'eggs', metadata: ['tenant' => 'tenant_a', 'orderId' => '1']);
        $this->orderService->sendCommandWithRouting('order.place', 'bread', metadata: ['tenant' => 'tenant_b', 'orderId' => '1']);
        $this->consumeAsync(2);
        $heldInTenantA = $this->requestSnapshot('tenant_a')['deadLetters']['heldPartitions'];

        self::assertSame([['bread', 'tenant_b']], $this->orders->replayed);
        self::assertSame([1, 2], [$heldInTenantA['total'], $heldInTenantA['partitions'][0]['waitingMessages']]);
        self::assertSame(0, $this->requestSnapshot('tenant_b')['deadLetters']['heldPartitions']['total']);

        $this->ask('ecotone.pulse.dead_letter.replay', json_encode(['messageIds' => [$heldInTenantA['partitions'][0]['oldestMessageId']]]), 'tenant_a');
        $this->consumeAsync(2);

        self::assertSame([['bread', 'tenant_b'], ['milk', 'tenant_a'], ['eggs', 'tenant_a']], $this->orders->replayed);
        self::assertSame(0, $this->requestSnapshot('tenant_a')['deadLetters']['heldPartitions']['total']);
    }

    public function test_deleting_dead_letters_deletes_them_from_the_tenant_that_was_asked(): void
    {
        $this->bootstrap();
        $this->failOrder('milk', 'tenant_a');
        $this->failOrder('bread', 'tenant_b');
        $messageId = $this->requestSnapshot('tenant_b')['deadLetters']['recent'][0]['messageId'];

        $byIds = $this->ask('ecotone.pulse.dead_letter.delete', json_encode(['messageIds' => [$messageId]]), 'tenant_b');
        $byFilter = $this->ask('ecotone.pulse.dead_letter.delete', json_encode(['filter' => ['messageName' => 'order.place']]), 'tenant_a');

        self::assertSame(0, $byIds['deadLetters']['total']);
        self::assertSame(0, $byFilter['deadLetters']['total']);
        self::assertSame([], $this->orders->replayed);
    }

    public function test_replaying_and_deleting_by_failure_id_acts_on_the_requested_tenant_only_when_two_tenants_hold_the_same_failure(): void
    {
        $this->bootstrap();
        $this->failOrder('milk', 'tenant_a');
        $this->failOrder('milk', 'tenant_b');
        $failureId = $this->requestSnapshot('tenant_a')['deadLetters']['groups'][0]['failureId'];
        self::assertSame($failureId, $this->requestSnapshot('tenant_b')['deadLetters']['groups'][0]['failureId']);

        $this->orders->failing = false;
        $afterReplay = $this->ask('ecotone.pulse.dead_letter.replay', json_encode(['filter' => ['failureId' => $failureId], 'targetChannel' => 'async']), 'tenant_a');
        $this->consumeAsync(1);
        $afterDelete = $this->ask('ecotone.pulse.dead_letter.delete', json_encode(['filter' => ['failureId' => $failureId]]), 'tenant_b');

        self::assertSame([['milk', 'tenant_a']], $this->orders->replayed);
        self::assertSame(1, $afterReplay['deadLetterAction']['affected']);
        self::assertSame(0, $afterReplay['deadLetters']['total']);
        self::assertSame(1, $afterDelete['deadLetterAction']['affected']);
        self::assertSame(0, $afterDelete['deadLetters']['total']);
    }

    public function test_dbal_channels_on_the_tenant_connection_are_measured_per_tenant_and_left_unmeasured_without_a_tenant(): void
    {
        $this->bootstrap();
        $this->orderService->sendCommandWithRouting('order.queue', 'milk', metadata: ['tenant' => 'tenant_a']);
        $this->orderService->sendCommandWithRouting('order.queue', 'bread', metadata: ['tenant' => 'tenant_a']);

        $withoutTenant = $this->channelsByName($this->requestSnapshot());
        $ofTenantA = $this->channelsByName($this->requestSnapshot('tenant_a'));
        $ofTenantB = $this->channelsByName($this->requestSnapshot('tenant_b'));

        self::assertNull($withoutTenant['tenant_queue']['ready']);
        self::assertNull($withoutTenant['tenant_queue']['probeError']);
        self::assertArrayHasKey('async', $withoutTenant);
        self::assertSame(2, $ofTenantA['tenant_queue']['ready']);
        self::assertSame(0, $ofTenantB['tenant_queue']['ready']);
        self::assertSame(['tenant_queue'], array_keys($ofTenantA));
    }

    public function test_listing_traces_lists_the_traces_of_the_tenant_that_was_asked(): void
    {
        $this->bootstrap();
        $this->orderService->sendCommandWithRouting('ticket.create', 'first', metadata: ['tenant' => 'tenant_a', MessageHeaders::TRACEPARENT => (new SpanContext(self::TRACE_OF_TENANT_A, self::CALLER_SPAN))->toTraceparent()]);
        $this->orderService->sendCommandWithRouting('ticket.create', 'second', metadata: ['tenant' => 'tenant_b', MessageHeaders::TRACEPARENT => (new SpanContext(self::TRACE_OF_TENANT_B, self::CALLER_SPAN))->toTraceparent()]);

        $ofTenantA = $this->ask('ecotone.pulse.traces.list', json_encode(['flowType' => 'ticket.create']), 'tenant_a');
        $ofTenantB = $this->ask('ecotone.pulse.traces.list', json_encode(['flowType' => 'ticket.create']), 'tenant_b');

        self::assertSame([self::TRACE_OF_TENANT_A], array_column($ofTenantA['traces'], 'traceId'));
        self::assertSame('tenant_a', $ofTenantA['tenant']);
        self::assertSame([self::TRACE_OF_TENANT_B], array_column($ofTenantB['traces'], 'traceId'));
    }

    public function test_pulse_shows_a_tenant_the_same_flow_types_traces_and_failed_steps_at_both_tracing_levels(): void
    {
        $shown = [];
        foreach ([TracingLevel::Application, TracingLevel::Framework] as $level) {
            $this->bootstrap(tracing: TracingConfiguration::createWithDefaults()->withLevel($level));
            $this->orderService->sendCommandWithRouting('ticket.create', 'first', metadata: ['tenant' => 'tenant_a', MessageHeaders::TRACEPARENT => (new SpanContext(self::TRACE_OF_TENANT_A, self::CALLER_SPAN))->toTraceparent()]);
            $this->failOrder('milk', 'tenant_a');
            $flowTypes = $this->requestSnapshot('tenant_a')['tracing']['flowTypes'];
            $traces = [];
            foreach (array_column($flowTypes, 'flowType') as $flowType) {
                foreach ($this->ask('ecotone.pulse.traces.list', json_encode(['flowType' => $flowType]), 'tenant_a')['traces'] as $trace) {
                    $spans = $this->ask('ecotone.pulse.traces.trace', json_encode(['traceId' => $trace['traceId']]), 'tenant_a')['spans'];
                    $nameOf = array_column($spans, 'name', 'spanId');
                    $traces[] = [$flowType, $trace['status'], array_map(fn (array $span): array => [$span['name'], $span['kind'], $span['status'], $nameOf[$span['parentSpanId'] ?? ''] ?? (($span['parentSpanId'] ?? null) === null ? null : 'outside the trace')], $spans)];
                }
            }
            $shown[$level->name] = ['flowTypes' => $flowTypes, 'traces' => $traces];
            $this->orderService->runConsoleCommand('ecotone:migration:database:delete', ['force' => true]);
        }

        self::assertNotSame([], $shown['Application']['traces']);
        self::assertSame($shown['Application'], $shown['Framework']);
    }

    public function test_asking_for_a_trace_finds_it_only_in_the_tenant_it_ran_for(): void
    {
        $this->bootstrap();
        $this->orderService->sendCommandWithRouting('ticket.create', 'first', metadata: ['tenant' => 'tenant_a', MessageHeaders::TRACEPARENT => (new SpanContext(self::TRACE_OF_TENANT_A, self::CALLER_SPAN))->toTraceparent()]);

        $inTenantA = $this->ask('ecotone.pulse.traces.trace', json_encode(['traceId' => self::TRACE_OF_TENANT_A]), 'tenant_a');
        $inTenantB = $this->ask('ecotone.pulse.traces.trace', json_encode(['traceId' => self::TRACE_OF_TENANT_A]), 'tenant_b');

        self::assertGreaterThan(0, $inTenantA['totalSpans']);
        self::assertSame('tenant_a', $inTenantA['tenant']);
        self::assertSame(0, $inTenantB['totalSpans']);
        self::assertSame('tenant_b', $inTenantB['tenant']);
    }

    public function test_the_delayed_messages_of_a_channel_on_the_tenant_connection_are_listed_for_the_tenant_that_was_asked(): void
    {
        $this->bootstrap();
        $this->orderService->sendCommandWithRouting('order.queue', 'milk', metadata: ['tenant' => 'tenant_a', MessageHeaders::DELIVERY_DELAY => 60_000]);

        $inTenantA = $this->ask('ecotone.pulse.channels.delayed', json_encode(['channel' => 'tenant_queue']), 'tenant_a');
        $inTenantB = $this->ask('ecotone.pulse.channels.delayed', json_encode(['channel' => 'tenant_queue']), 'tenant_b');

        self::assertSame('tenant_a', $inTenantA['tenant']);
        self::assertSame(['milk'], array_column($inTenantA['messages'], 'payload'));
        self::assertSame('tenant_b', $inTenantB['tenant']);
        self::assertSame([], $inTenantB['messages']);
    }

    public function test_the_delayed_messages_of_a_channel_on_the_tenant_connection_are_refused_without_a_tenant(): void
    {
        $this->bootstrap();

        $reply = $this->ask('ecotone.pulse.channels.delayed', json_encode(['channel' => 'tenant_queue']));

        self::assertStringContainsString('Lack of context about tenant', $reply['message']);
    }

    public function test_a_rebuild_of_one_tenant_records_its_tracking_and_replays_in_that_tenant_only(): void
    {
        $this->bootstrap();
        $this->initializeProjectionIn('tenant_a', 'tenant_orders');

        $reply = $this->ask('ecotone.pulse.projections.rebuild', json_encode(['projection' => 'tenant_orders']), 'tenant_a', [MessageHeaders::TRACING_ID => self::TRACE_OF_TENANT_A]);

        self::assertSame('tenant_orders', $reply['rebuildAction']['projection']);
        $inTenantA = $this->ask('ecotone.pulse.trackings.list', json_encode(['since' => '2026-10-01T00:00:00+00:00']), 'tenant_a');
        $inTenantB = $this->ask('ecotone.pulse.trackings.list', json_encode(['since' => '2026-10-01T00:00:00+00:00']), 'tenant_b');
        self::assertSame([self::TRACE_OF_TENANT_A], array_column($inTenantA['trackings'], 'tracingId'));
        self::assertSame(['tenant_a'], array_column($inTenantA['trackings'], 'tenant'));
        self::assertSame([], $inTenantB['trackings']);
        self::assertSame(['1'], $this->projection->replayedFor);
    }

    public function test_a_backfill_of_one_tenant_is_tracked_in_that_tenant_only(): void
    {
        $this->bootstrap();
        $this->initializeProjectionIn('tenant_b', 'tenant_kickoff_orders');

        $reply = $this->ask('ecotone.pulse.projections.backfill', json_encode(['projection' => 'tenant_kickoff_orders']), 'tenant_b', [MessageHeaders::TRACING_ID => self::TRACE_OF_TENANT_B]);

        self::assertSame('tenant_kickoff_orders', $reply['backfillAction']['projection']);
        $inTenantA = $this->ask('ecotone.pulse.trackings.list', json_encode(['since' => '2026-10-01T00:00:00+00:00']), 'tenant_a');
        $inTenantB = $this->ask('ecotone.pulse.trackings.list', json_encode(['since' => '2026-10-01T00:00:00+00:00']), 'tenant_b');
        self::assertSame([['projection-backfill', 'tenant_b', 'done']], array_map(fn (array $tracking): array => [$tracking['type'], $tracking['tenant'], $tracking['state']], $inTenantB['trackings']));
        self::assertSame([], $inTenantA['trackings']);
    }

    public function test_backfilling_without_a_tenant_is_refused(): void
    {
        $this->bootstrap();

        foreach (['backfill'] as $operation) {
            $reply = $this->ask("ecotone.pulse.projections.{$operation}", json_encode(['projection' => 'tenant_kickoff_orders']), null, [MessageHeaders::TRACING_ID => self::TRACE_OF_TENANT_A]);

            self::assertStringContainsString('Lack of context about tenant', $reply['message']);
        }
    }

    public function test_a_rebuild_request_without_a_tenant_is_refused_and_records_nothing(): void
    {
        $this->bootstrap();

        $reply = $this->ask('ecotone.pulse.projections.rebuild', json_encode(['projection' => 'tenant_orders']), null, [MessageHeaders::TRACING_ID => self::TRACE_OF_TENANT_A]);

        self::assertStringContainsString('Lack of context about tenant', $reply['message']);
        self::assertSame([], $this->projection->replayedFor);
    }

    public function test_a_tenant_the_service_does_not_advertise_is_refused_instead_of_answered_from_the_default_connection(): void
    {
        $this->bootstrap(withDefaultConnection: true);

        $reply = $this->requestSnapshot('tenant_c');

        self::assertSame('Service order_service was asked by Pulse for tenant `tenant_c`, but it advertises only tenant_a, tenant_b, so the answer would come from the default connection and be shown as that tenant. Ask for one of the advertised tenants, or add `tenant_c` to the tenant mapping of MultiTenantConfiguration.', $reply['message']);
        self::assertSame('tenant_c', $reply['tenant']);
        self::assertSame('ecotone.pulse.snapshot', $reply['requestKind']);
        self::assertSame(0, $this->requestSnapshot('tenant_a')['deadLetters']['total']);
        self::assertSame(0, $this->requestSnapshot('tenant_b')['deadLetters']['total']);
    }

    public function test_a_dbal_pulse_channel_on_the_multi_tenant_connection_is_refused_at_bootstrap(): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage("Pulse request channel 'order_service' is a DBAL channel on connection reference `" . DbalConnectionReference::DEFAULT . "`, which is the multi-tenant connection, so a Pulse request sent without a tenant could not be read from it. Keep the Pulse channels on a dedicated non-tenant connection: DbalBackedMessageChannelBuilder::create('order_service', 'pulse_connection') with a DbalConnectionFactory registered under that reference, or use a broker transport (AMQP, Redis, SQS or Kafka) for it.");

        $this->bootstrap(pulseChannelsConnection: DbalConnectionReference::DEFAULT);
    }

    public function test_a_dbal_pulse_channel_on_a_dedicated_non_tenant_connection_works_next_to_a_multi_tenant_default(): void
    {
        $this->bootstrap(pulseChannelsConnection: 'pulse_connection');

        self::assertSame('tenant', $this->requestSnapshot()['tenancy']['header']);
    }

    public static function interceptorPaths(): iterable
    {
        yield 'transaction' => [DbalConfiguration::createWithDefaults()->withDeadLetter(true)->withDeduplication(false)->withClearAndFlushObjectManagerOnAsynchronousEndpoints(false)->withClearAndFlushObjectManagerOnCommandBus(false)];
        yield 'deduplication' => [DbalConfiguration::createWithDefaults()->withDeadLetter(true)->withTransactionOnCommandBus(false)->withTransactionOnAsynchronousEndpoints(false)->withClearAndFlushObjectManagerOnAsynchronousEndpoints(false)->withClearAndFlushObjectManagerOnCommandBus(false)];
        yield 'object manager' => [DbalConfiguration::createWithDefaults()->withDeadLetter(true)->withDeduplication(false)->withTransactionOnCommandBus(false)->withTransactionOnAsynchronousEndpoints(false)->withClearAndFlushObjectManagerOnAsynchronousEndpoints(true)->withClearAndFlushObjectManagerOnCommandBus(false)];
    }

    #[DataProvider('interceptorPaths')]
    public function test_a_snapshot_without_a_tenant_is_answered_on_every_interceptor_path_while_an_application_message_without_a_tenant_still_fails(DbalConfiguration $dbalConfiguration): void
    {
        $this->bootstrap(dbalConfiguration: $dbalConfiguration, flowTracking: false);

        $answered = $this->requestSnapshot();

        self::assertSame('tenant', $answered['tenancy']['header']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Lack of context about tenant in Message Headers. Please add `tenant` header metadata to your message.');
        $this->orderService->sendCommandWithRouting('order.untenanted', 'milk');
        $this->orderService->run('async', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1, stopOnError: true));
    }

    private function failOrder(string $order, string $tenant): void
    {
        $this->orderService->sendCommandWithRouting('order.place', $order, metadata: ['tenant' => $tenant]);
        $this->orderService->run('async', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1, stopOnError: false));
    }

    /**
     * @param array<string, mixed> $snapshot
     * @return array<string, array<string, mixed>>
     */
    public function test_the_tables_are_reported_for_the_tenant_that_was_asked_and_left_out_without_a_tenant(): void
    {
        $unpreparedTenantB = DbalConnection::fromDsn('sqlite:///' . self::unpreparedDatabaseFile());
        $this->bootstrap(unpreparedTenantB: $unpreparedTenantB);

        $withoutTenant = $this->requestSnapshot();
        $ofTenantA = $this->requestSnapshot('tenant_a');
        $ofTenantB = $this->requestSnapshot('tenant_b');

        self::assertArrayNotHasKey('tenantTables', $withoutTenant['setup']);
        self::assertSame([], array_filter($ofTenantA['setup']['tenantTables'], static fn (array $table): bool => $table['initialized'] !== true));
        self::assertNotSame([], $ofTenantB['setup']['tenantTables']);
        self::assertSame(['dbal'], array_values(array_unique(array_column($ofTenantB['setup']['tenantTables'], 'package'))));
        self::assertSame([], array_filter($ofTenantB['setup']['tenantTables'], static fn (array $table): bool => $table['initialized'] !== false));
        self::assertArrayNotHasKey('sectionErrors', $ofTenantA);
        self::assertArrayHasKey('deadLetters', $ofTenantB['sectionErrors']);
        self::assertSame('order_service', $ofTenantB['serviceName']);
        @unlink(self::unpreparedDatabaseFile());
    }

    public function test_a_tenant_connection_ecotone_keeps_no_tables_on_is_not_a_setup_warning(): void
    {
        $this->bootstrap(dbalConfiguration: DbalConfiguration::createWithDefaults(), flowTracking: false, applicationHandlers: false, multiTenantReferenceName: 'unused_tenant_router');

        $ofTenantB = $this->requestSnapshot('tenant_b');

        self::assertArrayNotHasKey('sectionErrors', $ofTenantB);
        self::assertSame([], $ofTenantB['setup']['tenantTables']);
    }

    public function test_a_slow_schema_read_on_a_tenant_connection_does_not_delay_the_snapshot_of_that_tenant_past_the_budget(): void
    {
        $platform = $this->getConnection()->getDatabasePlatform();
        if (! $platform instanceof PostgreSQLPlatform && ! $platform instanceof AbstractMySQLPlatform) {
            self::markTestSkipped('A schema read can only stall on a database server; SQLite reads a local file, so the setup budget is left unproved on SQLite.');
        }
        SlowTenantSchemaReadConnection::$secondsPerSchemaRead = 0.0;
        $slowTenantB = new DbalConnectionFactory(['dsn' => getenv('DATABASE_DSN') ?: 'pgsql://ecotone:secret@localhost:5432/ecotone', 'connection' => ['wrapperClass' => SlowTenantSchemaReadConnection::class]]);
        $this->bootstrap(unpreparedTenantB: $slowTenantB);
        SlowTenantSchemaReadConnection::$secondsPerSchemaRead = 1.5;

        $startedAt = hrtime(true);
        $ofTenantB = $this->requestSnapshot('tenant_b');
        $tookMilliseconds = (hrtime(true) - $startedAt) / 1_000_000;
        SlowTenantSchemaReadConnection::$secondsPerSchemaRead = 0.0;
        $ofTenantA = $this->requestSnapshot('tenant_a');

        self::assertLessThan(4000, $tookMilliseconds);
        self::assertSame('order_service', $ofTenantB['serviceName']);
        self::assertContains(null, array_column($ofTenantB['setup']['tenantTables'], 'initialized'));
        self::assertSame(['not checked within the budget'], array_values(array_unique(array_filter(array_column($ofTenantB['setup']['tenantTables'], 'error')))));
        self::assertSame([], array_filter($ofTenantA['setup']['tenantTables'], static fn (array $table): bool => $table['initialized'] !== true));
    }

    private static function unpreparedDatabaseFile(): string
    {
        return sys_get_temp_dir() . '/ecotone_pulse_unprepared_tenant_b.db';
    }

    private function channelsByName(array $snapshot): array
    {
        return array_column($snapshot['channels'], null, 'name');
    }

    private function consumeAsync(int $messages): void
    {
        $this->orderService->run('async', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: $messages, stopOnError: false));
    }

    private function requestSnapshot(?string $tenant = null): array
    {
        return $this->ask('ecotone.pulse.snapshot', '{}', $tenant);
    }

    public static function pulseRequests(): iterable
    {
        yield 'answered' => ['ecotone.pulse.snapshot', '{}'];
        yield 'failed' => ['ecotone.pulse.dead_letter.replay', '{'];
    }

    #[DataProvider('pulseRequests')]
    public function test_an_answer_leaves_with_the_target_tenant_of_the_request_and_without_the_tenant_of_the_service(string $routingKey, string $payload): void
    {
        $this->bootstrap();

        $this->pulseService->getDistributedBus()->sendMessage(targetServiceName: 'order_service', routingKey: $routingKey, payload: $payload, sourceMediaType: MediaType::APPLICATION_JSON, metadata: ['ecotone_pulse_query_id' => 'query-1'], replyRoutingKey: 'ecotone.pulse.reply_received', targetTenant: 'tenant_b');
        $this->orderService->run('order_service', ExecutionPollingMetadata::createWithTestingSetup(stopOnError: false));
        $this->pulseService->run('ecotone_pulse', ExecutionPollingMetadata::createWithTestingSetup());

        self::assertSame('tenant_b', json_decode($this->pulse->replies['query-1'], true, flags: JSON_THROW_ON_ERROR)['tenant']);
        self::assertSame('tenant_b', $this->pulse->headers['query-1'][DistributedBusHeader::DISTRIBUTED_TARGET_TENANT]);
        self::assertArrayNotHasKey('tenant', $this->pulse->headers['query-1']);
    }

    private function initializeProjectionIn(string $tenant, string $projection): void
    {
        $this->orderService->sendCommandWithRouting('projection.initialize', $projection, metadata: ['tenant' => $tenant]);
    }

    private function ask(string $routingKey, string $payload, ?string $tenant = null, array $metadata = []): array
    {
        $queryId = 'query-' . (count($this->pulse->replies) + 1);
        $this->pulseService->getDistributedBus()->sendMessage('order_service', $routingKey, $payload, MediaType::APPLICATION_JSON, metadata: ['ecotone_pulse_query_id' => $queryId, ...($tenant === null ? [] : ['tenant' => $tenant]), ...$metadata], replyRoutingKey: 'ecotone.pulse.reply_received');
        $this->orderService->run('order_service', ExecutionPollingMetadata::createWithTestingSetup());
        $this->pulseService->run('ecotone_pulse', ExecutionPollingMetadata::createWithTestingSetup());
        self::assertArrayHasKey($queryId, $this->pulse->replies);

        return json_decode($this->pulse->replies[$queryId], true, flags: JSON_THROW_ON_ERROR);
    }

    private function bootstrap(?string $pulseChannelsConnection = null, bool $withDefaultConnection = false, ?DbalConfiguration $dbalConfiguration = null, bool $flowTracking = true, ?ConnectionFactory $unpreparedTenantB = null, bool $applicationHandlers = true, string $multiTenantReferenceName = DbalConnectionReference::DEFAULT, ?TracingConfiguration $tracing = null): void
    {
        $this->orders = new class () {
            public array $replayed = [];
            public bool $failing = true;

            #[PartitionDeadLetter(partitionHeaderName: 'orderId')]
            #[Asynchronous('async')]
            #[CommandHandler('order.place', endpointId: 'order.placing')]
            public function place(string $order, #[Header('tenant')] string $tenant): void
            {
                if ($this->failing) {
                    throw new RuntimeException("Order {$order} could not be placed");
                }

                $this->replayed[] = [$order, $tenant];
            }

            #[Asynchronous('tenant_queue')]
            #[CommandHandler('order.queue', endpointId: 'order.queueing')]
            public function queue(string $order): void
            {
            }

            #[Asynchronous('async')]
            #[CommandHandler('order.untenanted', endpointId: 'order.untenanting')]
            public function untenanted(string $order): void
            {
            }

            #[CommandHandler('projection.initialize', endpointId: 'projection.initializing')]
            public function initializeProjection(string $projection, ProjectionOperations $operations): void
            {
                $operations->initialize($projection);
            }

            #[CommandHandler('ticket.create', endpointId: 'ticket.creating')]
            public function create(string $subject): void
            {
            }
        };
        $this->projection = new #[Projection('tenant_orders'), FromStream('orders_stream')] class () {
            public array $replayedFor = [];

            #[EventHandler('order.placed')]
            public function whenPlaced(array $event): void
            {
                $this->replayedFor[] = $event['orderId'];
            }
        };
        $this->kickoffProjection = new #[Projection('tenant_kickoff_orders'), FromStream('orders_stream'), ProjectionDeployment(manualKickOff: true)] class () {
            #[EventHandler('order.placed')]
            public function whenPlaced(array $event): void
            {
            }
        };
        $this->pulse = new class () {
            public array $replies = [];
            public array $headers = [];

            #[InternalHandler('ecotone.pulse.reply_received')]
            public function received(string $reply, #[Header('ecotone_pulse_query_id')] string $queryId, #[Headers] array $headers): void
            {
                $this->headers[$queryId] = $headers;
                $this->replies[$queryId] = $reply;
            }
        };
        $pulseChannels = $pulseChannelsConnection === null
            ? [SimpleMessageChannelBuilder::createQueueChannel('order_service'), SimpleMessageChannelBuilder::createQueueChannel('ecotone_pulse')]
            : [DbalBackedMessageChannelBuilder::create('order_service', $pulseChannelsConnection), DbalBackedMessageChannelBuilder::create('ecotone_pulse', $pulseChannelsConnection)];
        $connections = ['tenant_a_connection' => $this->connectionForTenantA(), 'tenant_b_connection' => $this->connectionForTenantB(), 'pulse_connection' => $this->connectionForTenantA(), DbalConnectionReference::DEFAULT => $this->connectionForTenantA()];
        $bootstrapOrderService = fn (array $connections): FlowTestSupport => $this->bootstrapFlowTesting(
            classesToResolve: $applicationHandlers ? [$this->orders::class, $this->projection::class, $this->kickoffProjection::class] : [],
            containerOrAvailableServices: $applicationHandlers ? [$this->orders, $this->projection, $this->kickoffProjection, ...$connections] : $connections,
            extensionObjects: [
                ...$pulseChannels,
                SimpleMessageChannelBuilder::createQueueChannel('async'),
                ...($applicationHandlers ? [DbalBackedMessageChannelBuilder::create('tenant_queue')] : []),
                $withDefaultConnection
                    ? MultiTenantConfiguration::createWithDefaultConnection('tenant', ['tenant_a' => 'tenant_a_connection', 'tenant_b' => 'tenant_b_connection'], 'tenant_a_connection', $multiTenantReferenceName)
                    : MultiTenantConfiguration::create('tenant', ['tenant_a' => 'tenant_a_connection', 'tenant_b' => 'tenant_b_connection'], $multiTenantReferenceName),
                $dbalConfiguration ?? DbalConfiguration::createWithDefaults()->withDeadLetter(true),
                ...($flowTracking ? [FlowTrackingConfiguration::createWithDefaults()] : []),
                ServiceConfiguration::createWithDefaults()->withServiceName('order_service')->withDefaultErrorChannel('dbal_dead_letter'),
                PulseConfiguration::createWithDefaults('ecotone_pulse'),
                ...($tracing === null ? [] : [$tracing]),
            ],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
            testConfiguration: TestConfiguration::createWithDefaults()->withTimeAt(new DateTimeImmutable('2026-10-20 12:00:00', new DateTimeZone('UTC')))->withDatabaseTablesSetUpOnBootstrap(false)->withDefaultInstantRetries(false),
        );
        $this->orderService = $bootstrapOrderService($connections);
        if ($applicationHandlers) {
            $this->orderService->withEventStream('orders_stream', [Event::createWithType('order.placed', ['orderId' => '1'])]);
        }
        $this->orderService->runConsoleCommand('ecotone:migration:database:delete', ['force' => true]);
        $this->orderService->runConsoleCommand('ecotone:migration:database:setup', ['initialize' => true]);
        if ($unpreparedTenantB !== null) {
            $this->orderService = $bootstrapOrderService([...$connections, 'tenant_b_connection' => $unpreparedTenantB]);
        }
        $this->pulseService = $this->bootstrapFlowTesting(
            classesToResolve: [$this->pulse::class],
            containerOrAvailableServices: [$this->pulse, ...$connections],
            extensionObjects: [
                ...$pulseChannels,
                DistributedServiceMap::initialize()->withCommandMapping(targetServiceName: 'order_service', channelName: 'order_service'),
                ServiceConfiguration::createWithDefaults()->withServiceName('ecotone_pulse'),
            ],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
            testConfiguration: TestConfiguration::createWithDefaults()->withDefaultInstantRetries(false),
        );
    }
}

final class SlowTenantSchemaReadConnection extends Connection
{
    public static float $secondsPerSchemaRead = 0.0;

    public function executeQuery(string $sql, array $params = [], array $types = [], ?QueryCacheProfile $qcp = null): Result
    {
        if (self::$secondsPerSchemaRead > 0.0 && stripos($sql, 'table_name') !== false) {
            parent::executeQuery($this->getDatabasePlatform() instanceof PostgreSQLPlatform ? sprintf('SELECT pg_sleep(%s)', self::$secondsPerSchemaRead) : sprintf('SELECT SLEEP(%s)', self::$secondsPerSchemaRead))->free();
        }

        return parent::executeQuery($sql, $params, $types, $qcp);
    }
}
