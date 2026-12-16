<?php

declare(strict_types=1);

namespace App\Tests\Graph;

use App\Tests\Support\Diagram;
use App\Tests\Support\DistributedServicesTrait;
use App\Tests\Support\ReleasingWebTestCase;
use Ecotone\Api\Attribute\Aggregate;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Distributed;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\Identifier;
use Ecotone\Api\ExtensionObject\DistributedServiceMap;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * @internal
 */
final class FlowGraphDistributedNodesTest extends ReleasingWebTestCase
{
    use DistributedServicesTrait;

    public function test_a_command_or_event_sent_to_another_service_is_named_distributed_when_only_the_sender_is_drawn(): void
    {
        $client = $this->ordersAndBilling();

        $command = $this->only(diagram: Diagram::fromPage($client->request('GET', '/flow?service=orders')), service: 'orders', name: 'invoice.create');
        self::assertSame('distributedCommand', $command['kind']);
        self::assertSame([['to billing', '/flow?service=billing']], $command['peers']);
        $page = $client->request('GET', '/flow?service=billing');
        $event = $this->only(diagram: Diagram::fromPage($page), service: 'billing', name: 'invoice.created');
        self::assertSame('distributedEvent', $event['kind']);
        self::assertSame([['to orders', '/flow?service=orders']], $event['peers']);
        self::assertSame('Distributed event', $page->filter('[data-diagram-node][data-kind="distributedEvent"] .dn-kind')->text());
    }

    public function test_a_command_arriving_from_a_service_that_is_not_drawn_is_one_node_with_its_distributed_command_handler(): void
    {
        $page = $this->ordersAndBilling()->request('GET', '/flow?service=billing');

        $diagram = Diagram::fromPage($page);
        $handler = $this->only(diagram: $diagram, service: 'billing', name: 'invoice.create');
        self::assertSame('distributedCommandHandler', $handler['kind']);
        self::assertStringEndsWith('create', (string) $handler['secondary']);
        self::assertSame([], $handler['peers']);
        self::assertStringContainsString('sent by orders', (string) $handler['title']);
        self::assertSame('Distributed command handler', $page->filter('[data-diagram-node][data-kind="distributedCommandHandler"] .dn-kind')->text());
        self::assertSame([], array_values(array_filter(array_column($diagram->nodes, 'kind'), static fn (string $kind): bool => $kind === 'distributedCommand')));
    }

    public function test_an_event_arriving_from_a_service_that_is_not_drawn_is_one_node_with_its_distributed_event_handler(): void
    {
        $diagram = Diagram::fromPage($this->ordersAndBilling()->request('GET', '/flow?service=orders'));

        $handler = $this->only(diagram: $diagram, service: 'orders', name: 'invoice.created');
        self::assertSame('distributedEventHandler', $handler['kind']);
        self::assertStringEndsWith('whenInvoiceCreated', (string) $handler['secondary']);
        self::assertSame([], $handler['peers']);
        self::assertStringContainsString('published by billing', (string) $handler['title']);
        self::assertSame([], array_values(array_filter(array_column($diagram->nodes, 'kind'), static fn (string $kind): bool => $kind === 'distributedEvent')));
    }

    public function test_a_command_sent_to_a_drawn_service_points_straight_to_its_distributed_command_handler(): void
    {
        $diagram = Diagram::fromPage($this->ordersAndBilling()->request('GET', '/flow'));

        $handler = $this->only(diagram: $diagram, service: 'billing', name: 'invoice.create');
        self::assertSame('distributedCommandHandler', $handler['kind']);
        self::assertSame([], array_values(array_filter($diagram->nodes, static fn (array $node): bool => $node['service'] === 'orders' && $node['name'] === 'invoice.create')));
        self::assertTrue($diagram->hasEdge(fromService: 'orders', fromLabel: 'order.place', label: 'distributed command', toService: 'billing', toLabel: 'invoice.create', arrow: Diagram::THICK));
    }

    public function test_an_event_published_to_a_drawn_service_is_one_distributed_event_node_pointing_to_its_distributed_event_handlers(): void
    {
        $diagram = Diagram::fromPage($this->ordersAndBilling()->request('GET', '/flow'));

        $event = $this->only(diagram: $diagram, service: 'billing', name: 'invoice.created');
        self::assertSame('distributedEvent', $event['kind']);
        self::assertSame([], $event['peers']);
        self::assertSame([], array_values(array_filter($diagram->nodes, static fn (array $node): bool => $node['service'] === 'orders' && $node['name'] === 'invoice.created')));
        $handlers = array_values(array_filter($diagram->nodes, static fn (array $node): bool => $node['kind'] === 'distributedEventHandler'));
        self::assertCount(1, $handlers);
        self::assertStringEndsWith('whenInvoiceCreated', $handlers[0]['name']);
        self::assertNull($handlers[0]['secondary']);
        self::assertTrue($diagram->hasEdge(fromService: 'billing', fromLabel: 'invoice.created', label: 'distributed event', toService: 'orders', toLabel: 'whenInvoiceCreated', arrow: Diagram::THICK));
    }

