<?php

declare(strict_types=1);

namespace App\Tests\Graph;

use App\Tests\Support\Diagram;
use App\Tests\Support\DistributedServicesTrait;
use App\Tests\Support\ReleasingWebTestCase;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Distributed;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\InternalHandler;
use Ecotone\Api\Attribute\Reference;
use Ecotone\Api\ExtensionObject\DistributedServiceMap;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\Gateway\DistributedBus;
use Ecotone\Api\Gateway\EventBus;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Projecting\FromStream;
use Ecotone\Api\Projecting\Projection;
use Ecotone\Api\Projecting\ProjectionBackfill;

/**
 * @internal
 */
final class FlowGraphRoutesTest extends ReleasingWebTestCase
{
    use DistributedServicesTrait;

    public function test_a_send_through_a_helper_reaches_the_distributed_command_and_its_reply_the_reply_handler(): void
    {
        $this->configurePulseWithServices('storefront', 'ticketing');
        $client = $this->pulseWebClient();
        $this->pulseHavingHeardFrom($client, ['storefront' => $this->storefrontSendingThroughAHelper(), 'ticketing' => $this->ticketingAnsweringHolds()]);

        $withoutChannels = Diagram::fromPage($client->request('GET', '/flow'));
        $diagram = Diagram::fromPage($client->request('GET', '/flow?channels=show'));

        self::assertTrue($withoutChannels->hasEdge(fromService: 'storefront', fromLabel: '::holdRequestedSeat', label: 'distributed message', toService: 'ticketing', toLabel: 'tickets.hold', arrow: Diagram::THICK));
        self::assertTrue($withoutChannels->hasEdge(fromService: 'ticketing', fromLabel: '::hold', label: 'reply', toService: 'storefront', toLabel: '::whenHoldAnswered', arrow: Diagram::DASHED));
        self::assertTrue($diagram->hasEdge(fromService: 'storefront', fromLabel: '::holdRequestedSeat', label: 'distributed message', toService: 'ticketing', toLabel: 'tickets.hold', arrow: Diagram::THICK));
        self::assertTrue($diagram->hasEdge(fromService: 'ticketing', fromLabel: '::hold', label: 'reply', toService: 'storefront', toLabel: 'Channel tickets.hold.result', arrow: Diagram::DASHED));
        self::assertTrue($diagram->hasEdge(fromService: 'storefront', fromLabel: 'Channel tickets.hold.result', label: '', toService: 'storefront', toLabel: '::whenHoldAnswered', arrow: Diagram::SOLID));
        self::assertTrue($diagram->hasEdge(fromService: 'ticketing', fromLabel: '::hold', label: 'replies', toService: 'ticketing', toLabel: 'Distributed Bus', arrow: Diagram::SOLID));
        self::assertTrue($diagram->hasEdge(fromService: 'storefront', fromLabel: '::releaseSeat', label: 'distributed message', toService: 'ticketing', toLabel: 'tickets.release', arrow: Diagram::THICK));
        self::assertFalse($diagram->hasEdge(fromService: 'ticketing', fromLabel: '::release', label: 'reply', toService: 'storefront', toLabel: ''));
        self::assertFalse($diagram->hasEdge(fromService: 'ticketing', fromLabel: '::release', label: 'replies', toService: 'ticketing', toLabel: ''));
    }

    public function test_a_distributed_internal_handler_that_answers_replies_on_the_sender_reply_channel(): void
    {
        $this->configurePulseWithServices('storefront', 'ticketing');
        $client = $this->pulseWebClient();
        $ticketing = new class () {
            #[Distributed]
            #[InternalHandler('tickets.hold', endpointId: 'tickets.hold.handler')]
            public function hold(array $payload): array
            {
                return ['outcome' => 'held'];
            }
        };
        $this->pulseHavingHeardFrom($client, ['storefront' => $this->storefrontSendingThroughAHelper(), 'ticketing' => $this->distributedService(service: 'ticketing', handler: $ticketing, serviceMap: DistributedServiceMap::initialize())]);

        $diagram = Diagram::fromPage($client->request('GET', '/flow?channels=show'));

        self::assertTrue($diagram->hasEdge(fromService: 'ticketing', fromLabel: '::hold', label: 'reply', toService: 'storefront', toLabel: 'Channel tickets.hold.result', arrow: Diagram::DASHED));
        self::assertFalse($diagram->hasEdge(fromService: 'ticketing', fromLabel: '::hold', label: 'reply', toService: 'storefront', toLabel: '::holdRequestedSeat'));
    }

