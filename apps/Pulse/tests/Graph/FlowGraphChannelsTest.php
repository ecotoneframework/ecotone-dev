<?php

declare(strict_types=1);

namespace App\Tests\Graph;

use App\Tests\Support\Diagram;
use App\Tests\Support\DistributedServicesTrait;
use App\Tests\Support\ReleasingWebTestCase;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\InternalHandler;
use Ecotone\Api\ExtensionObject\DistributedServiceMap;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\Gateway\EventBus;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;

/**
 * @internal
 */
final class FlowGraphChannelsTest extends ReleasingWebTestCase
{
    use DistributedServicesTrait;

    public function test_without_a_parameter_no_channel_and_no_distributed_bus_is_drawn(): void
    {
        $diagram = Diagram::fromPage($this->warehouse()->request('GET', '/flow'));

        self::assertSame([], array_values(array_filter(array_column($diagram->nodes, 'kind'), fn (string $kind) => in_array($kind, ['channel', 'distributedBus'], true))));
        self::assertNotEmpty($diagram->nodes);
    }

    public function test_show_channels_draws_the_channels_and_the_distributed_bus_and_hide_channels_takes_them_away(): void
    {
        $client = $this->warehouse();

        $hidden = $client->request('GET', '/flow');
        self::assertSame('/flow?channels=show', $hidden->filter('[data-show-channels]')->attr('href'));
        self::assertCount(0, $hidden->filter('[data-hide-channels]'));

        $shown = $client->request('GET', '/flow?channels=show');
        self::assertSame([], array_diff(['Channel packing', 'Channel parcel.label', 'Distributed Bus'], $this->labelsOfKinds($shown, ['channel', 'distributedBus'])));
        self::assertSame('/flow', $shown->filter('[data-hide-channels]')->attr('href'));
        self::assertStringContainsString('channels shown', $shown->filter('[data-graph-state]')->text());
        self::assertSame('/flow', $shown->filter('[data-graph-state-undo="channels"]')->attr('href'));
    }

    public function test_a_message_handled_on_an_asynchronous_channel_reaches_its_handler_by_a_thick_arrow_marked_async_that_names_the_channel(): void
    {
        $diagram = Diagram::fromPage($this->warehouse()->request('GET', '/flow'));

        $edge = $diagram->edgeBetween(fromService: 'warehouse', fromLabel: 'parcel.packed', toService: 'warehouse', toLabel: '::notify');
        self::assertSame(['async', Diagram::THICK, 'packing'], [$edge['label'], $edge['arrow'], $edge['via']]);
    }

    public function test_handlers_joined_by_a_channel_are_connected_handler_to_handler_naming_the_channel(): void
    {
        $diagram = Diagram::fromPage($this->warehouse()->request('GET', '/flow'));

        $edge = $diagram->edgeBetween(fromService: 'warehouse', fromLabel: 'parcel.pack', toService: 'warehouse', toLabel: '::label');
        self::assertSame(['', Diagram::SOLID, 'parcel.label'], [$edge['label'], $edge['arrow'], $edge['via']]);
    }

    public function test_an_address_that_folded_channels_still_answers_with_the_channels_hidden(): void
    {
        $page = $this->warehouse()->request('GET', '/flow?fold=channels');

        self::assertResponseIsSuccessful();
        self::assertSame([], $this->labelsOfKinds($page, ['channel', 'distributedBus']));
        self::assertSame('/flow?channels=show', $page->filter('[data-show-channels]')->attr('href'));
    }

    public function test_following_a_channel_draws_it_with_the_other_channels(): void
    {
        $page = $this->warehouse()->request('GET', '/flow?focus=' . urlencode('warehouse:channel:packing'));

        self::assertResponseIsSuccessful();
        self::assertContains('Channel packing', $this->labelsOfKinds($page, ['channel']));
    }

    public function test_the_steps_of_a_followed_node_leave_out_the_channels_that_are_not_drawn(): void
    {
        $client = $this->warehouse();

        $notify = array_values(array_filter(Diagram::fromPage($client->request('GET', '/flow'))->nodes, fn (array $node) => str_contains($node['label'], '::notify')))[0];

        $hidden = $client->request('GET', (string) $notify['href']);
        $shown = $client->request('GET', $notify['href'] . '&channels=show');

        self::assertNotContains('packing', $hidden->filter('[data-focus-steps] a')->each(fn (Crawler $link) => $link->text()));
        self::assertContains('packing', $shown->filter('[data-focus-steps] a')->each(fn (Crawler $link) => $link->text()));
        self::assertSame('show', $shown->filter('[data-focus-steps] a')->each(fn (Crawler $link) => $this->queryOf((string) $link->attr('href'))['channels'] ?? null)[0]);
    }

    /**
     * @return array<string, mixed>
     */
    private function queryOf(string $address): array
    {
        parse_str((string) parse_url($address, PHP_URL_QUERY), $query);

        return $query;
    }

    /**
     * @param list<string> $kinds
     * @return list<string>
     */
    private function labelsOfKinds(Crawler $page, array $kinds): array
    {
        $labels = array_values(array_column(array_filter(Diagram::fromPage($page)->nodes, fn (array $node) => in_array($node['kind'], $kinds, true)), 'label'));
        sort($labels);

        return $labels;
    }

    private function warehouse(): KernelBrowser
    {
        $this->configurePulseWithServices('warehouse', 'billing');
        $client = $this->pulseWebClient();
        $handlers = new class () {
            #[CommandHandler('parcel.pack', endpointId: 'parcel.pack.handler', outputChannelName: 'parcel.label')]
            public function pack(array $payload, EventBus $eventBus): array
            {
                $eventBus->publishWithRouting('parcel.packed', $payload);

                return $payload;
            }

            #[InternalHandler('parcel.label', endpointId: 'parcel.label.handler')]
            public function label(array $payload): void
            {
            }

            #[Asynchronous('packing')]
            #[EventHandler('parcel.packed', endpointId: 'parcel.packed.notify')]
            public function notify(array $payload): void
            {
            }
        };
        $this->pulseHavingHeardFrom($client, [
            'warehouse' => $this->distributedService(service: 'warehouse', handler: $handlers, serviceMap: DistributedServiceMap::initialize()->withCommandMapping('billing', $this->serviceChannels['billing']), extensionObjects: [SimpleMessageChannelBuilder::createQueueChannel('packing')]),
            'billing' => $this->serviceHandlingCommandX('billing'),
        ]);

        return $client;
    }
}
