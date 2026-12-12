<?php

declare(strict_types=1);

namespace App\Tests\Graph;

use App\Tests\Support\Diagram;
use App\Tests\Support\DistributedServicesTrait;
use App\Tests\Support\ReleasingWebTestCase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * @internal
 */
final class FlowGraphAloneTest extends ReleasingWebTestCase
{
    use DistributedServicesTrait;

    public function test_the_flow_graph_links_to_itself_alone_in_a_new_tab_keeping_what_is_shown(): void
    {
        $client = $this->ordersAndBilling();

        $link = $client->request('GET', '/flow?services[]=billing&channels=show')->filter('[data-graph-alone]');

        self::assertSame('_blank', $link->attr('target'));
        self::assertSame('/flow/graph?services%5B0%5D=billing&channels=show', $link->attr('href'));
    }

    public function test_the_graph_alone_draws_the_same_graph_without_the_rest_of_pulse(): void
    {
        $client = $this->ordersAndBilling();
        $within = Diagram::fromPage($client->request('GET', '/flow?services[]=billing&channels=show'));

        $alone = $client->request('GET', '/flow/graph?services[]=billing&channels=show');

        self::assertResponseIsSuccessful();
        self::assertSame(array_column($within->nodes, 'label'), array_column(Diagram::fromPage($alone)->nodes, 'label'));
        self::assertSame($within->edges, Diagram::fromPage($alone)->edges);
        self::assertCount(0, $alone->filter('.topbar, nav, [data-flow-find], [data-graph-legend], [data-flow-services]'));
        self::assertSame('/flow?services%5B0%5D=billing&channels=show', $alone->filter('[data-graph-in-pulse]')->attr('href'));
    }

    public function test_the_graph_alone_keeps_the_followed_node_and_its_nodes_stay_in_the_tab(): void
    {
        $client = $this->ordersAndBilling();
        $create = array_values(array_filter(Diagram::fromPage($client->request('GET', '/flow/graph'))->nodes, fn (array $node) => str_contains($node['label'], '::create')))[0];

        self::assertStringStartsWith('/flow/graph?focus=billing', (string) $create['href']);
        $followed = $client->request('GET', (string) $create['href']);

        self::assertResponseIsSuccessful();
        self::assertCount(1, Diagram::fromPage($followed)->focused());
        self::assertStringContainsString('the path through', $followed->filter('[data-graph-state]')->text());
        self::assertStringStartsWith('/flow?focus=billing', (string) $followed->filter('[data-graph-in-pulse]')->attr('href'));
    }

    public function test_the_graph_alone_keeps_the_highlighted_trace_in_its_address(): void
    {
        $client = $this->ordersAndBilling();

        $link = $client->request('GET', '/flow?trace=0af7651916cd43dd8448eb211c80319c')->filter('[data-graph-alone]');

        self::assertSame('/flow/graph?trace=0af7651916cd43dd8448eb211c80319c', $link->attr('href'));
    }

    private function ordersAndBilling(): KernelBrowser
    {
        $this->configurePulseWithServices('orders', 'billing');
        $client = $this->pulseWebClient();
        $this->pulseHavingHeardFrom($client, ['orders' => $this->ordersSendingInvoiceCommandToBilling(), 'billing' => $this->billingCreatingInvoices()]);

        return $client;
    }
}
