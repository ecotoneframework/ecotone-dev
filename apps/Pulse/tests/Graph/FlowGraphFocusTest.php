<?php

declare(strict_types=1);

namespace App\Tests\Graph;

use App\Tests\Support\Diagram;
use App\Tests\Support\DistributedServicesTrait;
use App\Tests\Support\ReleasingWebTestCase;
use Ecotone\Api\Attribute\Around;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\InternalHandler;
use Ecotone\Api\ExtensionObject\DistributedServiceMap;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\Gateway\CommandBus;
use Ecotone\Api\Gateway\EventBus;
use Ecotone\Api\Interceptor\MethodInvocation;
use Ecotone\Api\Projecting\FromStream;
use Ecotone\Api\Projecting\Projection;
use Ecotone\Api\Projecting\ProjectionBackfill;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;

/**
 * @internal
 */
final class FlowGraphFocusTest extends ReleasingWebTestCase
{
    use DistributedServicesTrait;

    public function test_following_a_handler_shows_what_led_to_it_and_what_it_causes_across_services(): void
    {
        $client = $this->ordersAndBilling();

        $focused = $this->follow(client: $client, page: $client->request('GET', '/flow'), service: 'billing', titleEnding: '::create');

        self::assertSame([
            'billing' => ['DistributedCommandHandler invoice.create class@anonymous::create', 'invoice.created'],
            'orders' => ['CommandHandler order.place class@anonymous::place', 'DistributedEventHandler class@anonymous::whenInvoiceCreated'],
        ], $this->labelsByService(Diagram::fromPage($focused)));
    }

    public function test_the_followed_node_is_marked_and_the_steps_before_and_after_it_are_listed_as_links_to_follow(): void
    {
        $client = $this->ordersAndBilling();

        $focused = $this->follow(client: $client, page: $client->request('GET', '/flow'), service: 'billing', titleEnding: '::create');

        self::assertStringContainsString('class@anonymous::create', $focused->filter('[data-focus] h2')->text());
        $diagram = Diagram::fromPage($focused);
        self::assertSame(['DistributedCommandHandler invoice.create class@anonymous::create'], array_map(fn (string $id) => $diagram->nodes[$id]['label'], $diagram->focused()));
        self::assertSame(['order.place', 'class@anonymous::place'], $focused->filter('[data-focus-upstream] a')->each(fn (Crawler $link) => $link->text()));
        self::assertSame(['invoice.created', 'class@anonymous::whenInvoiceCreated'], $focused->filter('[data-focus-downstream] a')->each(fn (Crawler $link) => $link->text()));
        $refocused = $client->request('GET', $focused->filter('[data-focus-upstream] a')->first()->attr('href'));
        self::assertStringContainsString('order.place', $refocused->filter('[data-focus] h2')->text());
    }

    public function test_the_steps_are_listed_open_below_the_graph(): void
    {
        $client = $this->ordersAndBilling();

        $focused = $this->follow(client: $client, page: $client->request('GET', '/flow'), service: 'billing', titleEnding: '::create');

        $steps = $focused->filter('[data-diagram] ~ details[data-focus-steps]');
        self::assertCount(1, $steps);
        self::assertSame('', $steps->attr('open'));
        self::assertSame('The path as a list: 2 nodes before, 2 after', $steps->filter('summary')->text());
        self::assertCount(0, $focused->filter('[data-focus] [data-focus-upstream]'));
    }

    public function test_the_detail_view_says_a_click_on_a_node_follows_it_and_the_steps_say_how_they_are_ordered(): void
    {
        $client = $this->ordersAndBilling();

        self::assertStringContainsString('Click a node to follow it: only what led to it and everything it causes stays drawn.', $client->request('GET', '/flow?view=detail')->filter('[data-flow-reading]')->text());
        $focused = $this->follow(client: $client, page: $client->request('GET', '/flow'), service: 'billing', titleEnding: '::create');
        self::assertStringContainsString('Only what led to it and what it causes, as far as the services report it, is drawn: a send whose routing key is computed at runtime reaches the service it is sent to, but not the message there.', $focused->filter('[data-focus-steps] [data-focus-how]')->text());
        self::assertSame('Both lists are ordered by distance from class@anonymous::create, nearest last before it and nearest first after it; parallel branches at the same distance sit together, not in the order they run.', $focused->filter('[data-focus-steps] [data-focus-order]')->text());
    }

