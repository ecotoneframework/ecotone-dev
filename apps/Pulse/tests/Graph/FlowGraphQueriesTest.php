<?php

declare(strict_types=1);

namespace App\Tests\Graph;

use App\Tests\Support\Diagram;
use App\Tests\Support\DistributedServicesTrait;
use App\Tests\Support\ReleasingWebTestCase;
use Ecotone\Api\Attribute\Aggregate;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Identifier;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\ExtensionObject\DistributedServiceMap;
use Ecotone\Api\Gateway\QueryBus;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;

/**
 * @internal
 */
final class FlowGraphQueriesTest extends ReleasingWebTestCase
{
    use DistributedServicesTrait;

    public function test_without_a_parameter_no_query_and_no_query_handler_is_drawn(): void
    {
        $diagram = Diagram::fromPage($this->shop()->request('GET', '/flow'));

        self::assertSame(['order.cancel', 'order.place'], $this->namesOf($diagram));
        self::assertSame([], array_values(array_filter($diagram->edges, fn (array $edge) => ! isset($diagram->nodes[$edge['from']], $diagram->nodes[$edge['to']]))));
    }

    public function test_show_queries_draws_the_queries_with_their_handlers_and_hide_queries_takes_them_away(): void
    {
        $client = $this->shop();

        $hidden = $client->request('GET', '/flow');
        self::assertSame('/flow?queries=show', $hidden->filter('[data-show-queries]')->attr('href'));
        self::assertCount(0, $hidden->filter('[data-hide-queries]'));

        $shown = $client->request('GET', '/flow?queries=show');
        $diagram = Diagram::fromPage($shown);
        self::assertSame(['order.cancel', 'order.find', 'order.place'], $this->namesOf($diagram));
        self::assertTrue($diagram->hasEdge(fromService: 'shop', fromLabel: 'order.place', label: 'sends', toService: 'shop', toLabel: 'order.find'));
        self::assertSame('/flow', $shown->filter('[data-hide-queries]')->attr('href'));
        self::assertStringContainsString('queries shown', $shown->filter('[data-graph-state]')->text());
        self::assertSame('/flow', $shown->filter('[data-graph-state-undo="queries"]')->attr('href'));
    }

    public function test_a_box_lists_its_query_handlers_only_while_queries_are_shown(): void
    {
        $client = $this->shop();

        self::assertSame(['cancel', 'place'], $this->handlersInBoxes($client->request('GET', '/flow')));
        self::assertSame(['cancel', 'find', 'place'], $this->handlersInBoxes($client->request('GET', '/flow?queries=show')));
    }

    public function test_following_a_node_keeps_the_queries_shown(): void
    {
        $client = $this->shop();
        $place = array_values(array_filter(Diagram::fromPage($client->request('GET', '/flow?queries=show'))->nodes, fn (array $node) => $node['name'] === 'order.place'))[0];

        $followed = $client->request('GET', (string) $place['href']);

        self::assertSame('show', $client->getRequest()->query->getString('queries'));
        self::assertContains('order.find', $this->namesOf(Diagram::fromPage($followed)));
        self::assertContains('order.find', $followed->filter('[data-focus-steps] a')->each(fn (Crawler $link) => $link->text()));
    }

    public function test_following_a_node_without_queries_leaves_them_out_of_the_graph_and_of_the_steps(): void
    {
        $client = $this->shop();
        $place = array_values(array_filter(Diagram::fromPage($client->request('GET', '/flow'))->nodes, fn (array $node) => $node['name'] === 'order.place'))[0];

        $followed = $client->request('GET', (string) $place['href']);

        self::assertNotContains('order.find', $this->namesOf(Diagram::fromPage($followed)));
        self::assertNotContains('order.find', $followed->filter('[data-focus-steps] a')->each(fn (Crawler $link) => $link->text()));
    }

    public function test_following_a_query_draws_it_with_the_other_queries(): void
    {
        $page = $this->shop()->request('GET', '/flow?focus=' . urlencode('shop:message:order.find'));

        self::assertResponseIsSuccessful();
        self::assertContains('order.find', $this->namesOf(Diagram::fromPage($page)));
        self::assertStringContainsString('queries shown, because a query is followed', $page->filter('[data-graph-state]')->text());
    }

