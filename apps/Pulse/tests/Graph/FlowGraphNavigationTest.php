<?php

declare(strict_types=1);

namespace App\Tests\Graph;

use App\Tests\Support\Diagram;
use App\Tests\Support\DistributedServicesTrait;
use App\Tests\Support\ReleasingWebTestCase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;

/**
 * @internal
 */
final class FlowGraphNavigationTest extends ReleasingWebTestCase
{
    use DistributedServicesTrait;

    public function test_above_six_services_the_graph_opens_as_an_overview_with_a_node_per_service_and_the_distributed_edges_between_them(): void
    {
        $client = $this->fifteenServices();

        $crawler = $client->request('GET', '/flow');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-flow-overview]'));
        $diagram = Diagram::fromPage($crawler);
        self::assertSame([], $diagram->services);
        self::assertCount(15, $diagram->nodes);
        self::assertSame(['service'], array_values(array_unique(array_column($diagram->nodes, 'kind'))));
        self::assertCount(15, array_filter(array_keys($diagram->nodes), fn (string $id) => preg_match('/^s\d+$/', $id) === 1));
        $thick = array_column(array_filter($diagram->edges, fn (array $edge) => $edge['arrow'] === Diagram::THICK), 'label');
        self::assertNotEmpty(preg_grep('/^\d+ commands?$/', $thick));
        self::assertNotEmpty(preg_grep('/^\d+ events?$/', $thick));
    }

    public function test_an_overview_node_opens_the_graph_of_that_service_alone(): void
    {
        $client = $this->fifteenServices();

        $crawler = $client->request('GET', '/flow');

        $services = array_column(Diagram::fromPage($crawler)->nodes, 'href', 'name');
        self::assertSame('/flow?service=orders', $services['orders']);
        self::assertStringContainsString('Click a service to open its graph.', $crawler->filter('main')->text());
        $opened = $client->request('GET', $services['orders']);
        $diagram = Diagram::fromPage($opened);
        self::assertCount(0, $opened->filter('[data-flow-overview]'));
        self::assertSame(['orders'], $diagram->services);
        self::assertGreaterThan(1, $diagram->nodesOf('orders'));
    }

    public function test_the_overview_can_be_asked_for_with_fewer_services_and_the_detail_with_more(): void
    {
        $this->configurePulseWithServices('orders', 'billing');
        $client = $this->pulseWebClient();
        $this->pulseHavingHeardFrom($client, ['orders' => $this->ordersSendingInvoiceCommandToBilling(), 'billing' => $this->billingCreatingInvoices()]);

        $overview = $client->request('GET', '/flow?view=overview');
        $detail = $client->request('GET', '/flow');

        self::assertCount(1, $overview->filter('[data-flow-overview]'));
        self::assertSame([], Diagram::fromPage($overview)->services);
        self::assertCount(0, $detail->filter('[data-flow-overview]'));
        self::assertEqualsCanonicalizing(['orders', 'billing'], Diagram::fromPage($detail)->services);
    }

    public function test_node_labels_are_short_and_the_full_text_travels_with_the_graph_as_the_title(): void
    {
        $this->configurePulseWithServices('orders', 'billing');
        $client = $this->pulseWebClient();
        $this->pulseHavingHeardFrom($client, ['orders' => $this->ordersSendingInvoiceCommandToBilling(), 'billing' => $this->billingCreatingInvoices()]);

        $crawler = $client->request('GET', '/flow');

        $diagram = Diagram::fromPage($crawler);
        self::assertNotEmpty($diagram->nodes);
        foreach ($diagram->nodes as $node) {
            self::assertNotNull($node['title']);
            self::assertDoesNotMatchRegularExpression('#[/\\\\]#', $node['label']);
        }
        $handler = array_values(array_filter($diagram->nodes, fn (array $node) => str_contains((string) $node['title'], '::')));
        self::assertNotEmpty($handler);
        self::assertStringContainsString('class@anonymous', (string) $handler[0]['title']);
    }

    public function test_nodes_link_to_their_focus_and_the_legend_lists_each_service_with_its_dead_letters_and_traces(): void
    {
        $this->configurePulseWithServices('orders', 'billing');
        $client = $this->pulseWebClient();
        $this->pulseHavingHeardFrom($client, ['orders' => $this->ordersSendingInvoiceCommandToBilling(), 'billing' => $this->billingCreatingInvoices()]);

        $crawler = $client->request('GET', '/flow');

        $diagram = Diagram::fromPage($crawler);
        foreach ($diagram->nodes as $node) {
            self::assertStringStartsWith('/flow?focus=' . $node['service'] . ':', (string) $node['href']);
        }
        self::assertSame('/dead-letters?service=billing', $crawler->filter('[data-service-link="billing"] a[data-dead-letters]')->attr('href'));
        self::assertSame('/traces?service=billing', $crawler->filter('[data-service-link="billing"] a[data-traces]')->attr('href'));
        self::assertCount(3, $crawler->filter('[data-service-link="billing"] a.btn'));
    }

    public function test_the_legend_explains_the_colours_and_arrows(): void
    {
        $this->configurePulseWithServices('orders', 'billing');
        $client = $this->pulseWebClient();
        $this->pulseHavingHeardFrom($client, ['orders' => $this->ordersSendingInvoiceCommandToBilling(), 'billing' => $this->billingCreatingInvoices()]);

        $crawler = $client->request('GET', '/flow');

        foreach (['passed', 'pending', 'failed', 'asynchronous', 'inferred', 'crossed'] as $entry) {
            self::assertCount(1, $crawler->filter('[data-graph-legend] [data-legend="' . $entry . '"]'));
        }
    }

    public function test_the_legend_and_the_reading_guide_name_what_the_graph_draws(): void
    {
        $this->configurePulseWithServices('orders', 'billing');
        $client = $this->pulseWebClient();
        $this->pulseHavingHeardFrom($client, ['orders' => $this->ordersSendingInvoiceCommandToBilling(), 'billing' => $this->billingCreatingInvoices()]);

        $crawler = $client->request('GET', '/flow');

        self::assertSame(
            [
                'handler' => 'Command handler a command with the handler that takes it, in the colour of the command: the message on top, the handler below; a query and its handler are drawn the same way, in the colour of the query, after "Show queries"',
                'alone' => 'Event handler a handler drawn apart from its message, in grey: the handler of an event',
                'event' => 'Event says something happened; each of its handlers is a node of its own',
                'command' => 'Command a command that has no single handler here',
                'internal' => 'Internal handler a handler of the application itself that listens on a named channel: no Command, Event or Query Bus reaches it',
                'distributed' => 'Distributed command a command or event that crosses the Distributed Bus: a double border in its colour and a link to the service it goes to. An event is drawn once, in the service that publishes it; a plain message has a colour of its own',
                'distributed-handler' => 'Distributed event handler the handler that takes a Distributed Command or Distributed Event, with a double border; it carries the name of the message when the service that sends it is not drawn',
                'box' => 'Aggregate a box around the handlers an aggregate, saga, projection or class holds; its title follows the whole class',
                'channel' => 'Channel where an asynchronous message waits; channels and the Distributed Bus are drawn after "Show channels"',
            ],
            array_combine(
                $crawler->filter('[data-graph-legend] [data-legend-node]')->each(fn (Crawler $item) => (string) $item->attr('data-legend-node')),
                $crawler->filter('[data-graph-legend] [data-legend-node]')->each(fn (Crawler $item) => trim((string) preg_replace('/\s+/', ' ', $item->text()))),
            ),
        );
        self::assertCount(1, $crawler->filter('[data-graph-legend] [data-legend-node="distributed"] .kind-command'));
        self::assertStringContainsString('9 kinds of node, 4 kinds of arrow, 4 trace marks', $crawler->filter('[data-graph-legend]')->text());
        $reading = trim((string) preg_replace('/\s+/', ' ', $crawler->filter('details[data-flow-reading]')->text()));
        self::assertStringContainsString('is drawn in one node with the handler that takes it', $reading);
        self::assertStringContainsString('A thick arrow marked async runs over an asynchronous channel, named when you hover it', $reading);
        self::assertStringContainsString('are not drawn until you press "Show channels"', $reading);
        $thickArrow = trim((string) preg_replace('/\s+/', ' ', $crawler->filter('[data-graph-legend] [data-legend="asynchronous"]')->text()));
        self::assertStringContainsString('"Show channels" on the flow graph draws the channel as a node', $thickArrow);
        self::assertStringNotContainsString('Fold asynchronous channels', $thickArrow);
    }

    private function fifteenServices(): KernelBrowser
    {
        $others = [];
        for ($index = 1; $index <= 13; ++$index) {
            $others[sprintf('svc%02d', $index)] = null;
        }
        $this->configurePulseWithServices('orders', 'billing', ...array_keys($others));
        $client = $this->pulseWebClient();
        $services = ['orders' => $this->ordersSendingInvoiceCommandToBilling(), 'billing' => $this->billingCreatingInvoices()];
        foreach (array_keys($others) as $name) {
            $services[$name] = $this->serviceHandlingCommandX($name);
        }
        $this->pulseHavingHeardFrom($client, $services);

        return $client;
    }
}
