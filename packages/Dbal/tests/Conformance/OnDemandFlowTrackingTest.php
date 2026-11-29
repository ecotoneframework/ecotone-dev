<?php

declare(strict_types=1);

namespace Test\Ecotone\Dbal\Conformance;

use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Distributed;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\Headers;
use Ecotone\Api\Attribute\InternalHandler;
use Ecotone\Api\Attribute\MessageGateway;
use Ecotone\Api\Attribute\OrchestratorGateway;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\Dbal\Tracing\FlowStepCompleted;
use Ecotone\Api\Dbal\Tracing\FlowTrackingConfiguration;
use Ecotone\Api\Dbal\Tracing\OnFlowStepCompleted;
use Ecotone\Api\Dbal\Tracing\TracingGateway;
use Ecotone\Api\ExtensionObject\DistributedServiceMap;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\ExtensionObject\TestConfiguration;
use Ecotone\Api\Gateway\EventBus;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Api\Tracing\SpanContext;
use Ecotone\Test\LicenceTesting;
use PHPUnit\Framework\Attributes\DataProvider;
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
final class OnDemandFlowTrackingTest extends DbalMessagingTestCase
{
    public static function implementations(): iterable
    {
        yield 'in-memory' => ['in-memory'];
        yield 'dbal' => ['dbal'];
    }

    #[DataProvider('implementations')]
    public function test_by_default_a_command_sent_without_a_trace_header_is_not_traced(string $implementation): void
    {
        [$ecotone, $steps] = $this->bootstrap($implementation, FlowTrackingConfiguration::createWithDefaults());

        $ecotone->sendCommandWithRouting('user.register', '1');
        $ecotone->run('async_channel', ExecutionPollingMetadata::createWithTestingSetup());

        self::assertSame([], $steps->names);
    }

    #[DataProvider('implementations')]
    public function test_by_default_an_event_published_without_a_trace_header_is_not_traced(string $implementation): void
    {
        [$ecotone, $steps] = $this->bootstrap($implementation, FlowTrackingConfiguration::createWithDefaults());

        $ecotone->publishEventWithRouting('user.registered', '1');
        $ecotone->run('async_channel', ExecutionPollingMetadata::createWithTestingSetup());

        self::assertSame([], $steps->names);
    }

    #[DataProvider('implementations')]
    public function test_by_default_a_query_sent_without_a_trace_header_is_not_traced(string $implementation): void
    {
        [$ecotone, $steps] = $this->bootstrap($implementation, FlowTrackingConfiguration::createWithDefaults());

        $ecotone->sendQueryWithRouting('user.find', '1');

        self::assertSame([], $steps->names);
    }

    #[DataProvider('implementations')]
    public function test_by_default_a_gateway_call_without_a_trace_header_is_not_traced(string $implementation): void
    {
        [$ecotone, $steps] = $this->bootstrap($implementation, FlowTrackingConfiguration::createWithDefaults());

        $ecotone->getGateway(OnDemandNotificationGateway::class)->send('hello', []);

        self::assertSame([], $steps->names);
    }

    #[DataProvider('implementations')]
    public function test_by_default_a_command_carrying_a_traceparent_is_traced_through_its_asynchronous_hop(string $implementation): void
    {
        [$ecotone, $steps] = $this->bootstrap($implementation, FlowTrackingConfiguration::createWithDefaults());
        $trace = SpanContext::newTrace();

        $ecotone->sendCommandWithRouting('user.register', '1', metadata: [MessageHeaders::TRACEPARENT => $trace->toTraceparent()]);
        self::assertFalse($this->tracingGateway($ecotone)->isCompletedFor($trace->traceId, 'user.notifier'));
        $ecotone->run('async_channel', ExecutionPollingMetadata::createWithTestingSetup());

        self::assertTrue($this->tracingGateway($ecotone)->isCompletedFor($trace->traceId, 'user.notifier'));
        self::assertContains('receive async_channel', $steps->names);
    }

    #[DataProvider('implementations')]
    public function test_by_default_a_command_carrying_a_tracing_id_is_traced_through_its_asynchronous_hop(string $implementation): void
    {
        [$ecotone, $steps] = $this->bootstrap($implementation, FlowTrackingConfiguration::createWithDefaults());
        $tracingId = '4bf92f3577b34da6a3ce929d0e0e4736';

        $ecotone->sendCommandWithRouting('user.register', '1', metadata: [MessageHeaders::TRACING_ID => $tracingId]);
        self::assertFalse($this->tracingGateway($ecotone)->isCompletedFor($tracingId, 'user.notifier'));
        $ecotone->run('async_channel', ExecutionPollingMetadata::createWithTestingSetup());

        self::assertTrue($this->tracingGateway($ecotone)->isCompletedFor($tracingId, 'user.notifier'));
        self::assertContains('receive async_channel', $steps->names);
    }

