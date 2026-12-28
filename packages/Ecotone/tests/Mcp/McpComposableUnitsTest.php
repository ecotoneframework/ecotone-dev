<?php

declare(strict_types=1);

namespace Test\Ecotone\Mcp;

use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\InternalHandler;
use Ecotone\Api\Attribute\MessageGateway;
use Ecotone\Api\Attribute\Orchestrator;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\Composable\ApplicationCommands;
use Ecotone\Api\Composable\ComposableUnit;
use Ecotone\Api\Composable\ExposedCommandHandler;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\Gateway\CommandBus;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Test\LicenceTesting;
use PHPUnit\Framework\TestCase;

/**
 * licence Apache-2.0
 * @internal
 */
final class McpComposableUnitsTest extends TestCase
{
    private const LEAVES_TO_PRINTER_RENDER = '⇒ leaves this application to handler `printer.render` of composable unit `printer` over queue `printer`: continue with ecotone_flow(of: "printer.render", direction: "downstream") on the Ecotone MCP of composable unit `printer`';

    public function test_catalogue_of_the_application_lists_what_each_composable_unit_handles_with_its_queue(): void
    {
        $catalogue = $this->callTool($this->application(), 'ecotone_catalogue', []);

        self::assertStringContainsString(
            "## Other participants (parts of service `shop` that run elsewhere: a message for one leaves this application over its queue)\n"
            . "command `ticket.print` is handled by composable unit `printer` over queue `printer`\n"
            . "command `ticket.cut` is handled by composable unit `cutter` over queue `cutter`\n"
            . "events matching `order.*_cancelled` go to handler `printer.whenOrderWasCancelled` of composable unit `printer` over queue `printer`\n"
            . "events matching `order.was_placed` go to handler `printer.whenOrderWasPlaced` of composable unit `printer` over queue `printer`\n"
            . 'handler `printer.render` of composable unit `printer` is reached by its name only (an outputChannelName, a gateway or an #[Orchestrator] step naming it) over queue `printer`',
            $catalogue,
        );
    }

    public function test_catalogue_of_the_application_describes_the_queue_of_a_unit_as_send_only_and_consumed_by_the_unit(): void
    {
        $catalogue = $this->callTool($this->application(), 'ecotone_catalogue', []);

        self::assertMatchesRegularExpression('/^printer \[in_memory\] queue of composable unit `printer`: this application only sends to it and does not consume it$/m', $catalogue);
        self::assertStringNotContainsString('printer [in_memory] no handlers in this service', $catalogue);
        self::assertStringNotContainsString('`ecotone:run printer`', $catalogue);
    }

    public function test_catalogue_of_the_application_marks_the_asynchronous_handler_a_unit_returns_a_result_to(): void
    {
        $catalogue = $this->callTool($this->application(), 'ecotone_catalogue', []);

        self::assertMatchesRegularExpression('/^shop_app \[in_memory\] run by `ecotone:run shop_app`: [^\n,]*::storeTicket; a composable unit returns a result here to: `orders\.storeTicket`$/m', $catalogue);
        self::assertStringNotContainsString('orders.archive`', substr($catalogue, (int) strpos($catalogue, '## Message channels')));
    }

    public function test_catalogue_search_of_the_application_finds_what_a_composable_unit_handles(): void
    {
        $catalogue = $this->callTool($this->application(), 'ecotone_catalogue', ['search' => 'whenOrderWasPlaced']);

        self::assertSame(
            'Ecotone service `shop` — entries matching `whenorderwasplaced`. Paths are relative to ' . getcwd() . ".\n\n## Other participants\n- events matching `order.was_placed` go to handler `printer.whenOrderWasPlaced` of composable unit `printer` over queue `printer`",
            $catalogue,
        );
    }

    public function test_flow_of_a_command_a_unit_handles_says_it_leaves_the_application_to_that_unit_over_its_queue(): void
    {
        $flow = $this->callTool($this->application(), 'ecotone_flow', ['of' => 'ticket.cut', 'code' => false]);

        self::assertSame(
            'Nothing in this application handles `ticket.cut`: it is a command of composable unit `cutter` of service `shop`, so the Command Bus of this application sends it to queue `cutter`, where its handler `ticket.cut` runs. Continue with ecotone_flow(of: "ticket.cut", direction: "downstream") on the Ecotone MCP of composable unit `cutter`.',
            $flow,
        );
    }