    public function test_an_event_with_several_handlers_in_one_service_is_still_drawn_once(): void
    {
        $this->configurePulseWithServices('orders', 'billing');
        $client = $this->pulseWebClient();
        $this->pulseHavingHeardFrom($client, ['orders' => $this->ordersHandlingInvoiceCreatedTwice(), 'billing' => $this->billingCreatingInvoices()]);

        $both = Diagram::fromPage($client->request('GET', '/flow'));
        self::assertCount(1, array_filter($both->nodes, static fn (array $node): bool => $node['name'] === 'invoice.created'));
        self::assertTrue($both->hasEdge(fromService: 'billing', fromLabel: 'invoice.created', label: 'distributed event', toService: 'orders', toLabel: 'archive', arrow: Diagram::THICK));
        self::assertTrue($both->hasEdge(fromService: 'billing', fromLabel: 'invoice.created', label: 'distributed event', toService: 'orders', toLabel: 'notify', arrow: Diagram::THICK));

        $alone = Diagram::fromPage($client->request('GET', '/flow?service=orders'));
        $named = array_values(array_filter($alone->nodes, static fn (array $node): bool => $node['name'] === 'invoice.created'));
        self::assertSame(['distributedEventHandler', 'distributedEventHandler'], array_column($named, 'kind'));
        self::assertEqualsCanonicalizing(['archive', 'notify'], array_column($named, 'secondary'));
    }

    public function test_with_some_of_three_services_drawn_an_event_points_to_the_drawn_handler_and_links_to_the_service_that_is_not_drawn(): void
    {
        $this->configurePulseWithServices('orders', 'billing', 'shipping');
        $client = $this->pulseWebClient();
        $this->pulseHavingHeardFrom($client, [
            'orders' => $this->ordersHandlingInvoiceCreatedTwice(),
            'billing' => $this->billingCreatingInvoices(DistributedServiceMap::initialize()->withEventMapping($this->serviceChannels['orders'], ['invoice.*'])->withEventMapping($this->serviceChannels['shipping'], ['invoice.*'])),
            'shipping' => $this->shippingHandlingInvoiceCreatedAndCancelled(),
        ]);

        $publisherAndOne = Diagram::fromPage($client->request('GET', '/flow?services[]=billing&services[]=orders'));
        $event = $this->only(diagram: $publisherAndOne, service: 'billing', name: 'invoice.created');
        self::assertSame('distributedEvent', $event['kind']);
        self::assertSame([['to shipping', '/flow?service=shipping']], $event['peers']);
        self::assertTrue($publisherAndOne->hasEdge(fromService: 'billing', fromLabel: 'invoice.created', label: 'distributed event', toService: 'orders', toLabel: 'archive', arrow: Diagram::THICK));

        $receiversOnly = Diagram::fromPage($client->request('GET', '/flow?services[]=orders&services[]=shipping'));
        self::assertSame([], array_values(array_filter(array_column($receiversOnly->nodes, 'kind'), static fn (string $kind): bool => $kind === 'distributedEvent')));
        self::assertCount(2, array_filter($receiversOnly->nodes, static fn (array $node): bool => $node['service'] === 'orders' && $node['name'] === 'invoice.created' && $node['kind'] === 'distributedEventHandler'));
    }

    public function test_a_handler_of_several_distributed_events_lists_them_while_their_publisher_is_not_drawn(): void
    {
        $this->configurePulseWithServices('billing', 'shipping');
        $client = $this->pulseWebClient();
        $this->pulseHavingHeardFrom($client, ['billing' => $this->billingCreatingInvoices(DistributedServiceMap::initialize()->withEventMapping($this->serviceChannels['shipping'], ['invoice.*'])), 'shipping' => $this->shippingHandlingInvoiceCreatedAndCancelled()]);

        $alone = array_values(array_filter(Diagram::fromPage($client->request('GET', '/flow?service=shipping'))->nodes, static fn (array $node): bool => $node['kind'] === 'distributedEventHandler'));

        self::assertCount(1, $alone);
        self::assertStringEndsWith('track', $alone[0]['name']);
        self::assertNull($alone[0]['secondary']);
        self::assertSame('handles invoice.cancelled, invoice.created', $alone[0]['detail']);
    }