    public function test_a_reply_key_naming_a_command_handler_of_the_sender_draws_the_reply_to_that_command(): void
    {
        $this->configurePulseWithServices('storefront', 'ticketing');
        $client = $this->pulseWebClient();
        $storefront = new class () {
            #[EventHandler('seat.requested', endpointId: 'hold_requested_seat')]
            public function holdRequestedSeat(array $event, #[Reference] DistributedBus $distributedBus): void
            {
                $distributedBus->sendMessage('ticketing', 'tickets.hold', '{}', replyRoutingKey: 'tickets.hold.result');
            }

            #[CommandHandler('tickets.hold.result', endpointId: 'tickets.hold.result.handler')]
            public function whenHoldAnswered(array $result): void
            {
            }
        };
        $this->pulseHavingHeardFrom($client, ['storefront' => $this->distributedService(service: 'storefront', handler: $storefront, serviceMap: DistributedServiceMap::initialize()->withCommandMapping('ticketing', $this->serviceChannels['ticketing'])), 'ticketing' => $this->ticketingAnsweringHolds()]);

        $diagram = Diagram::fromPage($client->request('GET', '/flow'));

        self::assertTrue($diagram->hasEdge(fromService: 'ticketing', fromLabel: '::hold', label: 'reply', toService: 'storefront', toLabel: 'tickets.hold.result', arrow: Diagram::DASHED));
        self::assertFalse($diagram->hasEdge(fromService: 'ticketing', fromLabel: '::hold', label: 'reply', toService: 'storefront', toLabel: '::holdRequestedSeat'));
    }

    public function test_a_send_whose_routing_key_is_computed_at_runtime_is_drawn_to_its_target_service_without_a_message_there(): void
    {
        $this->configurePulseWithServices('storefront', 'ticketing');
        $client = $this->pulseWebClient();
        $storefront = new class () {
            #[EventHandler('seat.requested', endpointId: 'hold_requested_seat')]
            public function holdRequestedSeat(array $event, #[Reference] DistributedBus $distributedBus): void
            {
                $distributedBus->sendMessage('ticketing', $event['route'], '{}', replyRoutingKey: 'tickets.hold.result');
            }
        };
        $this->pulseHavingHeardFrom($client, ['storefront' => $this->distributedService(service: 'storefront', handler: $storefront, serviceMap: DistributedServiceMap::initialize()->withCommandMapping('ticketing', $this->serviceChannels['ticketing'])), 'ticketing' => $this->ticketingAnsweringHolds()]);

        $diagram = Diagram::fromPage($client->request('GET', '/flow?view=detail&channels=show'));
        $focused = $this->labelsByService(Diagram::fromPage($client->request('GET', '/flow?channels=show&focus=' . urlencode('storefront:handler:hold_requested_seat'))));

        self::assertTrue($diagram->hasEdge(fromService: 'storefront', fromLabel: '::holdRequestedSeat', label: 'sends to ticketing', toService: 'storefront', toLabel: 'Distributed Bus', arrow: Diagram::DASHED));
        self::assertFalse($diagram->hasEdge(fromService: 'storefront', fromLabel: '::holdRequestedSeat', label: 'distributed message', toService: 'ticketing', toLabel: ''));
        self::assertFalse($diagram->hasEdge(fromService: 'ticketing', fromLabel: '::hold', label: 'reply', toService: 'storefront', toLabel: ''));
        self::assertSame([['to ticketing', '/flow?service=ticketing']], array_values(array_filter(Diagram::fromPage($client->request('GET', '/flow?view=detail'))->nodes, fn (array $node) => str_contains($node['label'], '::holdRequestedSeat')))[0]['peers']);
        self::assertEqualsCanonicalizing(['Distributed Bus', 'EventHandler class@anonymous::holdRequestedSeat', 'seat.requested'], $focused['storefront']);
        self::assertArrayNotHasKey('ticketing', $focused);
    }

    public function test_following_a_distributed_command_starts_at_the_sender_and_comes_back_through_the_reply_handler(): void
    {
        $this->configurePulseWithServices('storefront', 'ticketing');
        $client = $this->pulseWebClient();
        $this->pulseHavingHeardFrom($client, ['storefront' => $this->storefrontSendingThroughAHelper(), 'ticketing' => $this->ticketingAnsweringHolds()]);

        $labels = $this->labelsByService(Diagram::fromPage($client->request('GET', '/flow?channels=show&focus=' . urlencode('ticketing:message:tickets.hold'))));

        self::assertContains('EventHandler class@anonymous::holdRequestedSeat', $labels['storefront']);
        self::assertContains('Channel tickets.hold.result', $labels['storefront']);
        self::assertContains('InternalHandler class@anonymous::whenHoldAnswered', $labels['storefront']);
        self::assertContains('DistributedCommandHandler tickets.hold class@anonymous::hold', $labels['ticketing']);
        self::assertNotContains('EventHandler class@anonymous::releaseSeat', $labels['storefront']);
        self::assertNotContains('CommandHandler class@anonymous::release', $labels['ticketing']);
    }

    public function test_a_report_without_the_reply_channel_draws_the_reply_back_to_the_sending_handler(): void
    {
        $this->configurePulseWithServices('storefront', 'ticketing');
        $client = $this->pulseWebClient();
        $graph = $this->storefrontSendingThroughAHelper()->getMessageFlowGraph()->toArray();
        $graph['edges'] = array_map(function (array $edge): array {
            unset($edge['attributes']['replyChannel']);

            return $edge;
        }, $graph['edges']);
        $this->pulseHavingHeardFrom($client, ['storefront' => $this->serviceAnsweringWith('storefront', $this->snapshotOf('storefront', $graph)), 'ticketing' => $this->ticketingAnsweringHolds()]);

        $diagram = Diagram::fromPage($client->request('GET', '/flow'));

        self::assertTrue($diagram->hasEdge(fromService: 'storefront', fromLabel: '::holdRequestedSeat', label: 'distributed message', toService: 'ticketing', toLabel: 'tickets.hold', arrow: Diagram::THICK));
        self::assertTrue($diagram->hasEdge(fromService: 'ticketing', fromLabel: '::hold', label: 'reply', toService: 'storefront', toLabel: '::holdRequestedSeat', arrow: Diagram::DASHED));
        self::assertFalse($diagram->hasEdge(fromService: 'ticketing', fromLabel: '::hold', label: 'reply', toService: 'storefront', toLabel: 'Channel tickets.hold.result'));
    }

    public function test_a_report_carrying_an_edge_kind_this_pulse_does_not_know_keeps_the_rest_of_that_service_graph(): void
    {
        $this->configurePulseWithServices('storefront', 'ticketing');
        $client = $this->pulseWebClient();
        $graph = $this->storefrontSendingThroughAHelper()->getMessageFlowGraph()->toArray();
        $graph['edges'][] = ['from' => $graph['nodes'][0]['id'], 'to' => $graph['nodes'][1]['id'], 'kind' => 'teleportsTo', 'attributes' => []];
        $this->pulseHavingHeardFrom($client, ['storefront' => $this->serviceAnsweringWith('storefront', $this->snapshotOf('storefront', $graph)), 'ticketing' => $this->ticketingAnsweringHolds()]);

        $diagram = Diagram::fromPage($client->request('GET', '/flow'));

        self::assertTrue($diagram->hasEdge(fromService: 'storefront', fromLabel: '::holdRequestedSeat', label: 'distributed message', toService: 'ticketing', toLabel: 'tickets.hold', arrow: Diagram::THICK));
        self::assertStringNotContainsString('teleportsTo', $diagram->text);
        self::assertNotContains('teleportsTo', array_column($diagram->edges, 'label'));
    }

    public function test_a_report_carrying_a_node_kind_this_pulse_does_not_know_keeps_the_rest_of_that_service_graph(): void
    {
        $this->configurePulseWithServices('storefront', 'ticketing');
        $client = $this->pulseWebClient();
        $graph = $this->storefrontSendingThroughAHelper()->getMessageFlowGraph()->toArray();
        $graph['nodes'][] = ['id' => 'wormhole:seats', 'kind' => 'wormhole', 'label' => 'Seat Wormhole', 'attributes' => []];
        $graph['edges'][] = ['from' => 'wormhole:seats', 'to' => $graph['nodes'][0]['id'], 'kind' => 'sendsTo', 'attributes' => []];
        $graph['edges'][] = ['from' => $graph['nodes'][0]['id'], 'to' => 'wormhole:seats', 'kind' => 'output', 'attributes' => []];
        $this->pulseHavingHeardFrom($client, ['storefront' => $this->serviceAnsweringWith('storefront', $this->snapshotOf('storefront', $graph)), 'ticketing' => $this->ticketingAnsweringHolds()]);

        $diagram = Diagram::fromPage($client->request('GET', '/flow'));

        self::assertTrue($diagram->hasEdge(fromService: 'storefront', fromLabel: '::holdRequestedSeat', label: 'distributed message', toService: 'ticketing', toLabel: 'tickets.hold', arrow: Diagram::THICK));
        self::assertStringNotContainsString('Seat Wormhole', $diagram->text);
    }

    public function test_following_an_event_reaches_the_projection_that_reads_it(): void
    {
        $this->configurePulseWithServices('ticketing');
        $client = $this->pulseWebClient();
        $handlers = new class () {
            #[CommandHandler('tickets.hold', endpointId: 'tickets.hold.handler')]
            public function hold(array $payload, EventBus $eventBus): void
            {
                $eventBus->publishWithRouting('seat.held', $payload);
            }
        };
        $projection = new #[Projection('concert_seat_map'), FromStream('seats')] class () {
            #[EventHandler('seat.held', endpointId: 'concert_seat_map.seat_held')]
            public function seatHeld(array $event): void
            {
            }
        };
        $this->pulseHavingHeardFrom($client, ['ticketing' => $this->distributedService(service: 'ticketing', handler: $handlers, serviceMap: DistributedServiceMap::initialize(), extensionObjects: [], otherHandlers: [$projection])]);

        $diagram = Diagram::fromPage($client->request('GET', '/flow?focus=' . urlencode('ticketing:message:seat.held')));

        self::assertEqualsCanonicalizing([['class', 'class@anonymous'], ['projection', 'concert_seat_map']], array_map(fn (array $box) => [$box['kind'], $box['title']], $diagram->boxes));
        self::assertTrue($diagram->hasEdge(fromService: 'ticketing', fromLabel: 'seat.held', label: '', toService: 'ticketing', toLabel: 'concert_seat_map::seatHeld', arrow: Diagram::SOLID));
    }

    public function test_following_an_event_stops_at_the_backfill_channel_its_projection_shares_with_another(): void
    {
        $this->configurePulseWithServices('ticketing');
        $client = $this->pulseWebClient();
        $handlers = new class () {
            #[CommandHandler('tickets.hold', endpointId: 'tickets.hold.handler')]
            public function hold(array $payload, EventBus $eventBus): void
            {
                $eventBus->publishWithRouting('seat.held', $payload);
            }
        };
        $seatMap = new #[Projection('concert_seat_map'), FromStream('seats'), ProjectionBackfill(asyncChannelName: 'projections')] class () {
            #[EventHandler('seat.held', endpointId: 'concert_seat_map.seat_held')]
            public function seatHeld(array $event): void
            {
            }
        };
        $otherMap = new #[Projection('other_map'), FromStream('seats'), ProjectionBackfill(asyncChannelName: 'projections')] class () {
            #[EventHandler('seat.cancelled', endpointId: 'other_map.seat_cancelled')]
            public function seatCancelled(array $event): void
            {
            }
        };
        $this->pulseHavingHeardFrom($client, ['ticketing' => $this->distributedService(service: 'ticketing', handler: $handlers, serviceMap: DistributedServiceMap::initialize(), extensionObjects: [SimpleMessageChannelBuilder::createQueueChannel('projections')], otherHandlers: [$seatMap, $otherMap])]);