    public function test_flow_of_a_command_sent_by_a_handler_of_the_application_and_handled_by_a_unit_shows_the_sender_and_the_message_leaving(): void
    {
        $flow = $this->callTool($this->application(), 'ecotone_flow', ['of' => 'orders.checkout', 'direction' => 'downstream', 'code' => false]);

        self::assertStringContainsString('command ticket.print', $flow);
        self::assertStringContainsString('⇒ leaves this application to composable unit `printer` over queue `printer`, where its handler `ticket.print` runs: continue with ecotone_flow(of: "ticket.print", direction: "downstream") on the Ecotone MCP of composable unit `printer`', $flow);
    }

    public function test_flow_of_an_event_only_a_unit_subscribes_to_says_it_leaves_the_application_to_that_unit_over_its_queue(): void
    {
        $flow = $this->callTool($this->application(), 'ecotone_flow', ['of' => 'order.was_placed', 'code' => false]);

        self::assertSame(
            'Nothing in this application handles `order.was_placed`: handler `printer.whenOrderWasPlaced` of composable unit `printer` subscribes to events matching `order.was_placed`, so the Event Bus of this application delivers it over queue `printer`. Continue with ecotone_flow(of: "order.was_placed", direction: "downstream") on the Ecotone MCP of composable unit `printer`.',
            $flow,
        );
    }

    public function test_flow_of_an_event_handled_in_the_application_and_subscribed_to_by_a_unit_shows_both(): void
    {
        $flow = $this->callTool($this->application(), 'ecotone_flow', ['of' => 'order.was_cancelled', 'direction' => 'downstream', 'code' => false]);

        self::assertStringContainsString('::whenOrderWasCancelled', $flow);
        self::assertStringContainsString('⇒ also leaves this application to handler `printer.whenOrderWasCancelled` of composable unit `printer` over queue `printer` (events matching `order.*_cancelled`): continue with ecotone_flow(of: "order.was_cancelled", direction: "downstream") on the Ecotone MCP of composable unit `printer`', $flow);
    }

    public function test_flow_of_a_handler_name_a_unit_owns_says_it_leaves_the_application_to_that_unit_over_its_queue(): void
    {
        $flow = $this->callTool($this->application(), 'ecotone_flow', ['of' => 'printer.whenOrderWasPlaced', 'code' => false]);

        self::assertSame(
            'Nothing in this application handles `printer.whenOrderWasPlaced`: it is a handler of composable unit `printer` of service `shop`, so a message sent to it from this application (an outputChannelName, a gateway or an #[Orchestrator] step naming it) leaves over queue `printer`. Continue with ecotone_flow(of: "printer.whenOrderWasPlaced", direction: "downstream") on the Ecotone MCP of composable unit `printer`.',
            $flow,
        );
    }

    public function test_flow_of_a_handler_whose_output_channel_is_a_handler_of_a_unit_shows_the_message_leaving_to_the_unit(): void
    {
        $flow = $this->callTool($this->application(), 'ecotone_flow', ['of' => 'orders.place', 'direction' => 'downstream', 'code' => false]);

        self::assertStringContainsString('channel printer.render', $flow);
        self::assertStringContainsString(self::LEAVES_TO_PRINTER_RENDER, $flow);
    }

    public function test_flow_of_a_gateway_whose_request_channel_is_a_handler_of_a_unit_shows_the_message_leaving_to_the_unit(): void
    {
        $flow = $this->callTool($this->application(), 'ecotone_flow', ['of' => 'McpTicketRenderer::render', 'direction' => 'downstream', 'code' => false]);

        self::assertStringContainsString(self::LEAVES_TO_PRINTER_RENDER, $flow);
    }

    public function test_flow_of_an_orchestrator_naming_a_handler_of_a_unit_shows_the_message_leaving_to_the_unit_and_the_step_that_follows(): void
    {
        $flow = $this->callTool($this->application(), 'ecotone_flow', ['of' => 'orders.fulfil', 'direction' => 'downstream', 'code' => false]);

        self::assertStringContainsString(self::LEAVES_TO_PRINTER_RENDER, $flow);
        self::assertStringContainsString('::storeTicket', $flow);
    }

