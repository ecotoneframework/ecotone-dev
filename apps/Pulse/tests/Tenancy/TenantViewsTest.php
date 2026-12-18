<?php

declare(strict_types=1);

namespace App\Tests\Tenancy;

use App\Tests\Support\FailureRepliesTrait;
use App\Tests\Support\MultiTenantServicesTrait;
use App\Tests\Support\OpenedConnections;
use App\Tests\Support\ReleasingWebTestCase;
use Ecotone\Api\Messaging\MessageHeaders;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;

/**
 * @internal
 */
final class TenantViewsTest extends ReleasingWebTestCase
{
    use MultiTenantServicesTrait;
    use FailureRepliesTrait;

    private const QUEUE = 'pulse_tenant_queue';

    protected function tearDown(): void
    {
        @unlink(self::unpreparedDatabaseFile());
        parent::tearDown();
    }

    public function test_the_depth_of_a_channel_is_measured_per_tenant(): void
    {
        $client = $this->pulseWithTenants();
        $this->queueOrders('tenant_a', 3);
        $this->queueOrders('tenant_b', 1);

        $hub = $this->refreshedView($client, '/services/orders/channels');

        self::assertSame('3', $hub->filter('[data-hub-tenants] tr[data-channel="' . self::QUEUE . '"][data-tenant="tenant_a"] [data-ready]')->text());
        self::assertSame('1', $hub->filter('[data-hub-tenants] tr[data-channel="' . self::QUEUE . '"][data-tenant="tenant_b"] [data-ready]')->text());
    }

    public function test_the_scheduled_messages_of_a_tenant_channel_are_listed_for_the_chosen_tenant_only(): void
    {
        $client = $this->pulseWithTenants();
        $this->services['orders']->sendCommandWithRouting('order.queue', ['orderId' => 41], metadata: ['tenant' => 'tenant_a', MessageHeaders::DELIVERY_DELAY => 3_600_000]);
        $channels = $this->refreshedView($client, '/services/orders/channels');
        $ofTenantA = '/services/orders/channels/' . self::QUEUE . '/delayed?tenant=tenant_a';
        $ofTenantB = '/services/orders/channels/' . self::QUEUE . '/delayed?tenant=tenant_b';

        $client->request('GET', $ofTenantA);
        $client->request('GET', $ofTenantB);
        $this->deliver($client);

        self::assertSame($ofTenantA, $channels->filter('[data-hub-tenants] tr[data-channel="' . self::QUEUE . '"][data-tenant="tenant_a"] a[data-delayed-messages]')->attr('href'));
        self::assertStringContainsString('i:41;', $client->request('GET', $ofTenantA)->filter('[data-delayed-payload]')->text());
        self::assertCount(0, $client->request('GET', $ofTenantB)->filter('[data-delayed-message]'));
    }

    public function test_the_scheduled_messages_of_a_tenant_channel_ask_for_a_tenant_first(): void
    {
        $client = $this->pulseWithTenants();
        $this->refreshedView($client, '/services/orders/channels');

        $crawler = $client->request('GET', '/services/orders/channels/' . self::QUEUE . '/delayed');

        self::assertSame(['tenant_a', 'tenant_b'], $crawler->filter('[data-delayed-needs-tenant] a[data-delayed-tenant]')->each(static fn ($link): string => $link->text()));
        self::assertCount(0, $crawler->filter('[data-waiting]'));
    }

    public function test_a_channel_is_not_draining_in_the_tenant_whose_ready_count_stopped_going_down_only(): void
    {
        $client = $this->pulseWithTenants();
        $this->queueOrders('tenant_a', 3);
        $this->queueOrders('tenant_b', 3);
        $this->refreshedView($client, '/');
        $this->advanceTimeBy(200);
        $consumed = $this->consumeOneOrderFromTheQueue();
        $idle = $consumed === 'tenant_a' ? 'tenant_b' : 'tenant_a';
        $this->refreshedView($client, '/');
        $this->advanceTimeBy(200);

        $home = $this->refreshedView($client, '/');

        self::assertSame(['/services/orders/channels?tenant=' . $idle], $this->problemsOf($home, 'orders@' . $idle, 'channel-not-draining', self::QUEUE));
        self::assertSame([], $this->problemsOf($home, 'orders@' . $consumed, 'channel-not-draining', self::QUEUE));
    }