    #[DataProvider('implementations')]
    public function test_by_default_an_event_carrying_a_traceparent_is_traced(string $implementation): void
    {
        [$ecotone, $steps] = $this->bootstrap($implementation, FlowTrackingConfiguration::createWithDefaults());
        $trace = SpanContext::newTrace();

        $ecotone->publishEventWithRouting('user.registered', '1', metadata: [MessageHeaders::TRACEPARENT => $trace->toTraceparent()]);
        $ecotone->run('async_channel', ExecutionPollingMetadata::createWithTestingSetup());

        self::assertTrue($this->tracingGateway($ecotone)->isCompletedFor($trace->traceId, 'user.notifier'));
    }

    #[DataProvider('implementations')]
    public function test_by_default_a_query_carrying_a_traceparent_is_traced(string $implementation): void
    {
        [$ecotone, $steps] = $this->bootstrap($implementation, FlowTrackingConfiguration::createWithDefaults());
        $trace = SpanContext::newTrace();

        $ecotone->sendQueryWithRouting('user.find', '1', metadata: [MessageHeaders::TRACEPARENT => $trace->toTraceparent()]);

        self::assertTrue($this->tracingGateway($ecotone)->isCompletedFor($trace->traceId, 'user.finder'));
    }

    #[DataProvider('implementations')]
    public function test_by_default_a_gateway_call_carrying_a_traceparent_is_traced(string $implementation): void
    {
        [$ecotone, $steps] = $this->bootstrap($implementation, FlowTrackingConfiguration::createWithDefaults());
        $trace = SpanContext::newTrace();

        $ecotone->getGateway(OnDemandNotificationGateway::class)->send('hello', [MessageHeaders::TRACEPARENT => $trace->toTraceparent()]);

        self::assertTrue($this->tracingGateway($ecotone)->isCompletedFor($trace->traceId, 'notification.sender'));
    }

    #[DataProvider('implementations')]
    public function test_with_every_flow_tracked_a_command_sent_without_a_trace_header_is_traced(string $implementation): void
    {
        [$ecotone, $steps] = $this->bootstrap($implementation, FlowTrackingConfiguration::createWithDefaults()->withEveryFlowTracked(true));

        $ecotone->sendCommandWithRouting('user.register', '1');
        $ecotone->run('async_channel', ExecutionPollingMetadata::createWithTestingSetup());

        self::assertContains('receive async_channel', $steps->names);
    }

    #[DataProvider('implementations')]
    public function test_with_every_flow_tracked_a_query_sent_without_a_trace_header_is_traced(string $implementation): void
    {
        [$ecotone, $steps] = $this->bootstrap($implementation, FlowTrackingConfiguration::createWithDefaults()->withEveryFlowTracked(true));

        $ecotone->sendQueryWithRouting('user.find', '1');

        self::assertNotSame([], $steps->names);
    }

    #[DataProvider('implementations')]
    public function test_by_default_a_distributed_command_sent_without_a_trace_header_is_not_traced(string $implementation): void
    {
        [$ecotone, $steps] = $this->bootstrapDistributed($implementation, FlowTrackingConfiguration::createWithDefaults());

        $ecotone->getDistributedBus()->sendCommand(targetServiceName: 'ticket_service', routingKey: 'ticket.create', command: 'broken printer');
        $ecotone->run('distributed_channel', ExecutionPollingMetadata::createWithTestingSetup());

        self::assertSame([], $steps->names);
    }

    #[DataProvider('implementations')]
    public function test_by_default_a_distributed_command_carrying_a_traceparent_is_traced_in_the_target_service(string $implementation): void
    {
        [$ecotone] = $this->bootstrapDistributed($implementation, FlowTrackingConfiguration::createWithDefaults());
        $trace = SpanContext::newTrace();

        $ecotone->getDistributedBus()->sendCommand(targetServiceName: 'ticket_service', routingKey: 'ticket.create', command: 'broken printer', metadata: [MessageHeaders::TRACEPARENT => $trace->toTraceparent()]);
        $ecotone->run('distributed_channel', ExecutionPollingMetadata::createWithTestingSetup());

        self::assertTrue($this->tracingGateway($ecotone)->isCompletedFor($trace->traceId, 'ticket.creation'));
    }

    #[DataProvider('implementations')]
    public function test_by_default_an_orchestrator_gateway_call_is_not_traced(string $implementation): void
    {
        [$ecotone, $steps] = $this->bootstrapOrchestrator($implementation, FlowTrackingConfiguration::createWithDefaults());

        $ecotone->getGateway(OnDemandApprovalWorkflow::class)->start(['approval.validate'], 'request-1');

        self::assertSame([], $steps->names);
    }

