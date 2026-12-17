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

        self::assertSame(['h1', 'p.lead', 'view-bar', 'diagram'], array_slice($this->partsOf($page), 0, 4));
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

    public function test_the_bar_of_the_flow_graph_leads_to_comparing_its_versions(): void
    {
        $client = $this->ordersAndBilling();

        self::assertSame('/flow/compare', $client->request('GET', '/flow')->filter('[data-view-bar] [data-compare-flow]')->attr('href'));
        self::assertSame('/flow/compare?service=billing', $client->request('GET', '/flow?service=billing')->filter('[data-view-bar] [data-compare-flow]')->attr('href'));
    }

    public function test_the_service_overview_offers_channels_and_queries_on_the_detailed_graph(): void
    {
        $client = $this->ordersAndBilling();
        $more = $client->request('GET', '/flow?view=overview')->filter('[data-view-more]');

        $channels = $client->request('GET', (string) $more->filter('a[data-detail-channels]')->attr('href'));
        $queries = $client->request('GET', (string) $more->filter('a[data-detail-queries]')->attr('href'));

        self::assertStringContainsString('channels shown', $channels->filter('[data-graph-state]')->text());
        self::assertStringContainsString('queries shown', $queries->filter('[data-graph-state]')->text());
    }

    public function test_what_explains_the_flow_graph_comes_after_it(): void
    {
        $parts = $this->partsOf($this->ordersAndBilling()->request('GET', '/flow'));

        foreach (['verdict', 'reading', 'legend'] as $explanation) {
            self::assertGreaterThan(array_search('diagram', $parts, true), array_search($explanation, $parts, true));
        }
    }

    public function test_a_chosen_service_a_followed_node_and_a_search_keep_the_graph_right_under_the_bar(): void
    {
        $client = $this->ordersAndBilling();

        foreach (['/flow?service=billing', '/flow?channels=show&queries=show', '/flow?focus=' . urlencode('billing:message:invoice.create'), '/flow?find=invoice'] as $address) {
            self::assertSame(['h1', 'p.lead', 'view-bar', 'diagram'], array_slice($this->partsOf($client->request('GET', $address)), 0, 4));
        }
    }

    public function test_the_catalogue_follows_its_heading_with_one_bar_of_options_and_then_the_messages(): void
    {
        $page = $this->ordersAndBilling()->request('GET', '/catalogue');

        self::assertSame(['h1', 'p.lead', 'view-bar', 'core'], array_slice($this->partsOf($page), 0, 4));
        self::assertCount(1, $page->filter('[data-view-bar] [data-view-services]'));
        self::assertCount(1, $page->filter('[data-view-bar] [data-catalogue-search] input[name="q"]'));
        self::assertCount(1, $page->filter('[data-view-bar] [data-catalogue-kinds]'));
        $parts = $this->partsOf($page);
        self::assertGreaterThan(array_search('core', $parts, true), array_search('verdict', $parts, true));
        self::assertGreaterThan(array_search('core', $parts, true), array_search('reading', $parts, true));
    }

    public function test_the_traces_page_keeps_its_glossary_after_the_trace_search_and_a_calm_verdict_after_the_list(): void
    {
        $page = $this->ordersAndBilling()->request('GET', '/traces');

        self::assertCount(1, $page->filter('[data-view-bar] input[name="traceId"]'));
        $html = (string) $page->html();
        self::assertGreaterThan(strpos($html, 'data-view-bar'), strpos($html, 'data-concept-legend'));
        self::assertSame($page->filter('[data-verdict]')->attr('data-verdict') === 'ok', strpos($html, 'data-verdict=') > strpos($html, 'data-view-bar'));
    }

    public function test_the_failed_messages_page_follows_its_heading_with_one_bar_and_then_the_failed_messages(): void
    {
        $client = $this->ordersAndBilling();

        foreach (['/dead-letters', '/dead-letters?view=groups'] as $address) {
            $page = $client->request('GET', $address);

            self::assertSame(['h1', 'p.lead', 'view-bar'], array_slice($this->partsOf($page), 0, 3));
            $html = (string) $page->html();
            self::assertGreaterThan(strpos($html, 'data-dead-letter-core'), strpos($html, 'data-concept-legend'));
        }
        self::assertCount(1, $client->request('GET', '/dead-letters?view=groups')->filter('[data-view-bar] details[data-view-menu][data-more-filters]'));
    }

    public function test_the_service_map_and_the_catalogue_choose_services_with_the_menu_of_the_flow_graph(): void
    {
        $client = $this->ordersAndBilling();

        foreach (['/flow', '/catalogue', '/service-map'] as $address) {
            $page = $client->request('GET', $address);

            self::assertCount(1, $page->filter('[data-view-bar] details[data-view-services]'));
            self::assertCount(0, $page->filter('select[name="service"]'));
        }
    }

    public function test_a_snapshot_being_refreshed_is_said_below_the_view_and_a_service_that_stopped_answering_above_it(): void
    {
        $client = $this->ordersAndBilling();
        $this->advanceTimeBy(70);
        $client->request('GET', '/catalogue');

        foreach (['/flow' => 'data-diagram-view', '/catalogue' => 'data-catalogue-service=', '/service-map' => 'data-view-bar'] as $address => $view) {
            $html = (string) $client->request('GET', $address)->html();
            self::assertStringContainsString('because the service is waiting', $html);
            self::assertGreaterThan(strpos($html, $view), strpos($html, 'data-notice="stale"'));
        }
        $this->advanceTimeBy(20);

        foreach (['/flow' => 'data-diagram-view', '/catalogue' => 'data-catalogue-service=', '/service-map' => 'data-view-bar'] as $address => $view) {
            $html = (string) $client->request('GET', $address)->html();
            self::assertStringContainsString('because the service is unreachable', $html);
            self::assertLessThan(strpos($html, $view), strpos($html, 'data-notice="stale"'));
        }
    }

    public function test_a_notice_never_pushes_the_graph_that_is_opened_alone(): void
    {
        $client = $this->ordersAndBilling();
        $this->advanceTimeBy(70);
        $client->request('GET', '/flow/graph');
        $this->advanceTimeBy(20);

        $alone = $client->request('GET', '/flow/graph');

        self::assertNotNull($alone->filter('main > *')->first()->attr('data-diagram'));
        self::assertCount(2, $alone->filter('[data-graph-overlay] [data-notice="stale"]'));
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
            $part->attr('data-catalogue-service') !== null => 'core',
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