    public function test_tables_missing_in_one_tenant_are_reported_for_that_tenant_only(): void
    {
        $client = $this->pulseWithUnpreparedTenantB();

        $home = $this->refreshedView($client, '/');
        $hubOfTenantA = $client->request('GET', '/services/orders/configuration?tenant=tenant_a');
        $hubOfTenantB = $client->request('GET', '/services/orders/configuration?tenant=tenant_b');

        self::assertSame([], $this->problemsOf($home, 'orders@tenant_a', 'table-missing'));
        self::assertNotSame([], $this->problemsOf($home, 'orders@tenant_b', 'table-missing'));
        self::assertCount(0, $hubOfTenantA->filter('[data-hub-setup] [data-setup-missing]'));
        self::assertGreaterThan(0, $hubOfTenantB->filter('[data-hub-setup] [data-setup-missing]')->count());
    }

    public function test_the_overview_channels_and_configuration_of_a_tenant_open_under_the_service_at_tenant_address_as_the_other_pages_do(): void
    {
        $client = $this->pulseWithUnpreparedTenantB();
        $this->refreshedView($client, '/');

        foreach (['', '/channels', '/configuration'] as $page) {
            $byAddress = $client->request('GET', '/services/orders@tenant_b' . $page);
            self::assertResponseIsSuccessful();
            $byParameter = $client->request('GET', '/services/orders' . $page . '?tenant=tenant_b');

            self::assertSame($byParameter->filter('h1')->text(), $byAddress->filter('h1')->text());
        }
        self::assertGreaterThan(0, $client->request('GET', '/services/orders@tenant_b/configuration')->filter('[data-hub-setup] [data-setup-missing]')->count());
    }

    public function test_a_snapshot_the_service_refused_for_one_tenant_shows_on_that_tenant_only(): void
    {
        $client = $this->pulseWithTenants();
        $this->refreshedView($client, '/');

        $this->serviceRefuses('orders', 'ecotone.pulse.snapshot', 'tenant_a database is down', tenant: 'tenant_a');
        $this->runPulseWorker($client->getKernel());
        $home = $client->request('GET', '/');
        $hubOfTenantA = $client->request('GET', '/services/orders?tenant=tenant_a');
        $hubOfTenantB = $client->request('GET', '/services/orders?tenant=tenant_b');

        self::assertCount(1, $this->problemsOf($home, 'orders@tenant_a', 'snapshot-refused'));
        self::assertSame([], $this->problemsOf($home, 'orders@tenant_b', 'snapshot-refused'));
        self::assertStringContainsString('tenant_a database is down', $hubOfTenantA->filter('[data-snapshot-refusal]')->text());
        self::assertCount(0, $hubOfTenantB->filter('[data-snapshot-refusal]'));
    }

    public function test_a_dead_letter_action_the_service_refused_for_one_tenant_shows_on_the_dead_letters_page(): void
    {
        $client = $this->pulseWithTenants();
        $this->failOrderOfTenant($this->services['orders'], 'tenant_a', 1);
        $list = $this->refreshedView($client, '/dead-letters?view=groups');
        $messageId = $list->filter('[data-dead-letter]')->first()->filter('input[type="checkbox"]')->attr('value');

        $client->request('POST', '/dead-letters/actions', ['action' => 'replay', 'scope' => 'ids', 'selected' => ['orders@tenant_a' => [$messageId]]]);
        $this->serviceRefuses('orders', 'ecotone.pulse.dead_letter.replay', 'replay refused for a', tenant: 'tenant_a');
        $this->runPulseWorker($client->getKernel());
        $page = $client->followRedirect();

        self::assertStringContainsString('The replay was refused by orders@tenant_a: replay refused for a', $page->filter('[data-notice-error]')->text());
        self::assertCount(0, $page->filter('[data-service-refusal="orders@tenant_b"]'));
    }