    #[DataProvider('implementations')]
    public function test_with_every_flow_tracked_an_orchestrator_gateway_call_is_traced(string $implementation): void
    {
        [$ecotone, $steps] = $this->bootstrapOrchestrator($implementation, FlowTrackingConfiguration::createWithDefaults()->withEveryFlowTracked(true));

        $ecotone->getGateway(OnDemandApprovalWorkflow::class)->start(['approval.validate'], 'request-1');

        self::assertContains('send orchestrator', $steps->names);
    }

    #[DataProvider('implementations')]
    public function test_by_default_a_consumer_starts_a_flow_for_a_traceparent_that_arrives_from_outside_ecotone_tracing(string $implementation): void
    {
        $channel = SimpleMessageChannelBuilder::createQueueChannel('async_channel');
        $producer = EcotoneLite::bootstrapFlowTesting(containerOrAvailableServices: [$this->asynchronousOrders()], extensionObjects: [$channel]);
        [$consumer, $steps] = $this->bootstrapConsumer(implementation: $implementation, flowTracking: FlowTrackingConfiguration::createWithDefaults(), channel: $channel);
        $trace = SpanContext::newTrace();

        $producer->sendCommandWithRouting('order.place', '1', metadata: [MessageHeaders::TRACEPARENT => $trace->toTraceparent()]);
        $consumer->run('async_channel', ExecutionPollingMetadata::createWithTestingSetup());

        self::assertContains('receive async_channel', $steps->names);
        self::assertTrue($this->tracingGateway($consumer)->isCompletedFor($trace->traceId, 'order.placing'));
    }

    #[DataProvider('implementations')]
    public function test_by_default_a_consumer_does_not_start_a_flow_for_a_message_its_tracking_producer_was_not_asked_to_trace(string $implementation): void
    {
        $channel = SimpleMessageChannelBuilder::createQueueChannel('async_channel');
        [$producer] = $this->bootstrapConsumer(implementation: $implementation, flowTracking: FlowTrackingConfiguration::createWithDefaults(), channel: $channel);
        [$consumer, $steps] = $this->bootstrapConsumer(implementation: $implementation, flowTracking: FlowTrackingConfiguration::createWithDefaults(), channel: $channel);

        $producer->sendCommandWithRouting('order.place', '1');
        $consumer->run('async_channel', ExecutionPollingMetadata::createWithTestingSetup());

        self::assertSame([], $steps->names);
    }

    #[DataProvider('implementations')]
    public function test_with_every_flow_tracked_a_consumer_starts_a_flow_for_a_message_its_tracking_producer_was_not_asked_to_trace(string $implementation): void
    {
        $channel = SimpleMessageChannelBuilder::createQueueChannel('async_channel');
        [$producer] = $this->bootstrapConsumer(implementation: $implementation, flowTracking: FlowTrackingConfiguration::createWithDefaults(), channel: $channel);
        [$consumer, $steps] = $this->bootstrapConsumer(implementation: $implementation, flowTracking: FlowTrackingConfiguration::createWithDefaults()->withEveryFlowTracked(true), channel: $channel);

        $producer->sendCommandWithRouting('order.place', '1');
        $consumer->run('async_channel', ExecutionPollingMetadata::createWithTestingSetup());

        self::assertContains('receive async_channel', $steps->names);
    }

    #[DataProvider('implementations')]
    public function test_by_default_a_consumer_continues_the_flow_its_tracking_producer_was_asked_to_trace(string $implementation): void
    {
        $channel = SimpleMessageChannelBuilder::createQueueChannel('async_channel');
        [$producer] = $this->bootstrapConsumer(implementation: $implementation, flowTracking: FlowTrackingConfiguration::createWithDefaults(), channel: $channel);
        [$consumer, $steps] = $this->bootstrapConsumer(implementation: $implementation, flowTracking: FlowTrackingConfiguration::createWithDefaults(), channel: $channel);

        $producer->sendCommandWithRouting('order.place', '1', metadata: [MessageHeaders::TRACEPARENT => SpanContext::newTrace()->toTraceparent()]);
        $consumer->run('async_channel', ExecutionPollingMetadata::createWithTestingSetup());

        self::assertContains('receive async_channel', $steps->names);
    }

    /**
     * @return array{FlowTestSupport, object}
     */
    private function bootstrapDistributed(string $implementation, FlowTrackingConfiguration $flowTracking): array
    {
        $tickets = new class () {
            #[Distributed]
            #[CommandHandler('ticket.create', endpointId: 'ticket.creation')]
            public function create(string $description): void
            {
            }
        };

        return $this->bootstrapWith(implementation: $implementation, services: [$tickets], interfaces: [], extensionObjects: [
            $flowTracking,
            SimpleMessageChannelBuilder::createQueueChannel('distributed_channel'),
            DistributedServiceMap::initialize()->withCommandMapping(targetServiceName: 'ticket_service', channelName: 'distributed_channel'),
            ServiceConfiguration::createWithDefaults()->withServiceName('ticket_service'),
        ]);
    }