    public function test_only_the_followed_node_is_marked_as_the_current_one_for_assistive_technology(): void
    {
        $client = $this->ordersAndBilling();

        $focused = $this->follow(client: $client, page: $client->request('GET', '/flow'), service: 'billing', titleEnding: '::create');

        $current = array_values(array_filter(Diagram::fromPage($focused)->nodes, fn (array $node) => $node['current']));
        self::assertCount(1, $current);
        self::assertSame('billing', $current[0]['service']);
        self::assertStringEndsWith('::create', (string) $current[0]['title']);
        self::assertCount(1, $focused->filter('[aria-current="true"][data-diagram-node]'));
    }

    public function test_handlers_sharing_an_asynchronous_channel_or_an_interceptor_are_not_part_of_each_others_flow(): void
    {
        $this->configurePulseWithServices('shipping');
        $client = $this->pulseWebClient();
        $handlers = new class () {
            #[Asynchronous('shipping_work')]
            #[CommandHandler('shipping.pack', endpointId: 'shipping.pack.handler')]
            public function pack(array $payload): void
            {
            }

            #[Asynchronous('shipping_work')]
            #[CommandHandler('shipping.label', endpointId: 'shipping.label.handler')]
            public function label(array $payload): void
            {
            }
        };
        $interceptor = new class () {
            #[Around(pointcut: CommandHandler::class)]
            public function measure(MethodInvocation $invocation): mixed
            {
                return $invocation->proceed();
            }
        };
        $this->pulseHavingHeardFrom($client, ['shipping' => $this->distributedService(service: 'shipping', handler: $handlers, serviceMap: DistributedServiceMap::initialize(), extensionObjects: [SimpleMessageChannelBuilder::createQueueChannel('shipping_work')], otherHandlers: [$interceptor])]);

        $focused = $this->follow(client: $client, page: $client->request('GET', '/flow'), service: 'shipping', titleEnding: '::pack');

        self::assertSame(['shipping' => ['CommandHandler shipping.pack class@anonymous::pack']], $this->labelsByService(Diagram::fromPage($focused)));
    }

    public function test_a_followed_path_marks_each_step_that_runs_on_an_asynchronous_channel(): void
    {
        $client = $this->ticketingHoldingSeatsAsynchronously();

        $diagram = Diagram::fromPage($client->request('GET', '/flow?focus=' . urlencode('ticketing:message:tickets.hold')));

        self::assertSame(['ticketing_async'], array_values(array_filter(array_column($diagram->nodes, 'async'))));
        self::assertSame(['async', Diagram::THICK, 'ticketing_async'], array_map(fn (string $field) => $diagram->edgeBetween(fromService: 'ticketing', fromLabel: 'seat.held', toService: 'ticketing', toLabel: '::whenSeatHeld')[$field] ?? null, ['label', 'arrow', 'via']));
        self::assertSame([], array_values(array_filter($diagram->nodes, fn (array $node) => $node['label'] === 'Channel ticketing_async')));
    }

