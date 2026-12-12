<?php

declare(strict_types=1);

namespace Test\Ecotone\Dbal\Integration\Mcp;

use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\Dbal\Tracing\FlowTrackingConfiguration;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Api\ExtensionObject\TestConfiguration;
use Ecotone\Api\Gateway\EventBus;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Api\Tracing\SpanContext;
use Ecotone\Test\LicenceTesting;
use Test\Ecotone\Dbal\DbalMessagingTestCase;

/**
 * licence Apache-2.0
 * @internal
 */
final class McpTracesTest extends DbalMessagingTestCase
{
    public function test_lists_the_recorded_flow_types_and_shows_one_flow_step_by_step(): void
    {
        $ecotone = $this->application(FlowTrackingConfiguration::createWithDefaults());
        $trace = SpanContext::newTrace();
        $ecotone->sendCommandWithRouting('order.place', 'order-1', metadata: [MessageHeaders::TRACEPARENT => $trace->toTraceparent()]);

        $flowTypes = $this->callTool($ecotone, 'ecotone_traces', []);
        $steps = $this->callTool($ecotone, 'ecotone_traces', ['traceId' => $trace->traceId]);

        self::assertStringContainsString('Recorded flow types of service `tickets`', $flowTypes);
        self::assertStringContainsString('1 runs, 0 with errors', $flowTypes);
        self::assertStringStartsWith("Trace {$trace->traceId} in service `tickets`: ", $steps);
        self::assertStringContainsString('0 failed.', $steps);
        self::assertStringContainsString('order.placement', $steps);
        self::assertStringContainsString('order.confirmation', $steps);
    }

    public function test_without_recorded_flows_says_how_to_record_them(): void
    {
        $ecotone = $this->application(FlowTrackingConfiguration::createWithDefaults());

        self::assertStringStartsWith('Service `tickets` has no recorded flows yet. FlowTrackingConfiguration::createWithDefaults()', $this->callTool($ecotone, 'ecotone_traces', []));
    }

    public function test_without_recorded_flows_in_memory_says_how_to_record_them(): void
    {
        $ecotone = $this->applicationGiven(FlowTrackingConfiguration::createWithDefaults(), []);

        self::assertStringStartsWith('Service `tickets` has no recorded flows yet.', $this->callTool($ecotone, 'ecotone_traces', []));
    }

    public function test_an_unknown_trace_id_says_no_steps_were_recorded(): void
    {
        $ecotone = $this->application(FlowTrackingConfiguration::createWithDefaults());

        self::assertStringStartsWith('Service `tickets` has no recorded steps for trace `missing-trace`', $this->callTool($ecotone, 'ecotone_traces', ['traceId' => 'missing-trace']));
    }

    public function test_instructions_name_the_traces_tool_when_flows_are_tracked(): void
    {
        $ecotone = $this->application(FlowTrackingConfiguration::createWithDefaults());

        $instructions = $this->ask($ecotone, 'initialize', ['protocolVersion' => '2025-06-18'])['result']['instructions'];

        self::assertStringContainsString('ecotone_traces shows what a recorded flow did step by step', $instructions);
    }

    private function application(FlowTrackingConfiguration $flowTracking): FlowTestSupport
    {
        return $this->applicationGiven($flowTracking, [DbalConnectionFactory::class => $this->getConnectionFactory()])->setupDatabaseTables();
    }

    private function applicationGiven(FlowTrackingConfiguration $flowTracking, array $connections): FlowTestSupport
    {
        $orders = new class () {
            #[CommandHandler('order.place', endpointId: 'order.placement')]
            public function place(string $orderId, EventBus $eventBus): void
            {
                $eventBus->publishWithRouting('order.placed', $orderId);
            }

            #[EventHandler('order.placed', endpointId: 'order.confirmation')]
            public function confirm(string $orderId): void
            {
            }
        };

        return $this->bootstrapFlowTesting(
            classesToResolve: [$orders::class],
            containerOrAvailableServices: [$orders, ...$connections],
            extensionObjects: [$flowTracking, ServiceConfiguration::createWithDefaults()->withServiceName('tickets')],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
            testConfiguration: TestConfiguration::createWithDefaults()->withDefaultInstantRetries(false),
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }

    private function callTool(FlowTestSupport $ecotone, string $tool, array $arguments): string
    {
        $result = $this->ask($ecotone, 'tools/call', ['name' => $tool, 'arguments' => (object) $arguments])['result'];

        self::assertFalse($result['isError'], $result['content'][0]['text']);

        return $result['content'][0]['text'];
    }

    private function ask(FlowTestSupport $ecotone, string $method, array $params): array
    {
        $before = strlen($ecotone->getInMemoryConsoleWriter()->getWrittenContent());
        $ecotone->runConsoleCommand('ecotone:mcp', ['singleJsonRpcMessage' => json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params], JSON_THROW_ON_ERROR)]);

        return json_decode(substr($ecotone->getInMemoryConsoleWriter()->getWrittenContent(), $before), true, flags: JSON_THROW_ON_ERROR);
    }
}
