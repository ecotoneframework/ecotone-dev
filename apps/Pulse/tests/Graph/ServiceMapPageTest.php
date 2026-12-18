<?php

declare(strict_types=1);

namespace App\Tests\Graph;

use App\Tests\Support\Diagram;
use App\Tests\Support\DistributedServicesTrait;
use App\Tests\Support\ReleasingWebTestCase;

/**
 * @internal
 */
final class ServiceMapPageTest extends ReleasingWebTestCase
{
    use DistributedServicesTrait;

    public function test_the_service_map_shows_which_service_sends_commands_to_which_over_which_channel(): void
    {
        $this->configurePulseWithServices('orders', 'billing');
        $client = $this->pulseWebClient();
        $this->pulseHavingHeardFrom($client, ['orders' => $this->ordersSendingInvoiceCommandToBilling(), 'billing' => $this->billingCreatingInvoices()]);

        $crawler = $client->request('GET', '/service-map');

        self::assertResponseIsSuccessful();
        $route = $crawler->filter('[data-command-route="orders>billing"]');
        self::assertCount(1, $route);
        self::assertStringContainsString($this->serviceChannels['billing'], $route->text());
        self::assertStringContainsString('invoice.*', $crawler->filter('[data-event-subscription="orders"]')->text());
    }

    public function test_a_command_route_on_the_diagram_is_labelled_with_what_travels_and_over_which_channel(): void
    {
        $this->configurePulseWithServices('orders', 'billing');
        $client = $this->pulseWebClient();
        $this->pulseHavingHeardFrom($client, ['orders' => $this->ordersSendingInvoiceCommandToBilling(), 'billing' => $this->billingCreatingInvoices()]);

        $crawler = $client->request('GET', '/service-map');

        self::assertTrue(Diagram::fromPage($crawler)->hasEdge('', 'orders', 'commands over channel ' . $this->serviceChannels['billing'], '', 'billing', Diagram::SOLID));
    }

    public function test_a_consistent_service_map_has_no_mismatches(): void
    {
        $this->configurePulseWithServices('orders', 'billing');
        $client = $this->pulseWebClient();
        $this->pulseHavingHeardFrom($client, ['orders' => $this->ordersSendingInvoiceCommandToBilling(), 'billing' => $this->billingCreatingInvoices()]);

        $crawler = $client->request('GET', '/service-map');

        self::assertCount(0, $crawler->filter('[data-mismatch]'));
    }

    public function test_the_service_map_lists_every_kind_of_mismatch(): void
    {
        $this->configurePulseWithServices('orders', 'billing');
        $client = $this->pulseWebClient();
        $this->pulseHavingHeardFrom($client, ['orders' => $this->ordersWithMismatches(), 'billing' => $this->serviceHandlingCommandX('billing')]);

        $crawler = $client->request('GET', '/service-map');

        $mismatches = $crawler->filter('[data-mismatch]')->each(fn ($mismatch) => $mismatch->attr('data-mismatch') . ': ' . $mismatch->filter('[data-problem-text]')->text() . ' | ' . $mismatch->filter('[data-problem-fix]')->text());
        self::assertContains('unconfigured-command-target: orders maps commands for shipping, which is not configured in Pulse. | What to change: Add shipping to PULSE_SERVICES, or remove the command mapping from the Service Map of orders.', $mismatches);
        self::assertContains('unmapped-command-target: orders sends commands to billing, but its Service Map has no command mapping for billing. | What to change: Add DistributedServiceMap::initialize()->withCommandMapping(\'billing\', <channel>) to a #[ServiceContext] of orders.', $mismatches);
        self::assertContains('unsubscribed-event: orders publishes order.placed, but no service subscribes to it. | What to change: Add a #[Distributed] #[EventHandler(\'order.placed\')] to a service and a withEventMapping() entry whose keys match order.placed.', $mismatches);
        self::assertContains('unpublished-subscription: orders subscribes to refund.*, but no service publishes an event matching it. | What to change: Publish it with DistributedBus::publishEvent(), or remove refund.* from withEventMapping().', $mismatches);
    }

