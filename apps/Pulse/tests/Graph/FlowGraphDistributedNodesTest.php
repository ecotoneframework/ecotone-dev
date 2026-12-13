<?php

declare(strict_types=1);

namespace App\Tests\Graph;

use App\Tests\Support\Diagram;
use App\Tests\Support\DistributedServicesTrait;
use App\Tests\Support\ReleasingWebTestCase;
use Ecotone\Api\Attribute\Aggregate;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Identifier;
use Ecotone\Api\ExtensionObject\DistributedServiceMap;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;

/**
 * @internal
 */
final class FlowGraphDistributedNodesTest extends ReleasingWebTestCase
{
    use DistributedServicesTrait;

    public function test_a_command_arriving_from_another_service_is_a_distributed_command_node_linking_to_the_service_it_comes_from(): void
    {
        $diagram = Diagram::fromPage($this->ordersAndBilling()->request('GET', '/flow'));

        $received = $this->only(diagram: $diagram, service: 'billing', name: 'invoice.create');
        self::assertSame('distributedCommand', $received['kind']);
        self::assertSame([['from orders', '/flow?service=orders']], $received['peers']);
        self::assertTrue($diagram->hasEdge(fromService: 'billing', fromLabel: 'invoice.create', label: '', toService: 'billing', toLabel: '::create'));
    }

    public function test_the_handler_of_a_distributed_command_is_drawn_alone_in_the_handler_colour(): void
    {
        $page = $this->ordersAndBilling()->request('GET', '/flow');

        $create = $page->filter('[data-diagram-node][data-kind="commandHandler"]')->reduce(fn (Crawler $node): bool => str_ends_with($node->filter('[data-diagram-label]')->text(), '::create'));
        self::assertCount(1, $create);
        self::assertStringContainsString('dn-handler', (string) $create->attr('class'));
        self::assertStringNotContainsString('dn-command', (string) $create->attr('class'));
    }

    public function test_an_event_arriving_from_another_service_is_a_distributed_event_node_linking_to_the_service_it_comes_from(): void
    {
        $diagram = Diagram::fromPage($this->ordersAndBilling()->request('GET', '/flow'));

        $received = $this->only(diagram: $diagram, service: 'orders', name: 'invoice.created');
        self::assertSame('distributedEvent', $received['kind']);
        self::assertSame([['from billing', '/flow?service=billing']], $received['peers']);
    }

    public function test_a_distributed_command_and_a_distributed_event_have_the_colour_of_their_message(): void
    {
        $page = $this->ordersAndBilling()->request('GET', '/flow');

        self::assertStringContainsString('dn-distributed dn-command', (string) $page->filter('[data-diagram-node][data-kind="distributedCommand"]')->attr('class'));
        self::assertStringContainsString('dn-distributed dn-event', (string) $page->filter('[data-diagram-node][data-kind="distributedEvent"]')->attr('class'));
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

    public function test_a_message_sent_to_another_service_links_to_the_service_it_goes_to(): void
    {
        $diagram = Diagram::fromPage($this->ordersAndBilling()->request('GET', '/flow'));

        self::assertSame([['to billing', '/flow?service=billing']], $this->only(diagram: $diagram, service: 'orders', name: 'invoice.create')['peers']);
        self::assertSame([['to orders', '/flow?service=orders']], $this->only(diagram: $diagram, service: 'billing', name: 'invoice.created')['peers']);
    }

    public function test_the_view_of_one_service_draws_that_service_alone_with_the_messages_of_other_services_as_distributed_nodes(): void
    {
        $page = $this->ordersAndBilling()->request('GET', '/flow?service=billing');

        $diagram = Diagram::fromPage($page);
        self::assertSame(['billing'], $diagram->services);
        self::assertSame([], array_values(array_filter(array_column($diagram->nodes, 'kind'), fn (string $kind) => $kind === 'service')));
        self::assertSame([['from orders', '/flow?service=orders']], $this->only(diagram: $diagram, service: 'billing', name: 'invoice.create')['peers']);
        self::assertSame('Showing billing alone. A message of another service is drawn as a Distributed Command or Distributed Event that links to the service it comes from or goes to: orders. Show all services', trim((string) preg_replace('/\s+/', ' ', $page->filter('[data-scope-note]')->text())));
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
            self::assertSame('Services are no longer collapsed into one box here. Use the service overview to see one box per service, or tick the services to draw.', $page->filter('[data-collapse-retired]')->text());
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
        self::assertSame('Showing: billing alone', $client->request('GET', '/flow?service=billing')->filter('[data-graph-state]')->text());
        self::assertSame('Showing: billing in detail', $client->request('GET', '/flow?services[]=billing')->filter('[data-graph-state]')->text());
        $followed = $client->request('GET', '/flow?service=billing&focus=' . urlencode('billing:message:invoice.create'));
        self::assertSame('Showing: the path through invoice.create, across billing and orders', $followed->filter('[data-graph-state]')->text());
        self::assertSame('The path you follow is drawn across every service it crosses; the services other than billing are greyed. Show all services', trim((string) preg_replace('/\s+/', ' ', $followed->filter('[data-scope-note]')->text())));
        $ofAnotherService = $client->request('GET', '/flow?service=billing&focus=' . urlencode('orders:message:order.place'));
        self::assertSame('The path you follow is drawn across every service it crosses; the services other than billing are greyed. Show all services', trim((string) preg_replace('/\s+/', ' ', $ofAnotherService->filter('[data-scope-note]')->text())));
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

    private function ordersAndBilling(): KernelBrowser
    {
        $this->configurePulseWithServices('orders', 'billing');
        $client = $this->pulseWebClient();
        $this->pulseHavingHeardFrom($client, ['orders' => $this->ordersSendingInvoiceCommandToBilling(), 'billing' => $this->billingCreatingInvoices()]);

        return $client;
    }
}