    public function test_a_channel_a_projection_backfills_through_does_not_join_the_projection_to_the_handlers_running_on_it(): void
    {
        $this->configurePulseWithServices('ticketing');
        $client = $this->pulseWebClient();
        $handlers = new class () {
            #[Asynchronous('ticketing_async')]
            #[CommandHandler('tickets.hold', endpointId: 'tickets.hold.handler')]
            public function hold(array $payload): void
            {
            }
        };
        $projection = new #[Projection('seat_map'), FromStream('seats'), ProjectionBackfill(asyncChannelName: 'ticketing_async')] class () {
            #[EventHandler('seat.held')]
            public function whenSeatHeld(array $event): void
            {
            }
        };
        $this->pulseHavingHeardFrom($client, ['ticketing' => $this->distributedService(service: 'ticketing', handler: $handlers, serviceMap: DistributedServiceMap::initialize(), extensionObjects: [SimpleMessageChannelBuilder::createQueueChannel('ticketing_async')], otherHandlers: [$projection])]);

        $projectionFlow = $this->labelsByService(Diagram::fromPage($client->request('GET', '/flow?channels=show&focus=' . urlencode('ticketing:projection:seat_map'))))['ticketing'];
        $holdFlow = $this->labelsByService(Diagram::fromPage($client->request('GET', '/flow?focus=' . urlencode('ticketing:' . $this->nodeIdOf($client, 'ticketing', 'tickets.hold')))))['ticketing'];