    public function test_a_failed_message_of_a_tenant_opens_the_flow_graph_with_its_handler_marked_and_leads_back_to_that_tenant(): void
    {
        $client = $this->pulseWithTenants();
        $this->failOrderOfTenant($this->services['orders'], 'tenant_a', 1);
        $list = $this->refreshedView($client, '/dead-letters?view=groups');
        $detail = $client->click($list->filter('[data-dead-letter] a')->link());

        $graph = $client->click($detail->filter('a[data-view-graph]')->link());
        $back = $graph->filter('[data-problem="failed-message"] [data-problem-action]')->link()->getUri();

        self::assertSame(['order.place'], $graph->filter('[data-diagram-node][data-failed-message]')->each(static fn (Crawler $node): string => $node->filter('[data-diagram-label]')->text()));
        self::assertSame(parse_url($detail->getUri(), PHP_URL_PATH), parse_url($back, PHP_URL_PATH));
        self::assertStringContainsString('/dead-letters/orders@tenant_a/', urldecode($back));
    }

    public function test_the_home_board_and_the_tenant_pages_show_the_dead_letters_of_their_own_tenant(): void
    {
        $client = $this->pulseWithTenants();
        $this->failOrderOfTenant($this->services['orders'], 'tenant_a', 1);
        $this->failOrderOfTenant($this->services['orders'], 'tenant_a', 2);

        $home = $this->refreshedView($client, '/');
        $hubOfTenantA = $client->request('GET', '/services/orders?tenant=tenant_a');
        $hubOfTenantB = $client->request('GET', '/services/orders?tenant=tenant_b');

        self::assertCount(1, $this->problemsOf($home, 'orders@tenant_a', 'dead-letters'));
        self::assertSame([], $this->problemsOf($home, 'orders@tenant_b', 'dead-letters'));
        self::assertStringContainsString('2 order.place messages failed', $hubOfTenantA->filter('[data-hub-problems] [data-failure] [data-problem-text]')->text());
        self::assertCount(0, $hubOfTenantB->filter('[data-hub-problems] [data-failure]'));
    }

    public function test_a_tenant_keeps_its_dead_letters_and_channel_depth_after_a_refresh_that_changed_nothing(): void
    {
        $client = $this->pulseWithTenants();
        $this->failOrderOfTenant($this->services['orders'], 'tenant_a', 1);
        $this->queueOrders('tenant_a', 3);
        $this->queueOrders('tenant_b', 1);
        $this->refreshedView($client, '/');

        $home = $this->refreshedView($client, '/');
        $channels = $client->request('GET', '/services/orders/channels');

        self::assertCount(1, $this->problemsOf($home, 'orders@tenant_a', 'dead-letters'));
        self::assertSame([], $this->problemsOf($home, 'orders@tenant_b', 'dead-letters'));
        self::assertSame('3', $channels->filter('[data-hub-tenants] tr[data-channel="' . self::QUEUE . '"][data-tenant="tenant_a"] [data-ready]')->text());
        self::assertSame('1', $channels->filter('[data-hub-tenants] tr[data-channel="' . self::QUEUE . '"][data-tenant="tenant_b"] [data-ready]')->text());
    }

    private function pulseWithUnpreparedTenantB(): KernelBrowser
    {
        return $this->pulseWithTenantServices('', OpenedConnections::factory('sqlite:///' . self::unpreparedDatabaseFile()));
    }

    private static function unpreparedDatabaseFile(): string
    {
        return sys_get_temp_dir() . '/ecotone_pulse_unprepared_tenant_b_' . getmypid() . '.db';
    }

    private function queueOrders(string $tenant, int $count): void
    {
        for ($order = 1; $order <= $count; $order++) {
            $this->services['orders']->sendCommandWithRouting('order.queue', ['orderId' => $order], metadata: ['tenant' => $tenant]);
        }
    }

    private function consumeOneOrderFromTheQueue(): string
    {
        $this->services['orders']->runConsoleCommand('ecotone:run', ['consumerName' => self::QUEUE, 'handledMessageLimit' => 1, 'executionTimeLimit' => 1000]);
        self::assertCount(1, $this->tenantWork->queued);

        return explode(':', $this->tenantWork->queued[0])[0];
    }

    /**
     * @return list<string>
     */
    private function problemsOf(Crawler $home, string $tile, string $kind, ?string $about = null): array
    {
        self::assertSame('connected', $home->filter(sprintf('[data-tile="%s"] [data-status]', $tile))->attr('data-status'));

        $links = $home->filter(sprintf('[data-tile="%s"] [data-problem="%s"] a', $tile, $kind))->reduce(static fn (Crawler $link): bool => $about === null || str_contains($link->text(), $about));

        return $links->each(static fn (Crawler $link): string => (string) $link->attr('href'));
    }
}
