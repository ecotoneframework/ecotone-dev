<?php

declare(strict_types=1);

namespace App\Tests\Ui;

use App\Tests\Support\DistributedServicesTrait;
use App\Tests\Support\ReleasingWebTestCase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;

/**
 * @internal
 */
final class CoreViewFirstTest extends ReleasingWebTestCase
{
    use DistributedServicesTrait;

    public function test_the_flow_graph_follows_its_heading_with_one_bar_of_options_and_then_the_graph(): void
    {
        $page = $this->ordersAndBilling()->request('GET', '/flow');

        self::assertSame(['h1', 'view-bar', 'diagram'], array_slice($this->partsOf($page), 0, 3));
        self::assertCount(1, $page->filter('[data-view-bar]'));
    }

    public function test_the_options_of_the_flow_graph_sit_in_its_bar(): void
    {
        $bar = $this->ordersAndBilling()->request('GET', '/flow')->filter('[data-view-bar]');

        self::assertCount(1, $bar->filter('[data-view-services]'));
        self::assertCount(1, $bar->filter('[data-flow-find] input[name="find"]'));
        self::assertCount(1, $bar->filter('[data-show-channels]'));
        self::assertCount(1, $bar->filter('[data-show-queries]'));
        self::assertCount(1, $bar->filter('[data-view-more] [data-graph-goto]'));
        self::assertCount(1, $bar->filter('[data-view-active] [data-graph-state]'));
    }

    public function test_what_explains_the_flow_graph_comes_after_it(): void
    {
        $parts = $this->partsOf($this->ordersAndBilling()->request('GET', '/flow'));

        foreach (['verdict', 'reading', 'legend'] as $explanation) {
            self::assertGreaterThan(array_search('diagram', $parts, true), array_search($explanation, $parts, true), $explanation);
        }
    }

    public function test_a_chosen_service_a_followed_node_and_a_search_keep_the_graph_right_under_the_bar(): void
    {
        $client = $this->ordersAndBilling();

        foreach (['/flow?service=billing', '/flow?channels=show&queries=show', '/flow?focus=' . urlencode('billing:message:invoice.create'), '/flow?find=invoice'] as $address) {
            self::assertSame(['h1', 'view-bar', 'diagram'], array_slice($this->partsOf($client->request('GET', $address)), 0, 3), $address);
        }
    }

    /**
     * @return list<string>
     */
    private function partsOf(Crawler $page): array
    {
        return array_values(array_filter($page->filter('main > *')->each(static fn (Crawler $part): ?string => match (true) {
            $part->nodeName() === 'h1' => 'h1',
            $part->attr('data-view-bar') !== null => 'view-bar',
            $part->attr('data-diagram') !== null => 'diagram',
            $part->attr('data-verdict') !== null => 'verdict',
            $part->attr('data-flow-reading') !== null, $part->attr('data-catalogue-reading') !== null => 'reading',
            $part->attr('data-graph-legend') !== null => 'legend',
            $part->attr('aria-label') === 'Breadcrumb', $part->nodeName() === 'nav' => null,
            default => $part->nodeName() . '.' . $part->attr('class'),
        })));
    }

    private function ordersAndBilling(): KernelBrowser
    {
        $this->configurePulseWithServices('orders', 'billing');
        $client = $this->pulseWebClient();
        $this->pulseHavingHeardFrom($client, ['orders' => $this->ordersSendingInvoiceCommandToBilling(), 'billing' => $this->billingCreatingInvoices()]);

        return $client;
    }
}
