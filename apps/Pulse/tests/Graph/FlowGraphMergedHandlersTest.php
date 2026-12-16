<?php

declare(strict_types=1);

namespace App\Tests\Graph;

use App\Tests\Support\Diagram;
use App\Tests\Support\DistributedServicesTrait;
use App\Tests\Support\ReleasingWebTestCase;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\ExtensionObject\DistributedServiceMap;
use Ecotone\Api\Gateway\EventBus;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;

/**
 * @internal
 */
final class FlowGraphMergedHandlersTest extends ReleasingWebTestCase
{
    use DistributedServicesTrait;

    public function test_a_command_and_its_handler_are_one_node_with_the_command_on_top_and_the_handler_below(): void
    {
        $diagram = Diagram::fromPage($this->shop()->request('GET', '/flow'));

        $place = $this->only($diagram, 'order.place');
        self::assertSame('commandHandler', $place['kind']);
        self::assertSame('order.place', $place['name']);
        self::assertSame('place', $place['secondary']);
        self::assertSame('class@anonymous', $place['box']);
    }

    public function test_a_query_and_its_handler_are_one_node(): void
    {
        $diagram = Diagram::fromPage($this->shop()->request('GET', '/flow?queries=show'));

        $find = $this->only($diagram, 'order.find');
        self::assertSame('queryHandler', $find['kind']);
        self::assertSame('find', $find['secondary']);
    }

    public function test_a_merged_node_has_the_colour_of_its_message_and_a_handler_alone_keeps_the_handler_colour(): void
    {
        $page = $this->shop()->request('GET', '/flow?queries=show');

        $coloured = fn (string $label): string => (string) $page->filter('[data-diagram-node]')->reduce(fn (Crawler $node): bool => $node->filter('[data-diagram-label]')->text() === $label)->attr('class');
        self::assertStringContainsString('dn-command', $coloured('order.place'));
        self::assertStringNotContainsString('dn-handler', $coloured('order.place'));
        self::assertStringContainsString('dn-query', $coloured('order.find'));
        self::assertStringContainsString('dn-event', $coloured('order.placed'));
        self::assertCount(2, $page->filter('[data-diagram-node][data-kind="eventHandler"].dn-handler'));
        self::assertCount(1, $page->filter('[data-graph-legend] [data-legend-node="handler"] .kind-command'));
    }

    public function test_an_event_stays_a_node_of_its_own_pointing_at_each_of_its_handlers(): void
    {
        $diagram = Diagram::fromPage($this->shop()->request('GET', '/flow'));

        self::assertSame('event', $this->only($diagram, 'order.placed')['kind']);
        self::assertTrue($diagram->hasEdge(fromService: 'shop', fromLabel: 'order.place', label: 'emits', toService: 'shop', toLabel: 'order.placed'));
        self::assertTrue($diagram->hasEdge(fromService: 'shop', fromLabel: 'order.placed', label: '', toService: 'shop', toLabel: '::notify'));
        self::assertTrue($diagram->hasEdge(fromService: 'shop', fromLabel: 'order.placed', label: '', toService: 'shop', toLabel: '::audit'));
    }

    public function test_a_command_sent_to_a_service_that_is_not_drawn_stays_a_node_of_its_own(): void
    {
        $this->configurePulseWithServices('orders', 'billing');
        $client = $this->pulseWebClient();
        $this->pulseHavingHeardFrom($client, ['orders' => $this->ordersSendingInvoiceCommandToBilling(), 'billing' => $this->billingCreatingInvoices()]);

        $diagram = Diagram::fromPage($client->request('GET', '/flow?service=orders'));

        $sent = array_values(array_filter($diagram->nodes, fn (array $node) => $node['service'] === 'orders' && $node['name'] === 'invoice.create'));
        self::assertSame(['distributedCommand'], array_column($sent, 'kind'));
        self::assertTrue($diagram->hasEdge(fromService: 'orders', fromLabel: 'order.place', label: 'sends', toService: 'orders', toLabel: 'invoice.create'));
    }

    public function test_clicking_the_merged_node_follows_its_handler(): void
    {
        $client = $this->shop();
        $place = $this->only(Diagram::fromPage($client->request('GET', '/flow')), 'order.place');

        $followed = $client->request('GET', (string) $place['href']);

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('class@anonymous::place', $followed->filter('[data-focus] h2')->text());
        self::assertSame(['order.place'], array_map(fn (string $id) => Diagram::fromPage($followed)->nodes[$id]['name'], Diagram::fromPage($followed)->focused()));
    }

    public function test_a_merged_handler_running_on_a_channel_that_is_not_drawn_names_the_channel_on_the_node(): void
    {
        $this->configurePulseWithServices('shipping');
        $client = $this->pulseWebClient();
        $this->pulseHavingHeardFrom($client, ['shipping' => $this->serviceHandlingAsynchronousCommand('shipping')]);

        $diagram = Diagram::fromPage($client->request('GET', '/flow'));

        self::assertSame('slow_work', $this->only($diagram, 'work.do')['async']);
    }

    /**
     * @return array<string, mixed>
     */
    private function only(Diagram $diagram, string $name): array
    {
        $matching = array_values(array_filter($diagram->nodes, fn (array $node) => $node['name'] === $name));
        self::assertCount(1, $matching);

        return $matching[0];
    }

    private function shop(): KernelBrowser
    {
        $this->configurePulseWithServices('shop');
        $client = $this->pulseWebClient();
        $handlers = new class () {
            #[CommandHandler('order.place', endpointId: 'order.place.handler')]
            public function place(array $payload, EventBus $eventBus): void
            {
                $eventBus->publishWithRouting('order.placed', $payload);
            }

            #[QueryHandler('order.find', endpointId: 'order.find.handler')]
            public function find(array $payload): array
            {
                return [];
            }

            #[EventHandler('order.placed', endpointId: 'order.placed.notify')]
            public function notify(array $payload): void
            {
            }

            #[EventHandler('order.placed', endpointId: 'order.placed.audit')]
            public function audit(array $payload): void
            {
            }
        };
        $this->pulseHavingHeardFrom($client, ['shop' => $this->distributedService(service: 'shop', handler: $handlers, serviceMap: DistributedServiceMap::initialize())]);

        return $client;
    }
}