    public function test_flow_of_an_asynchronous_handler_of_the_application_says_a_result_of_a_unit_can_reach_it_on_its_queue(): void
    {
        $flow = $this->callTool($this->application(), 'ecotone_flow', ['of' => 'orders.storeTicket', 'direction' => 'upstream', 'code' => false]);

        self::assertStringContainsString('⇐ also reached by the result of a handler of a composable unit, on queue `shop_app`, when an #[Orchestrator] of this application names `orders.storeTicket` after that handler', $flow);
    }

    public function test_flow_of_a_synchronous_handler_of_the_application_says_nothing_about_composable_units(): void
    {
        $flow = $this->callTool($this->application(), 'ecotone_flow', ['of' => 'orders.archive', 'code' => false]);

        self::assertStringContainsString('nothing in this service sends it', $flow);
        self::assertStringNotContainsString('composable unit', $flow);
    }

    public function test_flow_of_the_queue_of_a_unit_says_the_application_only_sends_to_it(): void
    {
        $flow = $this->callTool($this->application(), 'ecotone_flow', ['of' => 'printer', 'code' => false]);

        self::assertSame(
            '`printer` is the queue of composable unit `printer` of service `shop`: this application only sends to it and the unit consumes it. Handlers of the unit reached over it: `printer.render`, `printer.whenOrderWasCancelled`, `printer.whenOrderWasPlaced`, `ticket.print`. Continue with ecotone_flow(of: <one of them>, direction: "downstream") on the Ecotone MCP of composable unit `printer`.',
            $flow,
        );
    }

    public function test_catalogue_of_a_composable_unit_says_what_it_is_and_which_queues_it_passes_results_on_to(): void
    {
        $catalogue = $this->callTool($this->printer(), 'ecotone_catalogue', []);

        self::assertStringContainsString(
            "## Composable unit\n"
            . "This application is composable unit `printer` of service `shop`. Every command handler, event handler, internal handler and orchestrator here is reached through its queue by the service application, and runs only while `ecotone:run <queue>` consumes that queue. A handler returns a result, which follows the routing slip the service application wrote. The unit starts nothing outside itself.\n"
            . 'It passes results on to queue `shop_app` (send-only here, consumed by another participant of the service).',
            $catalogue,
        );
        self::assertMatchesRegularExpression('/^shop_app \[in_memory\] queue of another participant of service `shop`: this unit only passes results on to it$/m', $catalogue);
        self::assertMatchesRegularExpression('/^printer \[in_memory\] run by `ecotone:run printer`: [^\n]*::print, /m', $catalogue);
    }

    public function test_catalogue_of_a_composable_unit_whose_queue_carries_the_service_name_does_not_call_it_a_distributed_bus_channel(): void
    {
        $handlers = new class () {
            #[Asynchronous('shop')]
            #[CommandHandler('ticket.print', endpointId: 'ticket.print.endpoint')]
            public function print(string $ticket): void
            {
            }
        };

        $catalogue = $this->callTool($this->unit('printer', $handlers, ['shop']), 'ecotone_catalogue', []);

        self::assertMatchesRegularExpression('/^shop \[in_memory\] run by `ecotone:run shop`: [^\n,]*::print$/m', $catalogue);
        self::assertStringNotContainsString('Distributed Bus', $catalogue);
        self::assertStringNotContainsString('It passes results on', $catalogue);
    }

    public function test_flow_of_a_command_in_a_composable_unit_says_it_arrives_from_the_service_application_on_its_queue(): void
    {
        $flow = $this->callTool($this->printer(), 'ecotone_flow', ['of' => 'ticket.print', 'code' => false]);

        self::assertStringContainsString('⇐ arrives from the service application on queue `printer`, and is handled only while `ecotone:run printer` consumes it', $flow);
        self::assertStringNotContainsString('nothing in this service sends it', $flow);
    }

    public function test_flow_of_an_internal_handler_in_a_composable_unit_says_it_arrives_from_the_service_application_on_its_queue(): void
    {
        $flow = $this->callTool($this->printer(), 'ecotone_flow', ['of' => 'printer.render', 'code' => false]);

        self::assertStringContainsString('⇐ arrives from the service application on queue `printer`, and is handled only while `ecotone:run printer` consumes it', $flow);
        self::assertStringNotContainsString('nothing in this service sends it', $flow);
    }

    public function test_flow_of_a_query_in_a_composable_unit_stays_inside_the_unit(): void
    {
        $flow = $this->callTool($this->printer(), 'ecotone_flow', ['of' => 'printer.printed', 'code' => false]);

        self::assertStringContainsString('nothing in this service sends it', $flow);
        self::assertStringNotContainsString('service application', $flow);
    }