        foreach (['ticketing:message:seat.held', 'ticketing:projection:concert_seat_map'] as $focus) {
            $diagram = Diagram::fromPage($client->request('GET', '/flow?focus=' . urlencode($focus)));

            self::assertSame(['concert_seat_map'], array_column(array_filter($diagram->boxes, static fn (array $box): bool => $box['kind'] === 'projection'), 'title'));
            self::assertSame([], array_filter($this->labelsByService($diagram)['ticketing'], fn (string $label) => str_contains($label, '::seatCancelled')));
        }
    }

    private function storefrontSendingThroughAHelper(): FlowTestSupport
    {
        $storefront = new class () {
            #[EventHandler('seat.requested', endpointId: 'hold_requested_seat')]
            public function holdRequestedSeat(array $event, #[Reference] DistributedBus $distributedBus): void
            {
                $this->send($distributedBus, 'tickets.hold', ['seatId' => $event['seatId']], replyRoutingKey: 'tickets.hold.result');
            }

            #[EventHandler('seat.released', endpointId: 'release_seat')]
            public function releaseSeat(array $event, #[Reference] DistributedBus $distributedBus): void
            {
                $this->send($distributedBus, 'tickets.release', ['seatId' => $event['seatId']], replyRoutingKey: null);
            }

            #[InternalHandler('tickets.hold.result', endpointId: 'tickets.hold.result.handler')]
            public function whenHoldAnswered(array $result): void
            {
            }

            private function send(DistributedBus $distributedBus, string $routingKey, array $payload, ?string $replyRoutingKey): void
            {
                $distributedBus->sendMessage(
                    targetServiceName: 'ticketing',
                    routingKey: $routingKey,
                    payload: json_encode($payload, JSON_THROW_ON_ERROR),
                    sourceMediaType: 'application/json',
                    replyRoutingKey: $replyRoutingKey,
                );
            }
        };

        return $this->distributedService(service: 'storefront', handler: $storefront, serviceMap: DistributedServiceMap::initialize()->withCommandMapping('ticketing', $this->serviceChannels['ticketing']));
    }

    private function ticketingAnsweringHolds(): FlowTestSupport
    {
        $ticketing = new class () {
            #[Distributed]
            #[CommandHandler('tickets.hold', endpointId: 'tickets.hold.handler')]
            public function hold(array $payload): array
            {
                return ['outcome' => 'held'];
            }

            #[Distributed]
            #[CommandHandler('tickets.release', endpointId: 'tickets.release.handler')]
            public function release(array $payload): void
            {
            }
        };

        return $this->distributedService(service: 'ticketing', handler: $ticketing, serviceMap: DistributedServiceMap::initialize());
    }

    /**
     * @param array<string, mixed> $flowGraph
     */
    private function snapshotOf(string $service, array $flowGraph): string
    {
        return json_encode([
            'schemaVersion' => 2,
            'serviceName' => $service,
            'takenAt' => gmdate('c'),
            'overview' => ['ecotoneVersion' => '2.0.0', 'phpVersion' => PHP_VERSION, 'framework' => 'symfony', 'licence' => ['enterprise' => true, 'expiresAt' => null]],
            'flowGraph' => $flowGraph,
            'topology' => ['serviceMaps' => []],
        ], JSON_THROW_ON_ERROR);
    }

    /**
     * @return array<string, list<string>>
     */
    private function labelsByService(Diagram $diagram): array
    {
        $labels = [];
        foreach ($diagram->nodes as $node) {
            $labels[$node['service']][] = (string) preg_replace('/_\d+$/', '', $node['label']);
        }

        return $labels;
    }
}