        self::assertContains('Channel ticketing_async', $projectionFlow);
        self::assertNotContains('CommandHandler class@anonymous::hold', $projectionFlow);
        self::assertNotContains('seat_map', $holdFlow);
    }

    public function test_following_a_distributed_bus_shows_only_what_it_receives_and_what_it_sends_to(): void
    {
        $client = $this->ordersAndBilling();

        $focused = $this->follow(client: $client, page: $client->request('GET', '/flow?channels=show'), service: 'billing', titleEnding: 'Distributed Bus');

        self::assertSame(['billing' => ['Channel orders', 'Distributed Bus', 'invoice.create', 'invoice.created']], $this->labelsByService(Diagram::fromPage($focused)));
    }

    public function test_following_a_channel_shows_only_the_handlers_it_feeds(): void
    {
        $this->configurePulseWithServices('shipping');
        $client = $this->pulseWebClient();
        $handlers = new class () {
            #[Asynchronous('shipping_work')]
            #[CommandHandler('shipping.pack', endpointId: 'shipping.pack.handler', outputChannelName: 'shipping.packed')]
            public function pack(array $payload): array
            {
                return $payload;
            }

            #[InternalHandler('shipping.packed', endpointId: 'shipping.packed.handler')]
            public function packed(array $payload): void
            {
            }
        };
        $this->pulseHavingHeardFrom($client, ['shipping' => $this->distributedService(service: 'shipping', handler: $handlers, serviceMap: DistributedServiceMap::initialize(), extensionObjects: [SimpleMessageChannelBuilder::createQueueChannel('shipping_work')])]);

        $focused = $this->follow(client: $client, page: $client->request('GET', '/flow?channels=show'), service: 'shipping', titleEnding: 'shipping_work');

        self::assertSame(['shipping' => ['Channel shipping_work', 'CommandHandler shipping.pack class@anonymous::pack']], $this->labelsByService(Diagram::fromPage($focused)));
    }

    public function test_following_a_node_of_a_service_that_did_not_answer_is_refused_with_the_services_to_choose_from(): void
    {
        $client = $this->ordersAndBilling();

        $client->request('GET', '/flow?focus=ghost:command:x');

        self::assertResponseStatusCodeSame(404);
        self::assertStringContainsString('Cannot follow "ghost:command:x": service "ghost" is not among the services that answered. Choose one of: billing, orders; type the name of the node into Find on the flow graph; or remove the focus parameter to see every service.', (string) $client->getResponse()->getContent());
    }

    public function test_following_a_node_the_service_no_longer_reports_is_refused_pointing_to_find(): void
    {
        $client = $this->ordersAndBilling();

        $client->request('GET', '/flow?focus=billing:command:gone');

        self::assertResponseStatusCodeSame(404);
        self::assertStringContainsString('Cannot follow "billing:command:gone": billing reports no node "command:gone", so its flow may have changed since the link was made. Type the name of the node into Find on the flow graph, or remove the focus parameter to see every service.', (string) $client->getResponse()->getContent());
    }

    public function test_finding_a_name_that_matches_one_node_follows_it(): void
    {
        $client = $this->ordersAndBilling();

        $client->request('GET', '/flow?find=ORDER.PLACE');

        self::assertResponseRedirects();
        $focused = $client->followRedirect();
        self::assertStringContainsString('order.place', $focused->filter('[data-focus] h2')->text());
        self::assertStringContainsString('orders', $focused->filter('[data-focus] h2')->text());
    }

    public function test_finding_the_exact_name_of_one_node_follows_it_even_when_other_names_contain_it(): void
    {
        $this->configurePulseWithServices('shipping');
        $client = $this->pulseWebClient();
        $handlers = new class () {
            #[CommandHandler('shipping.pack', endpointId: 'shipping.pack.handler')]
            public function pack(array $payload): void
            {
            }

            #[CommandHandler('shipping.pack.later', endpointId: 'shipping.pack.later.handler')]
            public function packLater(array $payload): void
            {
            }
        };
        $this->pulseHavingHeardFrom($client, ['shipping' => $this->distributedService(service: 'shipping', handler: $handlers, serviceMap: DistributedServiceMap::initialize())]);

        $client->request('GET', '/flow?find=Shipping.Pack');

        self::assertResponseRedirects();
        self::assertStringContainsString('shipping.pack', $client->followRedirect()->filter('[data-focus] h2')->text());
        self::assertStringNotContainsString('later', $client->getCrawler()->filter('[data-focus] h2')->text());
    }

    public function test_finding_the_exact_name_of_several_nodes_lists_only_those(): void
    {
        $client = $this->ordersAndBilling();

        $found = $client->request('GET', '/flow?find=invoice.create');

        self::assertSame(['invoice.create Distributed command · billing', 'invoice.create Distributed command · orders'], $found->filter('[data-find-results] li')->each(fn (Crawler $item) => $item->text()));
    }

    public function test_finding_a_name_that_matches_several_nodes_lists_them_to_follow(): void
    {
        $client = $this->ordersAndBilling();

        $found = $client->request('GET', '/flow?find=invoice.created');

        self::assertResponseIsSuccessful();
        self::assertSame(['invoice.created Distributed event · billing', 'invoice.created Distributed event · orders'], $found->filter('[data-find-results] li')->each(fn (Crawler $item) => $item->text()));
        $followed = $client->request('GET', $found->filter('[data-find-results] a')->first()->attr('href'));
        self::assertStringContainsString('billing', $followed->filter('[data-focus] h2')->text());
    }

    public function test_finding_a_name_that_matches_nothing_says_so_and_keeps_what_was_typed(): void
    {
        $client = $this->ordersAndBilling();

        $found = $client->request('GET', '/flow?find=shipment');

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('No node matches "shipment"', $found->filter('[data-find-none]')->text());
        self::assertSame('shipment', $found->filter('[data-flow-find] input[name="find"]')->attr('value'));
    }

    public function test_the_find_box_is_labelled_and_suggests_the_names_of_the_nodes(): void
    {
        $client = $this->ordersAndBilling();

        $page = $client->request('GET', '/flow');

        $input = $page->filter('[data-flow-find] input[name="find"]');
        self::assertSame('Find a node', $page->filter('[data-flow-find] label[for="' . $input->attr('id') . '"]')->text());
        $suggestions = $page->filter('datalist#' . $input->attr('list') . ' option')->each(fn (Crawler $option) => $option->attr('value'));
        self::assertContains('order.place', $suggestions);
        self::assertContains('class@anonymous::create', $suggestions);
        self::assertSame(count(array_unique($suggestions)), count($suggestions));
    }

    private function ordersAndBilling(): KernelBrowser
    {
        $this->configurePulseWithServices('orders', 'billing');
        $client = $this->pulseWebClient();
        $this->pulseHavingHeardFrom($client, ['orders' => $this->ordersSendingInvoiceCommandToBilling(), 'billing' => $this->billingCreatingInvoices()]);

        return $client;
    }

    private function ticketingHoldingSeatsAsynchronously(): KernelBrowser
    {
        $this->configurePulseWithServices('ticketing');
        $client = $this->pulseWebClient();
        $handlers = new class () {
            public function __construct(private ?EventBus $eventBus = null)
            {
            }

            #[Asynchronous('ticketing_async')]
            #[CommandHandler('tickets.hold', endpointId: 'tickets.hold.handler')]
            public function hold(array $payload): void
            {
                $this->eventBus->publishWithRouting('seat.held', $payload);
            }

            #[Asynchronous('ticketing_async')]
            #[EventHandler('seat.held', endpointId: 'seat.held.handler')]
            public function whenSeatHeld(array $payload): void
            {
            }
        };
        $this->pulseHavingHeardFrom($client, ['ticketing' => $this->distributedService(service: 'ticketing', handler: $handlers, serviceMap: DistributedServiceMap::initialize(), extensionObjects: [SimpleMessageChannelBuilder::createQueueChannel('ticketing_async')])]);

        return $client;
    }

    private function nodeIdOf(KernelBrowser $client, string $service, string $title): string
    {
        $matching = array_values(array_filter(Diagram::fromPage($client->request('GET', '/flow'))->nodes, fn (array $node) => $node['service'] === $service && in_array($title, [$node['title'], $node['name']], true)));
        self::assertCount(1, $matching);
        parse_str((string) parse_url((string) $matching[0]['href'], PHP_URL_QUERY), $query);

        return substr((string) $query['focus'], strlen($service) + 1);
    }

    public function test_a_long_path_shows_the_nearest_steps_first_and_offers_the_whole_path(): void
    {
        $this->configurePulseWithServices('orders', 'billing');
        $client = $this->pulseWebClient();
        $chain = new class () {
            #[CommandHandler('chain.start', endpointId: 'chain.start.handler')]
            public function start(array $payload, EventBus $eventBus): void
            {
                $eventBus->publishWithRouting('chain.1', []);
            }

            #[EventHandler('chain.1', endpointId: 'chain.1.handler')]
            public function one(array $payload, EventBus $eventBus): void
            {
                $eventBus->publishWithRouting('chain.2', []);
            }

            #[EventHandler('chain.2', endpointId: 'chain.2.handler')]
            public function two(array $payload, EventBus $eventBus): void
            {
                $eventBus->publishWithRouting('chain.3', []);
            }

            #[EventHandler('chain.3', endpointId: 'chain.3.handler')]
            public function three(array $payload, EventBus $eventBus): void
            {
                $eventBus->publishWithRouting('chain.4', []);
            }

            #[EventHandler('chain.4', endpointId: 'chain.4.handler')]
            public function four(array $payload, EventBus $eventBus): void
            {
                $eventBus->publishWithRouting('chain.5', []);
            }

            #[EventHandler('chain.5', endpointId: 'chain.5.handler')]
            public function five(array $payload, EventBus $eventBus): void
            {
                $eventBus->publishWithRouting('chain.6', []);
            }

            #[EventHandler('chain.6', endpointId: 'chain.6.handler')]
            public function six(array $payload, EventBus $eventBus): void
            {
                $eventBus->publishWithRouting('chain.7', []);
            }

            #[EventHandler('chain.7', endpointId: 'chain.7.handler')]
            public function seven(array $payload): void
            {
            }
        };
        $this->pulseHavingHeardFrom($client, ['orders' => $this->distributedService(service: 'orders', handler: $chain, serviceMap: DistributedServiceMap::initialize()), 'billing' => $this->billingCreatingInvoices()]);

        $focused = $this->follow(client: $client, page: $client->request('GET', '/flow?services[]=orders'), service: 'orders', titleEnding: '::start');

        $nearest = count($focused->filter('[data-focus-downstream] li'));
        $whole = $focused->filter('a[data-focus-whole-path]');
        self::assertCount(1, $whole);
        self::assertStringContainsString('Up to 5 steps each way', $focused->filter('[data-graph-state]')->text());
        self::assertSame('Remove the 5-step limit', $whole->text());
        self::assertSame('Stop following', $focused->filter('a[data-focus-clear]')->text());
        $all = $client->request('GET', (string) $whole->attr('href'));
        self::assertGreaterThan($nearest, count($all->filter('[data-focus-downstream] li')));
        self::assertStringContainsString('All steps each way', $all->filter('[data-graph-state]')->text());
        self::assertCount(1, $all->filter('a[data-focus-nearest-steps]'));
    }

    public function test_a_step_that_runs_asynchronously_says_so_and_names_its_channel(): void
    {
        $this->configurePulseWithServices('orders');
        $client = $this->pulseWebClient();
        $this->pulseHavingHeardFrom($client, ['orders' => $this->serviceHandlingAsynchronousCommand('orders')]);

        $steps = $client->request('GET', '/flow?focus=' . urlencode('orders:message:work.do'))->filter('[data-focus-steps]');

        self::assertCount(1, $steps->filter('[data-step-async]'));
        self::assertSame('async', $steps->filter('[data-step-async]')->text());
        self::assertStringStartsWith('Runs asynchronously on channel ', (string) $steps->filter('[data-step-async]')->attr('title'));
    }

    public function test_the_steps_are_grouped_by_their_distance_from_the_followed_node(): void
    {
        $client = $this->ordersAndBilling();

        $focused = $this->follow(client: $client, page: $client->request('GET', '/flow'), service: 'billing', titleEnding: '::create');

        self::assertSame(['Directly after', 'After that'], $focused->filter('[data-focus-downstream] h4')->each(static fn (Crawler $heading): string => $heading->text()));
        self::assertSame(['Furthest back', 'Directly before'], $focused->filter('[data-focus-upstream] h4')->each(static fn (Crawler $heading): string => $heading->text()));
        self::assertStringContainsString('may run in parallel or be alternatives', $focused->filter('[data-focus-branches]')->text());
    }

    public function test_a_step_the_flow_loops_back_through_says_so_before_and_after_the_followed_node(): void
    {
        $this->configurePulseWithServices('orders');
        $client = $this->pulseWebClient();
        $loop = new class () {
            #[CommandHandler('loop.start', endpointId: 'loop.start.handler')]
            public function start(array $payload, EventBus $eventBus): void
            {
                $eventBus->publishWithRouting('loop.started', []);
            }

            #[EventHandler('loop.started', endpointId: 'loop.started.handler')]
            public function again(array $payload, CommandBus $commandBus): void
            {
                $commandBus->sendWithRouting('loop.start', []);
            }

            #[CommandHandler('loop.enter', endpointId: 'loop.enter.handler')]
            public function enter(array $payload, CommandBus $commandBus): void
            {
                $commandBus->sendWithRouting('loop.start', []);
            }
        };
        $this->pulseHavingHeardFrom($client, ['orders' => $this->distributedService(service: 'orders', handler: $loop, serviceMap: DistributedServiceMap::initialize())]);

        $focused = $client->request('GET', '/flow?focus=' . urlencode('orders:message:loop.started'));

        $before = $focused->filter('[data-focus-upstream] li');
        self::assertGreaterThan(0, count($before->filter('[data-focus-loop]')));
        self::assertSame('loops back', $before->filter('[data-focus-loop]')->first()->text());
        $entering = $before->reduce(static fn (Crawler $step): bool => str_contains($step->text(), 'enter'));
        self::assertGreaterThan(0, count($entering));
        self::assertCount(0, $entering->filter('[data-focus-loop]'));
        self::assertGreaterThan(0, count($focused->filter('[data-focus-downstream] li [data-focus-loop]')));
        self::assertStringContainsString('loops back', $focused->filter('[data-focus-branches]')->text());
        self::assertSame('Also loops back here', $focused->filter('[data-focus-upstream] [data-focus-loops-heading]')->text());
        self::assertCount(count($before->filter('[data-focus-loop]')), $focused->filter('[data-focus-upstream] [data-focus-loops-heading] ~ ul li'));
        self::assertStringEndsWith(count($before->filter('[data-focus-loop]')) . ' looping back', $focused->filter('[data-focus-steps] > summary')->text());
        $looping = $focused->filter('[data-flow-graph] [data-diagram-node]')->reduce(static fn (Crawler $node): bool => count($node->filter('[data-diagram-loops]')) > 0);
        self::assertGreaterThan(0, count($looping));
        self::assertSame('loops back', $looping->first()->filter('[data-diagram-loops]')->text());
        self::assertCount(0, $focused->filter('[data-flow-graph] [data-diagram-node]')->reduce(static fn (Crawler $node): bool => str_contains($node->text(), 'enter'))->filter('[data-diagram-loops]'));
        foreach ($focused->filter('[data-focus-upstream] li, [data-focus-downstream] li')->reduce(static fn (Crawler $step): bool => str_contains($step->text(), '::start') || str_starts_with($step->text(), 'loop.start ')) as $step) {
            self::assertStringContainsString('loops back', $step->textContent);
        }
        self::assertCount(0, $client->request('GET', '/flow?view=detail')->filter('[data-diagram-loops]'));
    }

    public function test_a_followed_path_says_on_the_graph_and_above_the_list_how_to_follow_another_node(): void
    {
        $client = $this->ordersAndBilling();

        $focused = $this->follow(client: $client, page: $client->request('GET', '/flow'), service: 'billing', titleEnding: '::create');

        self::assertSame('Click another node to follow it', $focused->filter('[data-flow-graph] [data-focus-another]')->text());
        self::assertSame('Up to 5 steps each way, across billing and orders', $focused->filter('[data-focus] h2 + [data-graph-state]')->text());
        self::assertStringContainsString('Press a name to follow that node instead', $focused->filter('[data-focus-branches]')->text());
    }

    public function test_a_followed_message_drawn_in_one_node_with_its_handler_is_named_once_and_its_handler_is_no_step_of_its_own(): void
    {
        $this->configurePulseWithServices('orders');
        $client = $this->pulseWebClient();
        $this->pulseHavingHeardFrom($client, ['orders' => $this->serviceHandlingAsynchronousCommand('orders')]);

        $focused = $client->request('GET', '/flow?focus=' . urlencode('orders:message:work.do'));

        self::assertCount(1, $focused->filter('[data-flow-graph] [data-diagram-node][data-focused]'));
        self::assertStringContainsString('work.do', $focused->filter('[data-flow-graph] [data-diagram-node][data-focused]')->text());
        self::assertStringContainsString('Following work.do', $focused->filter('[data-focus] h2')->text());
        $anchor = $focused->filter('[data-focus-steps] [data-focus-anchor]');
        self::assertStringStartsWith('On the graph, work.do and its handler class@anonymous::handle are one node.', $anchor->text());
        self::assertSame('/flow?focus=orders:handler:work.do.handler', $anchor->filter('a')->attr('href'));
        self::assertNotContains('class@anonymous::handle', $focused->filter('[data-focus-downstream] a')->each(fn (Crawler $link) => $link->text()));
        self::assertStringStartsWith('The path as a list: 0 nodes before, 0 after', $focused->filter('[data-focus-steps] > summary')->text());

        $handler = $client->request('GET', (string) $anchor->filter('a')->attr('href'));

        self::assertSame('On the graph, class@anonymous::handle and the message it takes, work.do, are one node.', $handler->filter('[data-focus-anchor]')->text());
        self::assertNotContains('work.do', $handler->filter('[data-focus-upstream] a')->each(fn (Crawler $link) => $link->text()));
    }

    public function test_a_followed_path_asks_for_the_compact_drawing_and_lists_its_arrows_with_the_path(): void
    {
        $client = $this->ordersAndBilling();

        $page = $client->request('GET', '/flow');
        $focused = $this->follow(client: $client, page: $page, service: 'billing', titleEnding: '::create');

        self::assertCount(0, $page->filter('[data-flow-graph][data-diagram-compact]'));
        self::assertCount(1, $page->filter('[data-flow-graph] details[data-diagram-edges]'));
        self::assertCount(1, $page->filter('[data-flow-find] button.pri'));
        self::assertCount(1, $focused->filter('[data-flow-graph][data-diagram-compact]'));
        self::assertCount(0, $focused->filter('[data-flow-graph] details[data-diagram-edges]'));
        $arrows = count($focused->filter('[data-flow-graph] [data-diagram-edge]'));
        self::assertGreaterThan(0, $arrows);
        self::assertSame($arrows . ' arrows as a list', $focused->filter('[data-focus-steps] details[data-diagram-edges] > summary')->text());
        self::assertCount($arrows, $focused->filter('[data-focus-steps] details[data-diagram-edges] li'));
        self::assertCount(0, $focused->filter('[data-flow-find] button.pri'));
    }

    public function test_a_service_whose_answer_is_stale_says_so_on_its_name_in_the_graph(): void
    {
        $client = $this->ordersAndBilling();

        self::assertCount(0, $client->request('GET', '/flow?view=detail')->filter('[data-diagram-group][data-lane-note]'));

        $this->advanceTimeBy(70);
        $client->request('GET', '/flow?view=detail');
        $this->advanceTimeBy(20);
        $stale = $client->request('GET', '/flow?focus=' . urlencode('orders:message:order.place'));

        self::assertCount(2, $stale->filter('[data-notice="stale"]'));
        foreach (['orders', 'billing'] as $service) {
            self::assertMatchesRegularExpression('/^stale, last answer \\d+ s ago$/', (string) $stale->filter('[data-diagram-group][data-service="' . $service . '"]')->attr('data-lane-note'));
            self::assertMatchesRegularExpression('/^' . $service . ' · stale, last answer \\d+ s ago$/', $stale->filter('[data-diagram-group][data-service="' . $service . '"] > h3')->text());
        }
    }

    public function test_the_steps_name_a_distributed_node_as_the_graph_does(): void
    {
        $client = $this->ordersAndBilling();

        $focused = $this->follow(client: $client, page: $client->request('GET', '/flow'), service: 'billing', titleEnding: '::create');

        self::assertSame(['invoice.created Distributed event · billing', 'class@anonymous::whenInvoiceCreated Distributed event handler · orders'], $focused->filter('[data-focus-downstream] li')->each(fn (Crawler $step) => $step->text()));
        self::assertSame(['order.place Command · orders', 'class@anonymous::place Command handler · orders'], $focused->filter('[data-focus-upstream] li')->each(fn (Crawler $step) => $step->text()));
    }

    private function follow(KernelBrowser $client, Crawler $page, string $service, string $titleEnding): Crawler
    {
        $matching = array_values(array_filter(Diagram::fromPage($page)->nodes, fn (array $node) => $node['service'] === $service && str_ends_with((string) $node['title'], $titleEnding)));
        self::assertCount(1, $matching);

        $focused = $client->request('GET', (string) $matching[0]['href']);
        self::assertResponseIsSuccessful();

        return $focused;
    }

    /**
     * @return array<string, list<string>>
     */
    private function labelsByService(Diagram $diagram): array
    {
        $labels = [];
        foreach ($diagram->nodes as $node) {
            $labels[$node['service']][] = (string) preg_replace('/_\d+$/', '', $node['label']);
        }
        ksort($labels);

        return array_map(function (array $serviceLabels): array {
            sort($serviceLabels);

            return $serviceLabels;
        }, $labels);
    }
}