    public function test_a_distributed_command_handler_and_a_distributed_event_have_the_colour_of_their_message(): void
    {
        $page = $this->ordersAndBilling()->request('GET', '/flow');

        self::assertStringContainsString('dn-command', (string) $page->filter('[data-diagram-node][data-kind="distributedCommandHandler"]')->attr('class'));
        self::assertStringContainsString('dn-distributed dn-event', (string) $page->filter('[data-diagram-node][data-kind="distributedEvent"]')->attr('class'));
        self::assertStringContainsString('dn-handler', (string) $page->filter('[data-diagram-node][data-kind="distributedEventHandler"]')->attr('class'));
    }

    public function test_a_distributed_message_keeps_the_colour_of_its_own(): void
    {
        $this->configurePulseWithServices('orders', 'billing');
        $client = $this->pulseWebClient();
        $this->pulseHavingHeardFrom($client, ['orders' => $this->ordersSendingMessageToBilling(), 'billing' => $this->billingAnsweringPing()]);

        $plain = (string) $client->request('GET', '/flow')->filter('[data-diagram-node][data-kind="distributedMessage"]')->attr('class');

        self::assertStringContainsString('dn-distributed', $plain);
        self::assertStringNotContainsString('dn-command', $plain);
        self::assertStringNotContainsString('dn-event', $plain);
    }

    public function test_an_application_sending_a_plain_message_is_drawn_with_a_distributed_message_node_and_its_dashed_reply(): void
    {
        $this->configurePulseWithServices('orders', 'billing');
        $client = $this->pulseWebClient();
        $this->pulseHavingHeardFrom($client, ['orders' => $this->ordersSendingMessageToBilling(), 'billing' => $this->billingAnsweringPing()]);

        $diagram = Diagram::fromPage($client->request('GET', '/flow'));

        $received = $this->only(diagram: $diagram, service: 'billing', name: 'billing.ping');
        self::assertSame('distributedMessage', $received['kind']);
        self::assertSame([['from orders', '/flow?service=orders']], $received['peers']);
        self::assertTrue($diagram->hasEdge(fromService: 'orders', fromLabel: 'order.ping', label: 'distributed message', toService: 'billing', toLabel: 'billing.ping', arrow: Diagram::THICK));
        self::assertTrue($diagram->hasEdge(fromService: 'billing', fromLabel: 'billing.ping', label: '', toService: 'billing', toLabel: '::ping'));
        self::assertTrue($diagram->hasEdge(fromService: 'billing', fromLabel: '::ping', label: 'reply', toService: 'orders', toLabel: 'order.ping', arrow: Diagram::DASHED));
    }

    public function test_an_address_that_collapsed_a_service_draws_it_in_detail_and_says_what_replaced_collapsing(): void
    {
        $client = $this->ordersAndBilling();

        foreach (['/flow?collapse[]=billing', '/flow?collapse[]=ghost', '/flow?collapse=billing', '/flow?collapse[]=billing&focus=' . urlencode('orders:message:order.place'), '/flow?collapse[]=orders&focus=' . urlencode('billing:message:invoice.create')] as $address) {
            $page = $client->request('GET', $address);

            self::assertResponseIsSuccessful();
            self::assertSame([], array_values(array_filter(array_column(Diagram::fromPage($page)->nodes, 'kind'), fn (string $kind) => $kind === 'service')));
            self::assertSame('Services are no longer collapsed into one box here. Use the service overview to see one box per service, or choose the services to draw.', $page->filter('[data-collapse-retired]')->text());
        }
        self::assertGreaterThan(1, Diagram::fromPage($client->request('GET', '/flow?collapse[]=billing'))->nodesOf('billing'));
        self::assertCount(0, $client->request('GET', '/flow')->filter('[data-collapse-retired], [data-graph-collapse-line], [data-collapse]'));
    }

    public function test_following_a_class_while_an_unrelated_service_is_collapsed_answers_with_the_followed_path(): void
    {
        $this->configurePulseWithServices('ticketing', 'storefront');
        $client = $this->pulseWebClient();
        $concert = new #[Aggregate] class () {
            #[Identifier]
            public string $concertId = '';

            #[CommandHandler('concert.schedule')]
            public static function schedule(array $payload): static
            {
                return new static();
            }

            #[CommandHandler('concert.cancel')]
            public function cancel(array $payload): void
            {
            }
        };
        $this->pulseHavingHeardFrom($client, ['ticketing' => $this->distributedService(service: 'ticketing', handler: $concert, serviceMap: DistributedServiceMap::initialize()), 'storefront' => $this->serviceHandlingCommandX('storefront')]);
        $addresses = [
            'ticketing' => Diagram::fromPage($client->request('GET', '/flow?view=detail'))->boxes[0]['href'] . '&collapse[]=storefront',
            'storefront' => '/flow?' . http_build_query(['focus' => 'storefront:handler:x.handler', 'collapse' => ['ticketing']]),
        ];