    public function test_following_a_class_that_handles_only_queries_draws_them_and_says_why(): void
    {
        $this->configurePulseWithServices('shop');
        $client = $this->pulseWebClient();
        $finder = new class () {
            #[QueryHandler('stock.level', endpointId: 'stock.level.handler')]
            public function level(array $payload): int
            {
                return 0;
            }

            #[QueryHandler('stock.reserved', endpointId: 'stock.reserved.handler')]
            public function reserved(array $payload): int
            {
                return 0;
            }
        };
        $this->pulseHavingHeardFrom($client, ['shop' => $this->distributedService(service: 'shop', handler: $finder, serviceMap: DistributedServiceMap::initialize())]);

        $page = $client->request('GET', '/flow?' . http_build_query(['focus' => 'shop:class:' . $finder::class]));

        self::assertResponseIsSuccessful();
        self::assertSame(['stock.level', 'stock.reserved'], $this->namesOf(Diagram::fromPage($page)));
        self::assertStringContainsString('queries shown, because the followed class handles only queries', $page->filter('[data-graph-state]')->text());
        self::assertCount(0, $page->filter('[data-hide-queries]'));
    }

    public function test_following_an_aggregate_that_handles_only_queries_draws_them_and_says_why(): void
    {
        $this->configurePulseWithServices('shop');
        $client = $this->pulseWebClient();
        $stock = new #[Aggregate] class () {
            #[Identifier]
            public string $stockId = '';

            #[QueryHandler('stock.level')]
            public function level(): int
            {
                return 0;
            }

            #[QueryHandler('stock.reserved')]
            public function reserved(): int
            {
                return 0;
            }
        };
        $this->pulseHavingHeardFrom($client, ['shop' => $this->distributedService(service: 'shop', handler: $stock, serviceMap: DistributedServiceMap::initialize())]);

        $page = $client->request('GET', '/flow?' . http_build_query(['focus' => 'shop:class:' . $stock::class]));

        self::assertResponseIsSuccessful();
        self::assertSame(['stock.level', 'stock.reserved'], $this->namesOf(Diagram::fromPage($page)));
        self::assertCount(1, Diagram::fromPage($page)->boxes);
        self::assertStringContainsString('queries shown, because the followed class handles only queries', $page->filter('[data-graph-state]')->text());
    }

    public function test_the_graph_alone_keeps_the_queries_shown(): void
    {
        $client = $this->shop();

        self::assertSame('/flow/graph?queries=show', $client->request('GET', '/flow?queries=show')->filter('[data-graph-alone]')->attr('href'));
        $alone = $client->request('GET', '/flow/graph?queries=show');
        self::assertContains('order.find', $this->namesOf(Diagram::fromPage($alone)));
        self::assertSame('/flow/graph', $alone->filter('[data-hide-queries]')->attr('href'));
    }

    public function test_asking_for_queries_with_anything_but_show_is_refused_naming_how_they_are_shown_and_hidden(): void
    {
        $client = $this->shop();

        $client->request('GET', '/flow?queries=hide');

        self::assertResponseStatusCodeSame(404);
        self::assertStringContainsString('Cannot draw queries &quot;hide&quot;: queries and their handlers are hidden unless the address says queries=show. Use queries=show to draw them, or remove the queries parameter to keep them hidden.', (string) $client->getResponse()->getContent());
    }

    /**
     * @return list<string>
     */
    private function namesOf(Diagram $diagram): array
    {
        $names = array_values(array_column($diagram->nodes, 'name'));
        sort($names);

        return $names;
    }

    /**
     * @return list<string>
     */
    private function handlersInBoxes(Crawler $page): array
    {
        $handlers = array_values(array_filter(array_map(fn (array $node) => $node['box'] === null ? null : $node['secondary'], Diagram::fromPage($page)->nodes)));
        sort($handlers);

        return $handlers;
    }

    private function shop(): KernelBrowser
    {
        $this->configurePulseWithServices('shop');
        $client = $this->pulseWebClient();
        $handlers = new class () {
            #[CommandHandler('order.place', endpointId: 'order.place.handler')]
            public function place(array $payload, QueryBus $queryBus): void
            {
                $queryBus->sendWithRouting('order.find', $payload);
            }

            #[CommandHandler('order.cancel', endpointId: 'order.cancel.handler')]
            public function cancel(array $payload): void
            {
            }

            #[QueryHandler('order.find', endpointId: 'order.find.handler')]
            public function find(array $payload): array
            {
                return [];
            }
        };
        $this->pulseHavingHeardFrom($client, ['shop' => $this->distributedService(service: 'shop', handler: $handlers, serviceMap: DistributedServiceMap::initialize())]);

        return $client;
    }
}