    public function test_flow_of_a_queue_a_composable_unit_passes_results_on_to_says_the_unit_only_sends_to_it(): void
    {
        $flow = $this->callTool($this->printer(), 'ecotone_flow', ['of' => 'shop_app', 'code' => false]);

        self::assertSame(
            '`shop_app` is the queue of another participant of service `shop`: composable unit `printer` only passes a result on to it, when the routing slip the service application wrote names it next. Nothing here consumes it.',
            $flow,
        );
    }

    public function test_an_application_without_composable_units_is_told_nothing_about_them(): void
    {
        $handlers = new class () {
            #[Asynchronous('orders')]
            #[CommandHandler('orders.place', endpointId: 'orders.place.endpoint')]
            public function place(string $orderId): void
            {
            }
        };
        $application = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$handlers::class],
            containerOrAvailableServices: [$handlers],
            extensionObjects: [
                ServiceConfiguration::createWithDefaults()->withServiceName('shop'),
                SimpleMessageChannelBuilder::createQueueChannel('orders'),
                SimpleMessageChannelBuilder::createQueueChannel('shop'),
            ],
            enabledModules: [],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );

        $answers = $this->callTool($application, 'ecotone_catalogue', [])
            . $this->callTool($application, 'ecotone_catalogue', ['search' => 'orders'])
            . $this->callTool($application, 'ecotone_flow', ['of' => 'orders.place', 'code' => false])
            . $this->callTool($application, 'ecotone_flow', ['of' => 'ticket.print', 'code' => false]);

        self::assertStringNotContainsStringIgnoringCase('composable unit', $answers);
        self::assertStringNotContainsString('service application', $answers);
        self::assertStringContainsString('shop [in_memory] inbound Distributed Bus channel of this service', $answers);
        self::assertStringContainsString('Nothing in service `shop` is named `ticket.print`', $answers);
    }

    private function printer(): FlowTestSupport
    {
        $handlers = new class () {
            #[Asynchronous('printer')]
            #[CommandHandler('ticket.print', endpointId: 'ticket.print.endpoint')]
            public function print(string $ticket): void
            {
            }

            #[Asynchronous('printer')]
            #[EventHandler('order.was_placed', endpointId: 'printer.whenOrderWasPlaced')]
            public function whenOrderWasPlaced(string $orderId): void
            {
            }

            #[Asynchronous('printer')]
            #[EventHandler('order.*_cancelled', endpointId: 'printer.whenOrderWasCancelled')]
            public function whenOrderWasCancelled(string $orderId): void
            {
            }

            #[Asynchronous('printer')]
            #[InternalHandler('printer.render', endpointId: 'printer.render.endpoint')]
            public function render(string $orderId): string
            {
                return $orderId;
            }

            #[QueryHandler('printer.printed')]
            public function printed(): array
            {
                return [];
            }
        };

        return $this->unit('printer', $handlers, ['printer', 'shop_app']);
    }

    public function test_catalogue_and_flow_of_a_unit_show_the_command_it_sends_to_the_application(): void
    {
        $unit = EcotoneLite::composableUnitFlowTesting(
            'nightly',
            extensionObjects: [
                ServiceConfiguration::createWithDefaults()->withServiceName('shop'),
                SimpleMessageChannelBuilder::createQueueChannel('shop_app'),
                ApplicationCommands::fromArray(['applicationVersion' => 1, 'service' => 'shop', 'transport' => 'in-memory', 'handlers' => ['ticket.issue' => 'shop_app'], 'commands' => ['ticket.issue' => 'ticket.issue']]),
            ],
            enabledModules: [],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );

        $catalogue = $this->callTool($unit, 'ecotone_catalogue', []);

        self::assertStringContainsString('command `ticket.issue` is handled by the service application over queue `shop_app`', $catalogue);
        self::assertStringContainsString('The unit also sends the service application the commands it exposed: `ticket.issue`.', $catalogue);
        self::assertStringContainsString(
            'Nothing in this application handles `ticket.issue`: it is a command of the service application of service `shop`, so the Command Bus of this application sends it to queue `shop_app`, where its handler `ticket.issue` runs. Continue with ecotone_flow(of: "ticket.issue", direction: "downstream") on the Ecotone MCP of the service application.',
            $this->callTool($unit, 'ecotone_flow', ['of' => 'ticket.issue']),
        );
    }

    public function test_flow_of_a_command_handler_the_application_exposes_shows_that_a_unit_sends_it(): void
    {
        $tickets = new class () {
            #[CommandHandler('ticket.issue', endpointId: 'ticket.issuing')]
            public function issue(string $ticketId): void
            {
            }
        };
        $shop = EcotoneLite::bootstrapFlowTesting(
            [$tickets::class],
            [$tickets],
            extensionObjects: [ServiceConfiguration::createWithDefaults()->withServiceName('shop'), SimpleMessageChannelBuilder::createQueueChannel('shop_app'), ExposedCommandHandler::create('ticket.issuing', 'shop_app')],
            enabledModules: [],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );

        self::assertStringContainsString(
            '⇐ also sent as command `ticket.issue` by a composable unit given it with ApplicationCommands, on queue `shop_app`, and is handled only while `ecotone:run shop_app` consumes it',
            $this->callTool($shop, 'ecotone_flow', ['of' => 'ticket.issue']),
        );
    }

    private function cutter(): FlowTestSupport
    {
        $handlers = new class () {
            #[Asynchronous('cutter')]
            #[CommandHandler('ticket.cut', endpointId: 'ticket.cut.endpoint')]
            public function cut(string $ticket): void
            {
            }
        };

        return $this->unit('cutter', $handlers, ['cutter']);
    }

    /**
     * @param list<string> $channelNames
     */
    private function unit(string $name, object $handlers, array $channelNames): FlowTestSupport
    {
        return EcotoneLite::composableUnitFlowTesting(
            $name,
            [$handlers::class],
            [$handlers],
            extensionObjects: [
                ServiceConfiguration::createWithDefaults()->withServiceName('shop'),
                ...array_map(SimpleMessageChannelBuilder::createQueueChannel(...), $channelNames),
            ],
            enabledModules: [],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }

    private function application(): FlowTestSupport
    {
        $handlers = new class () {
            #[EventHandler('order.was_cancelled')]
            public function whenOrderWasCancelled(string $orderId): void
            {
            }

            #[CommandHandler('orders.place', outputChannelName: 'printer.render')]
            public function place(string $orderId): string
            {
                return $orderId;
            }

            #[CommandHandler('orders.checkout')]
            public function checkout(string $orderId, CommandBus $commandBus): void
            {
                $commandBus->sendWithRouting('ticket.print', $orderId);
            }

            #[Orchestrator('orders.fulfil')]
            public function fulfil(): array
            {
                return ['printer.render', 'orders.storeTicket'];
            }

            #[Asynchronous('shop_app')]
            #[InternalHandler('orders.storeTicket', endpointId: 'orders.storeTicket.endpoint')]
            public function storeTicket(string $ticket): void
            {
            }

            #[CommandHandler('orders.archive')]
            public function archive(string $orderId): void
            {
            }
        };

        return EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$handlers::class, McpTicketRenderer::class],
            containerOrAvailableServices: [$handlers],
            extensionObjects: [
                ServiceConfiguration::createWithDefaults()->withServiceName('shop'),
                ...array_map(SimpleMessageChannelBuilder::createQueueChannel(...), ['printer', 'cutter', 'shop_app']),
                $this->configurationOf($this->printer()),
                $this->configurationOf($this->cutter()),
            ],
            enabledModules: [],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }

    private function configurationOf(FlowTestSupport $unit): ComposableUnit
    {
        $unit->runConsoleCommand('ecotone:composable:config', []);

        return ComposableUnit::fromJson($unit->getInMemoryConsoleWriter()->getWrittenContent());
    }

    private function callTool(FlowTestSupport $ecotone, string $tool, array $arguments): string
    {
        $before = strlen($ecotone->getInMemoryConsoleWriter()->getWrittenContent());
        $ecotone->runConsoleCommand('ecotone:mcp', ['singleJsonRpcMessage' => json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => (object) $arguments]], JSON_THROW_ON_ERROR)]);
        $result = json_decode(substr($ecotone->getInMemoryConsoleWriter()->getWrittenContent(), $before), true, flags: JSON_THROW_ON_ERROR)['result'];

        self::assertFalse($result['isError']);

        return $result['content'][0]['text'];
    }
}

interface McpTicketRenderer
{
    #[MessageGateway('printer.render')]
    public function render(string $orderId): void;
}