        foreach ($addresses as $followed => $address) {
            $page = $client->request('GET', $address);

            self::assertResponseIsSuccessful();
            self::assertSame([$followed], Diagram::fromPage($page)->services);
            self::assertCount(1, $page->filter('[data-collapse-retired]'));
        }
    }

    public function test_an_address_collapsing_most_of_many_services_opens_the_detail_and_not_the_overview(): void
    {
        $others = ['svc01', 'svc02', 'svc03', 'svc04', 'svc05'];
        $this->configurePulseWithServices('orders', 'billing', ...$others);
        $client = $this->pulseWebClient();
        $services = ['orders' => $this->ordersSendingInvoiceCommandToBilling(), 'billing' => $this->billingCreatingInvoices()];
        foreach ($others as $other) {
            $services[$other] = $this->serviceHandlingCommandX($other);
        }
        $this->pulseHavingHeardFrom($client, $services);
        self::assertCount(1, $client->request('GET', '/flow')->filter('[data-flow-overview]'));

        $page = $client->request('GET', '/flow?' . http_build_query(['collapse' => [...$others, 'billing']]));

        self::assertResponseIsSuccessful();
        self::assertCount(0, $page->filter('[data-flow-overview]'));
        self::assertCount(1, $page->filter('[data-collapse-retired]'));
        self::assertGreaterThan(1, Diagram::fromPage($page)->nodesOf('orders'));
    }

    public function test_the_sentence_above_the_graph_says_which_services_are_drawn(): void
    {
        $client = $this->ordersAndBilling();

        self::assertSame('Showing: every service in detail', $client->request('GET', '/flow')->filter('[data-graph-state]')->text());
        self::assertSame('Showing: billing alone · show all services', $client->request('GET', '/flow?service=billing')->filter('[data-graph-state]')->text());
        self::assertSame('Showing: billing in detail · show all services', $client->request('GET', '/flow?services[]=billing')->filter('[data-graph-state]')->text());
        $followed = $client->request('GET', '/flow?service=billing&focus=' . urlencode('billing:message:invoice.create'));
        self::assertSame('Showing: the path through invoice.create, across billing and orders · show all services', $followed->filter('[data-graph-state]')->text());
        self::assertSame('The path you follow is drawn across every service it crosses; the services other than billing are greyed.', trim((string) preg_replace('/\s+/', ' ', $followed->filter('[data-scope-note]')->text())));
        $ofAnotherService = $client->request('GET', '/flow?service=billing&focus=' . urlencode('orders:message:order.place'));
        self::assertSame('The path you follow is drawn across every service it crosses; the services other than billing are greyed.', trim((string) preg_replace('/\s+/', ' ', $ofAnotherService->filter('[data-scope-note]')->text())));
    }

    public function test_a_service_of_the_overview_opens_the_view_of_that_service(): void
    {
        $page = $this->ordersAndBilling()->request('GET', '/flow?view=overview');

        self::assertCount(1, $page->filter('[data-flow-overview]'));
        self::assertSame(['/flow?service=orders', '/flow?service=billing'], array_values(array_column(Diagram::fromPage($page)->nodes, 'href')));
    }

    /**
     * @return array<string, mixed>
     */
    private function only(Diagram $diagram, string $service, string $name): array
    {
        $matching = array_values(array_filter($diagram->nodes, fn (array $node) => $node['service'] === $service && $node['name'] === $name));
        self::assertCount(1, $matching);

        return $matching[0];
    }

    private function ordersHandlingInvoiceCreatedTwice(): FlowTestSupport
    {
        $orders = new class () {
            #[Distributed]
            #[EventHandler('invoice.created', endpointId: 'invoice.created.archive')]
            public function archive(array $payload): void
            {
            }

            #[Distributed]
            #[EventHandler('invoice.created', endpointId: 'invoice.created.notify')]
            public function notify(array $payload): void
            {
            }
        };

        return $this->distributedService(service: 'orders', handler: $orders, serviceMap: DistributedServiceMap::initialize()->withEventMapping($this->serviceChannels['orders'], ['invoice.*']));
    }

    private function shippingHandlingInvoiceCreatedAndCancelled(): FlowTestSupport
    {
        $shipping = new class () {
            #[Distributed]
            #[EventHandler('invoice.cancelled')]
            #[EventHandler('invoice.created')]
            public function track(array $payload): void
            {
            }
        };

        return $this->distributedService(service: 'shipping', handler: $shipping, serviceMap: DistributedServiceMap::initialize());
    }

    private function ordersAndBilling(): KernelBrowser
    {
        $this->configurePulseWithServices('orders', 'billing');
        $client = $this->pulseWebClient();
        $this->pulseHavingHeardFrom($client, ['orders' => $this->ordersSendingInvoiceCommandToBilling(), 'billing' => $this->billingCreatingInvoices()]);

        return $client;
    }
}