    public function test_the_service_map_diagram_keeps_services_with_similar_or_reserved_names_apart(): void
    {
        $this->configurePulseWithServices('orders', 'a-b', 'a_b', 'end');
        $client = $this->pulseWebClient();
        $this->pulseHavingHeardFrom($client, ['orders' => $this->ordersMappingCommandsTo('a-b', 'a_b', 'end')]);

        $crawler = $client->request('GET', '/service-map');

        $diagram = Diagram::fromPage($crawler);
        self::assertCount(4, $crawler->filter('[data-service-map] [data-diagram-node]'));
        self::assertCount(4, $diagram->nodes);
        self::assertEqualsCanonicalizing(['orders', 'a-b', 'a_b', 'end'], array_column($diagram->nodes, 'name'));
        self::assertSame(array_keys($diagram->nodes), preg_grep('/^t\d+$/', array_keys($diagram->nodes)));
        self::assertSame([], $diagram->services);
        foreach (['a-b', 'a_b', 'end'] as $target) {
            self::assertTrue($diagram->hasEdge('', 'orders', 'commands over channel ' . $this->serviceChannels[$target], '', $target, Diagram::SOLID));
        }
    }

    public function test_event_mismatches_are_withheld_while_a_configured_service_is_not_answering(): void
    {
        $this->configurePulseWithServices('orders', 'billing');
        $client = $this->pulseWebClient();
        $this->pulseHavingHeardFrom($client, ['orders' => $this->ordersSendingInvoiceCommandToBilling()]);
        $this->advanceTimeBy(20);

        $crawler = $client->request('GET', '/service-map');

        self::assertStringContainsString('billing', $crawler->filter('[data-notice="incomplete"]')->text());
        self::assertCount(0, $crawler->filter('[data-mismatch="unpublished-subscription"]'));
        self::assertCount(0, $crawler->filter('[data-mismatch="unsubscribed-event"]'));
        self::assertCount(0, $crawler->filter('[data-mismatch="silent-command-target"]'));
    }

    public function test_a_service_that_never_answered_is_shown_on_the_map_as_not_answering_instead_of_a_mismatch(): void
    {
        $this->configurePulseWithServices('orders', 'billing');
        $client = $this->pulseWebClient();
        $this->pulseHavingHeardFrom($client, ['orders' => $this->ordersSendingInvoiceCommandToBilling()]);
        $this->advanceTimeBy(20);

        $crawler = $client->request('GET', '/service-map');

        self::assertCount(0, $crawler->filter('[data-mismatch]'));
        self::assertSame('not-answering', $crawler->filter('[data-service-map] [data-diagram-node]:contains("billing")')->attr('data-connection'));
        self::assertSame('/services/billing', $crawler->filter('[data-service-map] [data-diagram-node]:contains("billing")')->attr('href'));
        self::assertNull($crawler->filter('[data-service-map] [data-diagram-node]:contains("orders")')->attr('data-connection'));
        self::assertSame('not-answering', $crawler->filter('[data-service-connection="billing"]')->attr('data-connection'));
    }

    public function test_mismatches_of_a_service_whose_answer_is_stale_are_not_reported(): void
    {
        $this->configurePulseWithServices('orders', 'billing');
        $client = $this->pulseWebClient();
        $this->pulseHavingHeardFrom($client, ['orders' => $this->ordersWithMismatches(), 'billing' => $this->serviceHandlingCommandX('billing')]);
        $this->advanceTimeBy(70);
        $client->request('GET', '/service-map');
        $this->advanceTimeBy(20);

        $crawler = $client->request('GET', '/service-map');

        self::assertCount(0, $crawler->filter('[data-mismatch]'));
        self::assertSame('stale', $crawler->filter('[data-service-map] [data-diagram-node]:contains("orders")')->attr('data-connection'));
        self::assertSame('stale', $crawler->filter('[data-service-connection="orders"]')->attr('data-connection'));
    }

    public function test_data_from_a_service_that_stopped_answering_is_marked_stale(): void
    {
        $this->configurePulseWithServices('orders', 'billing');
        $client = $this->pulseWebClient();
        $this->pulseHavingHeardFrom($client, ['orders' => $this->ordersSendingInvoiceCommandToBilling(), 'billing' => $this->billingCreatingInvoices()]);
        $this->advanceTimeBy(70);
        $client->request('GET', '/service-map');
        $this->advanceTimeBy(20);

        $crawler = $client->request('GET', '/service-map');

        self::assertSame('true', $crawler->filter('[data-command-route="orders>billing"]')->attr('data-stale'));
        self::assertSame('true', $crawler->filter('[data-event-subscription="orders"]')->attr('data-stale'));
        self::assertCount(2, $crawler->filter('[data-notice="stale"]'));
        self::assertStringStartsWith('Mapping checks are incomplete: ', $crawler->filter('[data-verdict-sentence]')->text());
        self::assertStringContainsString('not checked', $crawler->filter('[data-verdict-sentence]')->text());
        self::assertStringNotContainsString('No command mismatches', $crawler->filter('main')->text());
        self::assertCount(0, $crawler->filter('[data-mismatch="silent-command-target"]'));
    }
}
