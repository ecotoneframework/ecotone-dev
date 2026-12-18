<?php

declare(strict_types=1);

namespace App\Tests\Graph;

use App\Tests\Support\DistributedServicesTrait;
use App\Tests\Support\ReleasingWebTestCase;
use Ecotone\Api\Attribute\Aggregate;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Distributed;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\Header;
use Ecotone\Api\Attribute\Identifier;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\ExtensionObject\DistributedServiceMap;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Messaging\Flow\FlowVersionsConfiguration;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;

/**
 * @internal
 */
final class FlowComparePageTest extends ReleasingWebTestCase
{
    use DistributedServicesTrait;

    private string $location;

    protected function setUp(): void
    {
        parent::setUp();
        $this->location = sys_get_temp_dir() . '/pulse-flow-versions-' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        if (is_dir($this->location)) {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->location, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $file) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
            rmdir($this->location);
        }
        parent::tearDown();
    }

    public function test_the_flow_graph_links_to_comparing_the_versions_of_each_service(): void
    {
        $this->configurePulseWithServices('orders');
        $client = $this->pulseWebClient();
        $this->pulseHavingHeardFrom($client, ['orders' => $this->ordersPlacingAndRefunding()]);

        $crawler = $client->request('GET', '/flow');

        self::assertSame('/flow/compare?service=orders', $crawler->filter('[data-compare-versions="orders"]')->attr('href'));
    }

    public function test_the_first_view_waits_for_the_service_to_list_its_versions(): void
    {
        $this->configurePulseWithServices('orders');
        $client = $this->pulseWebClient();
        $this->pulseHavingHeardFrom($client, ['orders' => $this->ordersPlacingAndRefunding()]);

        $crawler = $client->request('GET', '/flow/compare?service=orders');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-waiting="orders"]'));
        self::assertCount(1, $crawler->filter('meta[http-equiv="refresh"]'));
    }

    public function test_the_latest_stored_version_is_compared_with_the_live_flow_by_default(): void
    {
        $this->configurePulseWithServices('orders');
        $this->ordersPlacingAndAuditing()->runConsoleCommand('ecotone:flow:store', ['label' => '1.0.0']);
        $orders = $this->ordersPlacingAndRefunding();
        $client = $this->pulseWebClient();
        $this->pulseHavingHeardFrom($client, ['orders' => $orders]);

        $crawler = $this->compared(client: $client, orders: $orders, url: '/flow/compare?service=orders');

        self::assertSame('1.0.0', $crawler->filter('select[name="from"] option[selected]')->attr('value'));
        self::assertSame('', $crawler->filter('select[name="to"] option[selected]')->attr('value'));
        self::assertSame('From version 1.0.0 to the live flow of orders: 6 changes drawn (3 added, 3 removed, 0 changed).', trim($crawler->filter('[data-compare-summary]')->text()));
        self::assertCount(0, $crawler->filter('meta[http-equiv="refresh"]'));
    }

    public function test_a_stored_version_that_still_holds_the_way_to_pulse_is_compared_without_it(): void
    {
        $this->configurePulseWithServices('orders');
        $this->ordersPlacingAndAuditing()->runConsoleCommand('ecotone:flow:store', ['label' => '1.0.0']);
        $stored = (string) glob($this->location . '/*.json')[0];
        $version = json_decode((string) file_get_contents($stored), true, flags: JSON_THROW_ON_ERROR);
        $version['graph']['nodes'][] = ['id' => 'channel:' . $this->pulseChannel, 'kind' => 'channel', 'label' => $this->pulseChannel, 'attributes' => ['name' => $this->pulseChannel, 'pollable' => true]];
        $version['graph']['nodes'][] = ['id' => 'distributed:ecotone.pulse.distributed_bus', 'kind' => 'distributedBus', 'label' => 'Distributed Bus: ecotone.pulse.distributed_bus', 'attributes' => ['reference' => 'ecotone.pulse.distributed_bus', 'commandMapping' => ['ecotone_pulse' => $this->pulseChannel], 'eventSubscriptions' => []]];
        $version['graph']['edges'][] = ['from' => 'distributed:ecotone.pulse.distributed_bus', 'to' => 'channel:' . $this->pulseChannel, 'kind' => 'sendsTo', 'attributes' => ['targetService' => 'ecotone_pulse']];
        file_put_contents($stored, json_encode($version, JSON_THROW_ON_ERROR));
        $orders = $this->ordersPlacingAndAuditing();
        $client = $this->pulseWebClient();
        $this->pulseHavingHeardFrom($client, ['orders' => $orders]);

        $crawler = $this->compared(client: $client, orders: $orders, url: '/flow/compare?service=orders');

        self::assertSame('From version 1.0.0 to the live flow of orders: nothing changed.', trim($crawler->filter('[data-compare-summary]')->text()));
        self::assertStringNotContainsString($this->pulseChannel, $crawler->filter('[data-diagram]')->text());
        self::assertStringNotContainsString('ecotone.pulse', $crawler->filter('[data-diagram]')->text());
    }

    public function test_the_comparison_draws_no_channel_and_no_query_and_says_how_many_changes_it_left_out(): void
    {
        $crawler = $this->comparedWithAuditingOnAChannelAndFinding('/flow/compare?service=orders');

        $labels = $crawler->filter('[data-diagram-node] [data-diagram-label]')->each(fn (Crawler $label): string => $label->text());
        sort($labels);
        self::assertSame(['order.place', 'order.placed', 'record'], $labels);
        self::assertSame('From version 1.0.0 to the live flow of orders: 3 changes drawn (3 added, 0 removed, 0 changed). 5 more are not drawn: 2 in channels, 3 in queries.', trim($crawler->filter('[data-compare-summary]')->text()));
        self::assertSame(['added', 'added', 'added'], $crawler->filter('[data-compare-change]')->each(fn (Crawler $change): string => (string) $change->attr('data-compare-change')));
        self::assertSame('/flow/compare?service=orders&channels=show', $crawler->filter('[data-show-channels]')->attr('href'));
        self::assertSame('/flow/compare?service=orders&queries=show', $crawler->filter('[data-show-queries]')->attr('href'));
    }

    public function test_the_comparison_draws_channels_and_queries_when_asked(): void
    {
        $crawler = $this->comparedWithAuditingOnAChannelAndFinding('/flow/compare?service=orders&channels=show&queries=show');

        $labels = $crawler->filter('[data-diagram-node] [data-diagram-label]')->each(fn (Crawler $label): string => $label->text());
        sort($labels);
        self::assertSame(['audit_lane', 'order.find', 'order.place', 'order.placed', 'record'], $labels);
        self::assertSame('From version 1.0.0 to the live flow of orders: 8 changes drawn (8 added, 0 removed, 0 changed).', trim($crawler->filter('[data-compare-summary]')->text()));
        self::assertSame('/flow/compare?service=orders&queries=show', $crawler->filter('[data-hide-channels]')->attr('href'));
        self::assertSame('/flow/compare?service=orders&channels=show', $crawler->filter('[data-hide-queries]')->attr('href'));
        self::assertSame('show', $crawler->filter('[data-compare-form] input[name="channels"]')->attr('value'));
        self::assertSame('show', $crawler->filter('[data-compare-form] input[name="queries"]')->attr('value'));
    }

    public function test_a_handler_working_on_a_channel_that_is_not_drawn_is_marked_async(): void
    {
        $crawler = $this->comparedWithAuditingOnAChannelAndFinding('/flow/compare?service=orders');

        $arrow = $crawler->filter('[data-diagram-edge][data-change="added"]');
        self::assertCount(1, $arrow);
        self::assertSame('async', $arrow->attr('data-label'));
        self::assertSame('audit_lane', $arrow->attr('data-via'));
    }

    public function test_a_handler_moved_to_another_channel_is_a_changed_handler_whose_arrow_names_the_channel_it_is_on_now(): void
    {
        $crawler = $this->comparedAuditing(before: $this->auditingOn('slow_lane'), after: $this->auditingOn('fast_lane'));

        $arrows = $crawler->filter('[data-diagram-edge]');
        self::assertCount(1, $arrows);
        self::assertSame(['changed', 'async', 'fast_lane'], [$arrows->attr('data-change'), $arrows->attr('data-label'), $arrows->attr('data-via')]);
        self::assertStringContainsString('asynchronousChannels: ["slow_lane"] → ["fast_lane"]', $crawler->filter('[data-compare-change="changed"]')->text());
        self::assertStringNotContainsString('nothing changed', $crawler->filter('[data-compare-summary]')->text());
    }

    public function test_a_handler_taken_off_its_channel_keeps_its_arrow_which_is_no_longer_async(): void
    {
        $crawler = $this->comparedAuditing(before: $this->auditingOn('slow_lane'), after: $this->auditingOn(null));

        $arrows = $crawler->filter('[data-diagram-edge]');
        self::assertCount(1, $arrows);
        self::assertSame(['changed', '', null], [$arrows->attr('data-change'), $arrows->attr('data-label'), $arrows->attr('data-via')]);
        self::assertStringContainsString('asynchronousChannels: ["slow_lane"] → []', $crawler->filter('[data-compare-change="changed"]')->text());
        self::assertCount(0, $crawler->filter('[data-diagram-edge][data-change="removed"], [data-diagram-node][data-change="removed"]'));
    }

    public function test_a_handler_put_on_a_channel_keeps_its_arrow_which_becomes_async(): void
    {
        $crawler = $this->comparedAuditing(before: $this->auditingOn(null), after: $this->auditingOn('fast_lane'));

        $arrows = $crawler->filter('[data-diagram-edge]');
        self::assertCount(1, $arrows);
        self::assertSame(['changed', 'async', 'fast_lane'], [$arrows->attr('data-change'), $arrows->attr('data-label'), $arrows->attr('data-via')]);
        self::assertStringContainsString('asynchronousChannels: [] → ["fast_lane"]', $crawler->filter('[data-compare-change="changed"]')->text());
        self::assertCount(0, $crawler->filter('[data-diagram-edge][data-change="added"], [data-diagram-node][data-change="added"]'));
    }

    public function test_changes_only_in_what_is_not_drawn_are_counted_and_not_called_no_change(): void
    {
        $this->configurePulseWithServices('orders');
        $this->orders([FlowVersionsConfiguration::createWithLocation($this->location)])->runConsoleCommand('ecotone:flow:store', ['label' => '1.0.0']);
        $orders = $this->orders([FlowVersionsConfiguration::createWithLocation($this->location)], $this->finding());
        $client = $this->pulseWebClient();
        $this->pulseHavingHeardFrom($client, ['orders' => $orders]);

        $crawler = $this->compared(client: $client, orders: $orders, url: '/flow/compare?service=orders');

        self::assertSame('From version 1.0.0 to the live flow of orders: nothing changed in what is drawn. 3 changes are not drawn: 3 in queries.', trim($crawler->filter('[data-compare-summary]')->text()));
        self::assertCount(0, $crawler->filter('[data-compare-change]'));
    }

    public function test_the_bar_above_the_graph_says_how_much_changed_and_how_many_changes_are_hidden(): void
    {
        $bar = $this->comparedWithAuditingOnAChannelAndFinding('/flow/compare?service=orders')->filter('[data-view-bar]');

        self::assertStringContainsString('3 added, 0 removed, 0 changed', $bar->filter('[data-compare-summary]')->text());
        self::assertSame('#changes-added', $bar->filter('[data-compare-summary] a')->attr('href'));
        self::assertSame('Show channels · 2 changes hidden', $bar->filter('[data-show-channels]')->text());
        self::assertSame('Show queries · 3 changes hidden', $bar->filter('[data-show-queries]')->text());
    }

    public function test_the_changes_are_listed_by_kind_of_change_with_their_whole_names(): void
    {
        $this->configurePulseWithServices('orders');
        $this->orders([FlowVersionsConfiguration::createWithLocation($this->location)])->runConsoleCommand('ecotone:flow:store', ['label' => '1.0.0']);
        $orders = $this->orders([FlowVersionsConfiguration::createWithLocation($this->location)], new class () {
            #[CommandHandler('order.archive')]
            public function archiveEveryOrderThatWasDeliveredLongAgo(array $payload): void
            {
            }
        });
        $client = $this->pulseWebClient();
        $this->pulseHavingHeardFrom($client, ['orders' => $orders]);

        $crawler = $this->compared(client: $client, orders: $orders, url: '/flow/compare?service=orders');

        self::assertSame(['3 added'], $crawler->filter('[data-compare-group]#changes-added > h3')->each(static fn (Crawler $heading): string => $heading->text()));
        self::assertStringContainsString('class@anonymous::archiveEveryOrderThatWasDeliveredLongAgo', $crawler->filter('[data-compare-group="added"]')->text());
    }

    public function test_a_command_and_its_handler_are_compared_as_one_node(): void
    {
        $crawler = $this->comparedWithStoredAuditingVersion();

        $refund = $crawler->filter('[data-diagram-node][data-change="added"]');
        self::assertCount(1, $refund);
        self::assertSame('order.refund', $refund->filter('[data-diagram-label]')->text());
        self::assertSame('refund', $refund->filter('[data-diagram-secondary]')->text());
        self::assertSame('class@anonymous', $refund->closest('[data-diagram-box]')?->attr('data-title'));
    }

    public function test_an_aggregate_is_compared_as_a_box_of_its_handlers(): void
    {
        $this->configurePulseWithServices('orders');
        $this->orders([FlowVersionsConfiguration::createWithLocation($this->location)])->runConsoleCommand('ecotone:flow:store', ['label' => '1.0.0']);
        $basket = new #[Aggregate] class () {
            #[Identifier]
            public string $basketId = '';

            #[CommandHandler('basket.open', endpointId: 'basket.open.handler')]
            public static function open(array $payload): static
            {
                return new static();
            }

            #[CommandHandler('basket.close', endpointId: 'basket.close.handler')]
            public function close(array $payload): void
            {
            }
        };
        $orders = $this->orders([FlowVersionsConfiguration::createWithLocation($this->location)], $basket);
        $client = $this->pulseWebClient();
        $this->pulseHavingHeardFrom($client, ['orders' => $orders]);

        $crawler = $this->compared(client: $client, orders: $orders, url: '/flow/compare?service=orders');

        self::assertCount(1, $crawler->filter('[data-diagram-box][data-kind="aggregate"]'));
        $inBox = $crawler->filter('[data-diagram-box] [data-diagram-node][data-change="added"] [data-diagram-label]')->each(fn (Crawler $label): string => $label->text());
        sort($inBox);
        self::assertSame(['basket.close', 'basket.open'], $inBox);
    }

    public function test_asking_the_comparison_for_channels_with_anything_but_show_is_refused(): void
    {
        $this->configurePulseWithServices('orders');
        $client = $this->pulseWebClient();
        $this->pulseHavingHeardFrom($client, ['orders' => $this->ordersPlacingAndRefunding()]);

        $client->request('GET', '/flow/compare?service=orders&channels=hide');
        self::assertResponseStatusCodeSame(404);
        self::assertStringContainsString('Cannot draw channels &quot;hide&quot;', (string) $client->getResponse()->getContent());

        $client->request('GET', '/flow/compare?service=orders&queries=all');
        self::assertResponseStatusCodeSame(404);
        self::assertStringContainsString('Cannot draw queries &quot;all&quot;', (string) $client->getResponse()->getContent());
    }

    public function test_added_and_removed_nodes_are_marked_on_the_diagram_and_the_rest_is_not(): void
    {
        $crawler = $this->comparedWithStoredAuditingVersion();

        self::assertSame(['Command handler · added'], $this->nodesMarked($crawler, 'added'));
        self::assertSame(['Event handler · removed', 'Event · removed'], $this->nodesMarked($crawler, 'removed'));
        self::assertCount(1, $crawler->filter('[data-diagram-node][data-change="added"] [data-diagram-label]')->reduce(fn (Crawler $label): bool => $label->text() === 'order.refund'));
        self::assertCount(1, $crawler->filter('[data-diagram-node][data-change="removed"] [data-diagram-label]')->reduce(fn (Crawler $label): bool => $label->text() === 'order.placed'));
        self::assertSame([], $this->nodesMarked($crawler, 'changed'));
        self::assertCount(1, $crawler->filter('[data-diagram-node]:not([data-change]) [data-diagram-label]')->reduce(fn (Crawler $label): bool => $label->text() === 'order.place'));
    }

    public function test_a_removed_arrow_is_marked_on_the_diagram_and_the_arrow_inside_a_merged_node_is_not_drawn(): void
    {
        $crawler = $this->comparedWithStoredAuditingVersion();

        self::assertCount(0, $crawler->filter('[data-diagram-edge][data-change="added"]'));
        self::assertCount(1, $crawler->filter('[data-diagram-edge][data-change="removed"]'));
        self::assertStringStartsWith('removed order.placed → ', trim($crawler->filter('[data-diagram-edge][data-change="removed"]')->text()));
    }

    public function test_every_change_is_listed_under_the_diagram_pointing_at_its_node(): void
    {
        $crawler = $this->comparedWithStoredAuditingVersion();

        self::assertSame(['added', 'added', 'added', 'removed', 'removed', 'removed'], $crawler->filter('[data-compare-change]')->each(fn (Crawler $change): string => (string) $change->attr('data-compare-change')));
        $pointed = $crawler->filter('[data-compare-change="added"] [data-compare-show]')->first()->attr('data-compare-show');
        self::assertCount(1, $crawler->filter(sprintf('[data-diagram-node="%s"][data-change="added"]', $pointed)));
    }

    public function test_a_rename_without_an_explicit_endpoint_removes_and_adds_a_node(): void
    {
        $this->configurePulseWithServices('orders');
        $before = new class () {
            #[CommandHandler('order.place')]
            public function place(array $payload): void
            {
            }
        };
        $after = new class () {
            #[CommandHandler('order.place')]
            public function renamed(array $payload): void
            {
            }
        };
        $extensions = [FlowVersionsConfiguration::createWithLocation($this->location)];
        $this->distributedService(service: 'orders', handler: $before, serviceMap: DistributedServiceMap::initialize(), extensionObjects: $extensions)->runConsoleCommand('ecotone:flow:store', ['label' => '1.0.0']);
        $orders = $this->distributedService(service: 'orders', handler: $after, serviceMap: DistributedServiceMap::initialize(), extensionObjects: $extensions);
        $client = $this->pulseWebClient();
        $this->pulseHavingHeardFrom($client, ['orders' => $orders]);

        $crawler = $this->compared(client: $client, orders: $orders, url: '/flow/compare?service=orders');

        self::assertSame(['Command handler · added'], $this->nodesMarked($crawler, 'added'));
        self::assertSame(['Command handler · removed'], $this->nodesMarked($crawler, 'removed'));
        self::assertSame([], $this->nodesMarked($crawler, 'changed'));
    }

    public function test_a_renamed_endpoint_is_one_changed_node_with_unchanged_arrows(): void
    {
        $this->configurePulseWithServices('orders');
        $before = new class () {
            #[CommandHandler('order.place', endpointId: 'order.place.handler')]
            public function place(array $payload): void
            {
            }
        };
        $after = new class () {
            #[CommandHandler('order.place', endpointId: 'order.place.handler')]
            public function renamed(array $payload): void
            {
            }
        };
        $extensions = [FlowVersionsConfiguration::createWithLocation($this->location)];
        $this->distributedService(service: 'orders', handler: $before, serviceMap: DistributedServiceMap::initialize(), extensionObjects: $extensions)->runConsoleCommand('ecotone:flow:store', ['label' => '1.0.0']);
        $orders = $this->distributedService(service: 'orders', handler: $after, serviceMap: DistributedServiceMap::initialize(), extensionObjects: $extensions);
        $client = $this->pulseWebClient();
        $this->pulseHavingHeardFrom($client, ['orders' => $orders]);

        $crawler = $this->compared(client: $client, orders: $orders, url: '/flow/compare?service=orders');

        self::assertSame(['Command handler · changed'], $this->nodesMarked($crawler, 'changed'));
        self::assertSame([], $this->nodesMarked($crawler, 'added'));
        self::assertSame([], $this->nodesMarked($crawler, 'removed'));
        self::assertCount(1, $crawler->filter('[data-compare-change]'));
        self::assertStringContainsString('method: "place" → "renamed"', $crawler->filter('[data-compare-change="changed"]')->text());
        self::assertCount(0, $crawler->filter('[data-diagram-edge][data-change]'));
    }

    public function test_two_stored_versions_are_compared_with_each_other(): void
    {
        $this->configurePulseWithServices('orders');
        $this->ordersPlacingAndAuditing()->runConsoleCommand('ecotone:flow:store', ['label' => '1.0.0']);
        $orders = $this->ordersPlacingAndRefunding();
        $orders->runConsoleCommand('ecotone:flow:store', ['label' => '1.1.0']);
        $client = $this->pulseWebClient();
        $this->pulseHavingHeardFrom($client, ['orders' => $orders]);

        $crawler = $this->compared(client: $client, orders: $orders, url: '/flow/compare?service=orders&from=1.1.0&to=1.0.0');

        self::assertSame('From version 1.1.0 to version 1.0.0 of orders: 6 changes drawn (3 added, 3 removed, 0 changed).', trim($crawler->filter('[data-compare-summary]')->text()));
        self::assertSame(['Event handler · added', 'Event · added'], $this->nodesMarked($crawler, 'added'));
    }

    public function test_identical_versions_say_that_nothing_changed_and_draw_the_flow_unmarked(): void
    {
        $this->configurePulseWithServices('orders');
        $orders = $this->ordersPlacingAndRefunding();
        $orders->runConsoleCommand('ecotone:flow:store', ['label' => '1.1.0']);
        $client = $this->pulseWebClient();
        $this->pulseHavingHeardFrom($client, ['orders' => $orders]);

        $crawler = $this->compared(client: $client, orders: $orders, url: '/flow/compare?service=orders');

        self::assertSame('From version 1.1.0 to the live flow of orders: nothing changed.', trim($crawler->filter('[data-compare-summary]')->text()));
        self::assertCount(0, $crawler->filter('[data-diagram-node][data-change]'));
        self::assertGreaterThan(0, $crawler->filter('[data-diagram-node]')->count());
    }

    public function test_a_service_without_a_location_is_told_how_to_configure_one(): void
    {
        $this->configurePulseWithServices('orders');
        $orders = $this->orders([]);
        $client = $this->pulseWebClient();
        $this->pulseHavingHeardFrom($client, ['orders' => $orders]);

        $crawler = $this->compared(client: $client, orders: $orders, url: '/flow/compare?service=orders');

        self::assertCount(1, $crawler->filter('[data-compare-not-configured="orders"]'));
        self::assertStringContainsString('FlowVersionsConfiguration::createWithLocation', $crawler->filter('[data-compare-not-configured] pre')->text());
        self::assertCount(0, $crawler->filter('[data-diagram]'));
    }

    public function test_a_service_with_no_stored_version_is_told_how_to_store_the_first_one(): void
    {
        $this->configurePulseWithServices('orders');
        $orders = $this->ordersPlacingAndRefunding();
        $client = $this->pulseWebClient();
        $this->pulseHavingHeardFrom($client, ['orders' => $orders]);

        $crawler = $this->compared(client: $client, orders: $orders, url: '/flow/compare?service=orders');

        self::assertCount(1, $crawler->filter('[data-compare-no-versions="orders"]'));
        self::assertStringContainsString('ecotone:flow:store', $crawler->filter('[data-compare-no-versions]')->text());
    }

    public function test_a_version_the_service_does_not_keep_shows_the_services_refusal(): void
    {
        $this->configurePulseWithServices('orders');
        $orders = $this->ordersPlacingAndRefunding();
        $orders->runConsoleCommand('ecotone:flow:store', ['label' => '1.1.0']);
        $client = $this->pulseWebClient();
        $this->pulseHavingHeardFrom($client, ['orders' => $orders]);

        $crawler = $this->compared(client: $client, orders: $orders, url: '/flow/compare?service=orders&from=0.1.0');

        self::assertStringContainsString('Flow version `0.1.0` is not stored in', $crawler->filter('[data-compare-refused]')->text());
        self::assertCount(0, $crawler->filter('[data-diagram]'));
    }

    public function test_a_service_that_never_lists_its_versions_is_said_to_predate_them_or_to_be_down(): void
    {
        $this->configurePulseWithServices('orders');
        $client = $this->pulseWebClient();
        $this->pulseHavingHeardFrom($client, ['orders' => $this->ordersPlacingAndRefunding()]);

        $client->request('GET', '/flow/compare?service=orders');
        $this->advanceTimeBy(11);
        $crawler = $client->request('GET', '/flow/compare?service=orders');

        self::assertSame(
            'orders is not answering for its flow versions. A service answers them from the Ecotone version that introduced flow versions on: upgrade Ecotone in orders, or check that it is running and consuming its channel.',
            trim($crawler->filter('[data-compare-refused]')->text()),
        );
        self::assertCount(0, $crawler->filter('meta[http-equiv="refresh"]'));
    }

    public function test_a_service_that_listed_its_versions_and_then_stopped_answering_is_reported_for_the_version(): void
    {
        $this->configurePulseWithServices('orders');
        $orders = $this->ordersPlacingAndRefunding();
        $orders->runConsoleCommand('ecotone:flow:store', ['label' => '1.1.0']);
        $client = $this->pulseWebClient();
        $this->pulseHavingHeardFrom($client, ['orders' => $orders]);
        $client->request('GET', '/flow/compare?service=orders');
        $this->runService($orders, 'orders');
        $this->runPulseWorker($client->getKernel());

        $waiting = $client->request('GET', '/flow/compare?service=orders');
        $this->advanceTimeBy(11);
        $crawler = $client->request('GET', '/flow/compare?service=orders');

        self::assertSame('Waiting for orders to answer with version 1.1.0…', trim($waiting->filter('[data-waiting="orders"]')->text()));
        self::assertCount(1, $waiting->filter('meta[http-equiv="refresh"]'));
        self::assertSame('orders is not answering for this flow version. Check that the service is running and consuming its channel.', trim($crawler->filter('[data-compare-refused]')->text()));
        self::assertCount(0, $crawler->filter('[data-diagram]'));
    }

    public function test_a_version_whose_graph_pulse_cannot_read_says_so_instead_of_waiting(): void
    {
        $this->configurePulseWithServices('orders');
        $orders = $this->serviceAnsweringWithAnUnreadableVersion();
        $client = $this->pulseWebClient();
        $this->pulseHavingHeardFrom($client, ['orders' => $orders]);

        $crawler = $this->compared(client: $client, orders: $orders, url: '/flow/compare?service=orders');

        self::assertSame(
            'orders answered with version 1.0.0, but this Pulse cannot read its graph. Update Pulse to the Ecotone version the service runs, or store the version again with ecotone:flow:store 1.0.0 --replace.',
            trim($crawler->filter('[data-compare-refused]')->text()),
        );
        self::assertCount(0, $crawler->filter('[data-waiting]'));
    }

    public function test_comparing_a_version_with_itself_says_that_nothing_changed(): void
    {
        $this->configurePulseWithServices('orders');
        $orders = $this->ordersPlacingAndRefunding();
        $orders->runConsoleCommand('ecotone:flow:store', ['label' => '1.1.0']);
        $client = $this->pulseWebClient();
        $this->pulseHavingHeardFrom($client, ['orders' => $orders]);

        $crawler = $this->compared(client: $client, orders: $orders, url: '/flow/compare?service=orders&from=1.1.0&to=1.1.0');

        self::assertSame('From version 1.1.0 to version 1.1.0 of orders: nothing changed.', trim($crawler->filter('[data-compare-summary]')->text()));
    }

    public function test_with_several_services_and_none_chosen_the_page_asks_which_one_to_compare(): void
    {
        $this->configurePulseWithServices('orders', 'billing');
        $client = $this->pulseWebClient();
        $this->pulseHavingHeardFrom($client, ['orders' => $this->ordersPlacingAndRefunding(), 'billing' => $this->serviceHandlingCommandX('billing')]);

        $crawler = $client->request('GET', '/flow/compare');

        self::assertResponseIsSuccessful();
        self::assertSame(['/flow/compare?service=orders', '/flow/compare?service=billing'], $crawler->filter('[data-compare-service]')->each(fn (Crawler $link): string => (string) $link->attr('href')));
    }

    public function test_a_service_pulse_does_not_know_is_not_found(): void
    {
        $this->configurePulseWithServices('orders');
        $client = $this->pulseWebClient();
        $this->pulseHavingHeardFrom($client, ['orders' => $this->ordersPlacingAndRefunding()]);

        $client->request('GET', '/flow/compare?service=unknown');

        self::assertResponseStatusCodeSame(404);
    }

    private function comparedWithStoredAuditingVersion(): Crawler
    {
        $this->configurePulseWithServices('orders');
        $this->ordersPlacingAndAuditing()->runConsoleCommand('ecotone:flow:store', ['label' => '1.0.0']);
        $orders = $this->ordersPlacingAndRefunding();
        $client = $this->pulseWebClient();
        $this->pulseHavingHeardFrom($client, ['orders' => $orders]);

        return $this->compared(client: $client, orders: $orders, url: '/flow/compare?service=orders');
    }

    private function comparedWithAuditingOnAChannelAndFinding(string $url): Crawler
    {
        $this->configurePulseWithServices('orders');
        $this->orders([FlowVersionsConfiguration::createWithLocation($this->location)])->runConsoleCommand('ecotone:flow:store', ['label' => '1.0.0']);
        $auditing = new class () {
            #[Asynchronous('audit_lane')]
            #[EventHandler('order.placed', endpointId: 'order.placed.audit')]
            public function record(array $payload): void
            {
            }
        };
        $orders = $this->orders([FlowVersionsConfiguration::createWithLocation($this->location), SimpleMessageChannelBuilder::createQueueChannel('audit_lane')], $auditing, $this->finding());
        $client = $this->pulseWebClient();
        $this->pulseHavingHeardFrom($client, ['orders' => $orders]);

        return $this->compared(client: $client, orders: $orders, url: $url);
    }

    private function comparedAuditing(object $before, object $after): Crawler
    {
        $this->configurePulseWithServices('orders');
        $extensions = [FlowVersionsConfiguration::createWithLocation($this->location), SimpleMessageChannelBuilder::createQueueChannel('slow_lane'), SimpleMessageChannelBuilder::createQueueChannel('fast_lane')];
        $this->orders($extensions, $before)->runConsoleCommand('ecotone:flow:store', ['label' => '1.0.0']);
        $orders = $this->orders($extensions, $after);
        $client = $this->pulseWebClient();
        $this->pulseHavingHeardFrom($client, ['orders' => $orders]);

        return $this->compared(client: $client, orders: $orders, url: '/flow/compare?service=orders');
    }

    private function auditingOn(?string $channel): object
    {
        return match ($channel) {
            'slow_lane' => new class () {
                #[Asynchronous('slow_lane')]
                #[EventHandler('order.placed', endpointId: 'order.placed.audit')]
                public function record(array $payload): void
                {
                }
            },
            'fast_lane' => new class () {
                #[Asynchronous('fast_lane')]
                #[EventHandler('order.placed', endpointId: 'order.placed.audit')]
                public function record(array $payload): void
                {
                }
            },
            null => new class () {
                #[EventHandler('order.placed', endpointId: 'order.placed.audit')]
                public function record(array $payload): void
                {
                }
            },
        };
    }

    private function finding(): object
    {
        return new class () {
            #[QueryHandler('order.find', endpointId: 'order.find.handler')]
            public function find(array $payload): array
            {
                return [];
            }
        };
    }

    private function compared(KernelBrowser $client, FlowTestSupport $orders, string $url): Crawler
    {
        $crawler = $client->request('GET', $url);
        for ($round = 0; $round < 3 && $crawler->filter('meta[http-equiv="refresh"]')->count() > 0; $round++) {
            $this->runService($orders, 'orders');
            $this->runPulseWorker($client->getKernel());
            $crawler = $client->request('GET', $url);
        }
        self::assertResponseIsSuccessful();

        return $crawler;
    }

    /**
     * @return list<string>
     */
    private function nodesMarked(Crawler $crawler, string $change): array
    {
        $nodes = $crawler->filter(sprintf('[data-diagram-node][data-change="%s"]', $change))->each(fn (Crawler $node): string => $node->filter('.dn-kind')->text());
        sort($nodes);

        return $nodes;
    }

    private function serviceAnsweringWithAnUnreadableVersion(): FlowTestSupport
    {
        $handler = new class () {
            #[Distributed]
            #[CommandHandler('ecotone.pulse.snapshot')]
            public function snapshot(string $request): string
            {
                return json_encode(['schemaVersion' => 2, 'serviceName' => 'orders', 'takenAt' => '2026-10-20T12:00:00+00:00', 'overview' => ['ecotoneVersion' => '2.0.0', 'phpVersion' => '8.5.3', 'framework' => 'symfony', 'licence' => ['enterprise' => true, 'expiresAt' => null]], 'flowGraph' => ['nodes' => [], 'edges' => []], 'topology' => ['serviceMaps' => []]], JSON_THROW_ON_ERROR);
            }

            #[Distributed]
            #[CommandHandler('ecotone.pulse.flow_versions.list')]
            public function versions(string $request, #[Header('ecotone_pulse_query_id')] string $queryId): string
            {
                return json_encode(['queryId' => $queryId, 'configured' => true, 'versions' => [['label' => '1.0.0', 'storedAt' => '2026-10-20T12:00:00+00:00', 'nodes' => 0, 'edges' => 1]]], JSON_THROW_ON_ERROR);
            }

            #[Distributed]
            #[CommandHandler('ecotone.pulse.flow_versions.version')]
            public function version(string $request, #[Header('ecotone_pulse_query_id')] string $queryId): string
            {
                return json_encode(['queryId' => $queryId, 'label' => '1.0.0', 'storedAt' => '2026-10-20T12:00:00+00:00', 'graph' => ['nodes' => [], 'edges' => [['from' => 'message:gone', 'to' => 'handler:gone', 'kind' => 'routedTo', 'attributes' => []]]]], JSON_THROW_ON_ERROR);
            }
        };

        return $this->serviceApplication('orders', [$handler::class], [$handler], false);
    }

    private function ordersPlacingAndAuditing(): FlowTestSupport
    {
        return $this->orders([FlowVersionsConfiguration::createWithLocation($this->location)], $this->auditing());
    }

    private function ordersPlacingAndRefunding(): FlowTestSupport
    {
        return $this->orders([FlowVersionsConfiguration::createWithLocation($this->location)], $this->refunding());
    }

    /**
     * @param array<object> $extensionObjects
     */
    private function orders(array $extensionObjects, object ...$otherHandlers): FlowTestSupport
    {
        return $this->distributedService(service: 'orders', handler: $this->placing(), serviceMap: DistributedServiceMap::initialize(), extensionObjects: $extensionObjects, otherHandlers: array_values($otherHandlers));
    }

    private function placing(): object
    {
        return new class () {
            #[CommandHandler('order.place', endpointId: 'order.place.handler')]
            public function place(array $payload): void
            {
            }
        };
    }

    private function auditing(): object
    {
        return new class () {
            #[EventHandler('order.placed', endpointId: 'order.placed.audit')]
            public function record(array $payload): void
            {
            }
        };
    }

    private function refunding(): object
    {
        return new class () {
            #[CommandHandler('order.refund', endpointId: 'order.refund.handler')]
            public function refund(array $payload): void
            {
            }
        };
    }
}