    /**
     * @return array{FlowTestSupport, object}
     */
    private function bootstrapOrchestrator(string $implementation, FlowTrackingConfiguration $flowTracking): array
    {
        $approvals = new class () {
            #[InternalHandler('approval.validate', endpointId: 'approval.validating')]
            public function validate(string $request): string
            {
                return $request;
            }
        };

        return $this->bootstrapWith(implementation: $implementation, services: [$approvals], interfaces: [OnDemandApprovalWorkflow::class], extensionObjects: [$flowTracking]);
    }

    /**
     * @return array{FlowTestSupport, object}
     */
    private function bootstrapConsumer(string $implementation, FlowTrackingConfiguration $flowTracking, SimpleMessageChannelBuilder $channel): array
    {
        return $this->bootstrapWith(implementation: $implementation, services: [$this->asynchronousOrders()], interfaces: [], extensionObjects: [$flowTracking, $channel]);
    }

    private function asynchronousOrders(): object
    {
        return new class () {
            #[Asynchronous('async_channel')]
            #[CommandHandler('order.place', endpointId: 'order.placing')]
            public function place(string $orderId): void
            {
            }
        };
    }

    /**
     * @param list<object> $services
     * @param list<class-string> $interfaces
     * @param list<object> $extensionObjects
     * @return array{FlowTestSupport, object}
     */
    private function bootstrapWith(string $implementation, array $services, array $interfaces, array $extensionObjects): array
    {
        $steps = $this->stepsRecorder();
        $services = [$steps, ...$services];
        $extensionObjects = array_map(static fn (object $extensionObject): object => $extensionObject instanceof FlowTrackingConfiguration ? $extensionObject->withInMemoryStorage($implementation === 'in-memory') : $extensionObject, $extensionObjects);

        $ecotone = $this->bootstrapFlowTesting(
            classesToResolve: [...array_map(static fn (object $service): string => $service::class, $services), ...$interfaces],
            containerOrAvailableServices: [...$services, DbalConnectionFactory::class => $this->getConnectionFactory()],
            extensionObjects: $extensionObjects,
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
            testConfiguration: TestConfiguration::createWithDefaults()->withDefaultInstantRetries(false),
        )->setupDatabaseTables();

        return [$ecotone, $steps];
    }

    private function stepsRecorder(): object
    {
        return new class () {
            /** @var list<string> */
            public array $names = [];

            #[OnFlowStepCompleted]
            public function whenStepCompleted(FlowStepCompleted $event): void
            {
                $this->names[] = $event->step->name;
            }
        };
    }

    /**
     * @return array{FlowTestSupport, object}
     */
    private function bootstrap(string $implementation, FlowTrackingConfiguration $flowTracking): array
    {
        $steps = new class () {
            /** @var list<string> */
            public array $names = [];

            #[OnFlowStepCompleted]
            public function whenStepCompleted(FlowStepCompleted $event): void
            {
                $this->names[] = $event->step->name;
            }
        };
        $users = new class () {
            #[CommandHandler('user.register', endpointId: 'user.registration')]
            public function register(string $userId, EventBus $eventBus): void
            {
                $eventBus->publishWithRouting('user.registered', $userId);
            }

            #[Asynchronous('async_channel')]
            #[EventHandler('user.registered', endpointId: 'user.notifier')]
            public function notify(string $userId): void
            {
            }

            #[QueryHandler('user.find', endpointId: 'user.finder')]
            public function find(string $userId): string
            {
                return $userId;
            }

            #[CommandHandler('notification.send', endpointId: 'notification.sender')]
            public function sendNotification(string $text): void
            {
            }
        };
        $services = [$steps, $users];

        $ecotone = $this->bootstrapFlowTesting(
            classesToResolve: [...array_map(fn (object $service): string => $service::class, $services), OnDemandNotificationGateway::class],
            containerOrAvailableServices: [...$services, DbalConnectionFactory::class => $this->getConnectionFactory()],
            extensionObjects: [$flowTracking->withInMemoryStorage($implementation === 'in-memory'), SimpleMessageChannelBuilder::createQueueChannel('async_channel')],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
            testConfiguration: TestConfiguration::createWithDefaults()->withDefaultInstantRetries(false),
        )->setupDatabaseTables();

        return [$ecotone, $steps];
    }

    private function tracingGateway(FlowTestSupport $ecotone): TracingGateway
    {
        return $ecotone->getGateway(TracingGateway::class);
    }
}

interface OnDemandNotificationGateway
{
    #[MessageGateway('notification.send')]
    public function send(string $text, #[Headers] array $metadata): void;
}

interface OnDemandApprovalWorkflow
{
    #[OrchestratorGateway]
    public function start(array $routing, mixed $data): mixed;
}
