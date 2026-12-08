<?php

declare(strict_types=1);

namespace App\Tests\Awaited;

use App\Tests\Support\DeadLetterServicesTrait;
use App\Tests\Support\ReleasingWebTestCase;
use App\Tests\Support\RespondingWhileWaitingTrait;
use App\Tests\Support\TracedServicesTrait;
use DateTimeImmutable;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Api\Tracing\SpanContext;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;

/**
 * @internal
 */
final class AwaitedRequestsTest extends ReleasingWebTestCase
{
    use TracedServicesTrait;
    use DeadLetterServicesTrait {
        TracedServicesTrait::pulseWebClient insteadof DeadLetterServicesTrait;
    }
    use RespondingWhileWaitingTrait;

    public function test_a_page_view_renders_the_fresh_snapshot_in_the_same_response_when_the_service_answers(): void
    {
        $this->configurePulseWithServices('orders');
        $this->awaitRepliesFor(30);
        $client = $this->pulseClient();
        $this->respondWhileWaiting($client->getKernel(), ['orders' => $this->realService('orders')]);

        $crawler = $client->request('GET', '/services');

        self::assertSame('connected', $this->serviceStatusOf($crawler, 'orders'));
        self::assertCount(0, $crawler->filter('meta[http-equiv="refresh"]'));
    }

    public function test_a_service_that_does_not_answer_returns_after_the_timeout_and_falls_back_to_waiting(): void
    {
        $this->configurePulseWithServices('orders');
        $this->awaitRepliesFor(2);
        $client = $this->pulseClient();
        $clock = $this->pinnedWaitClock();

        $crawler = $client->request('GET', '/services');

        self::assertEquals(new DateTimeImmutable('2026-10-20 12:00:02'), $clock->now());
        self::assertSame('waiting', $this->serviceStatusOf($crawler, 'orders'));
        self::assertCount(1, $crawler->filter('meta[http-equiv="refresh"]'));
    }

    public function test_a_page_waits_for_an_answer_no_longer_than_the_reply_timeout_after_which_the_service_counts_as_not_answering(): void
    {
        $this->configurePulseWithServices('orders');
        $this->awaitRepliesFor(30);
        $client = $this->pulseClient();
        $clock = $this->pinnedWaitClock();

        $client->request('GET', '/services');

        self::assertEquals(new DateTimeImmutable('2026-10-20 12:00:10'), $clock->now());
    }

    public function test_the_wait_is_one_budget_for_every_service_not_one_per_service(): void
    {
        $this->configurePulseWithServices('orders', 'billing', 'shipping');
        $this->awaitRepliesFor(2);
        $client = $this->pulseClient();
        $clock = $this->pinnedWaitClock();

        $client->request('GET', '/services');

        self::assertEquals(new DateTimeImmutable('2026-10-20 12:00:02'), $clock->now());
    }

    public function test_a_refresh_is_answered_by_a_service_that_tracks_its_own_flows(): void
    {
        $this->configurePulseWithServices('orders', 'billing', 'shipping');
        $this->awaitRepliesFor(30);
        $client = $this->pulseClient();
        $this->respondWhileWaiting($client->getKernel(), ['orders' => $this->tracedOrders(), 'billing' => $this->realService('billing'), 'shipping' => $this->realService('shipping')]);

        $client->request('POST', '/refresh');
        $crawler = $client->followRedirect();

        self::assertSame('connected', $this->serviceStatusOf($crawler, 'orders'));
        self::assertCount(0, $crawler->filter('[data-service="orders"] [data-status="waiting"]'));
    }

    public function test_deleting_dead_letters_renders_the_snapshot_without_them_in_the_same_response(): void
    {
        $this->configurePulseWithServices('orders');
        $this->awaitRepliesFor(30);
        $client = $this->pulseClient();
        $orders = $this->serviceWithDeadLetters('orders');
        $this->failOrder($orders, 'order.place', 1);
        $this->failOrder($orders, 'order.place', 2);
        $this->respondWhileWaiting($client->getKernel(), ['orders' => $orders]);

        $list = $client->request('GET', '/dead-letters?view=groups');
        self::assertCount(2, $list->filter('[data-dead-letter]'));
        $confirmation = $client->request('POST', '/dead-letters/actions', ['action' => 'delete', 'scope' => 'ids', 'selected' => ['orders' => $list->filter('[data-dead-letter] input[name="selected[orders][]"]')->each(static fn (Crawler $box) => $box->attr('value'))]]);
        $client->submit($confirmation->filter('[data-confirm-delete] button')->form());
        $after = $client->followRedirect();

        self::assertCount(0, $after->filter('[data-dead-letter]'));
        self::assertCount(0, $after->filter('meta[http-equiv="refresh"]'));
    }

    public function test_deleting_a_failure_says_how_many_failed_messages_were_deleted_once_the_service_answers(): void
    {
        $this->configurePulseWithServices('orders');
        $this->awaitRepliesFor(30);
        $client = $this->pulseClient();
        $orders = $this->serviceWithDeadLetters('orders');
        $this->failOrder($orders, 'order.place', 1);
        $this->failOrder($orders, 'order.place', 2);
        $this->failOrder($orders, 'order.cancel', 3);
        $this->respondWhileWaiting($client->getKernel(), ['orders' => $orders]);

        $list = $client->request('GET', '/dead-letters?view=groups');
        $confirmation = $client->submit($list->filter('[data-group][data-message-name="order.place"] [data-group-delete]')->form());
        $client->submit($confirmation->filter('[data-confirm-delete] button')->form());
        $notice = $client->followRedirect();

        self::assertSame('2', $notice->filter('[data-notice] [data-affected]')->text());
        self::assertStringContainsString('deleted 2 failed messages', preg_replace('/\s+/', ' ', $notice->filter('[data-notice]')->text()));
        self::assertStringContainsString('RuntimeException', $notice->filter('[data-notice]')->text());
    }

    public function test_the_trace_list_of_a_flow_type_is_rendered_in_the_same_response_when_the_service_answers(): void
    {
        $this->configurePulseWithServices('orders', 'billing', 'shipping');
        $this->awaitRepliesFor(30);
        $client = $this->pulseClient();
        $orders = $this->tracedOrders();
        $orders->sendCommandWithRouting('order.place', ['orderId' => 1]);
        $orders->sendCommandWithRouting('order.place', ['orderId' => 2]);
        $this->respondWhileWaiting($client->getKernel(), ['orders' => $orders, 'billing' => $this->realService('billing'), 'shipping' => $this->realService('shipping')]);

        $crawler = $client->request('GET', '/traces/orders/order.place');

        self::assertCount(2, $crawler->filter('[data-trace]'));
        self::assertCount(0, $crawler->filter('[data-waiting]'));
    }

    public function test_a_fan_out_renders_each_service_only_once_its_own_reply_was_processed(): void
    {
        $this->configurePulseWithServices('orders', 'billing');
        $this->awaitRepliesFor(30);
        $client = $this->pulseClient();
        $clock = $this->respondWhileWaiting($client->getKernel(), ['orders' => $this->realService('orders'), 'billing' => $this->realService('billing')], ['billing' => 6]);

        $crawler = $client->request('GET', '/services');

        self::assertSame('2026-10-20 12:00:06', $clock->now()->format('Y-m-d H:i:s'));
        self::assertSame('connected', $this->serviceStatusOf($crawler, 'orders'));
        self::assertSame('connected', $this->serviceStatusOf($crawler, 'billing'));
    }

    public function test_a_fan_out_renders_the_fast_service_fresh_and_the_slow_one_as_waiting_when_the_budget_ends(): void
    {
        $this->configurePulseWithServices('orders', 'billing');
        $this->awaitRepliesFor(4);
        $client = $this->pulseClient();
        $clock = $this->respondWhileWaiting($client->getKernel(), ['orders' => $this->realService('orders'), 'billing' => $this->realService('billing')], ['billing' => 30]);

        $crawler = $client->request('GET', '/services');

        self::assertEquals(new DateTimeImmutable('2026-10-20 12:00:04'), $clock->now());
        self::assertSame('connected', $this->serviceStatusOf($crawler, 'orders'));
        self::assertSame('waiting', $this->serviceStatusOf($crawler, 'billing'));
    }

    public function test_a_trace_search_renders_each_service_only_once_its_own_reply_was_processed(): void
    {
        $traceId = '55555555555555555555555555555555';
        $inTrace = [MessageHeaders::TRACEPARENT => (new SpanContext($traceId, 'aaaaaaaaaaaaaaaa'))->toTraceparent()];
        $this->configurePulseWithServices('orders', 'billing', 'shipping');
        $this->awaitRepliesFor(40);
        $client = $this->pulseClient();
        $orders = $this->tracedOrders();
        $orders->sendCommandWithRouting('order.place', ['orderId' => 1], metadata: $inTrace);
        $billing = $this->tracedBilling();
        $billing->sendCommandWithRouting('invoice.create', 'payload', metadata: $inTrace);
        $clock = $this->respondWhileWaiting($client->getKernel(), ['orders' => $orders, 'shipping' => $this->realService('shipping'), 'billing' => $billing], ['billing' => 6]);

        $crawler = $client->request('GET', '/traces/trace/' . $traceId);

        self::assertSame('2026-10-20 12:00:06', $clock->now()->format('Y-m-d H:i:s'));
        self::assertCount(1, $crawler->filter('[data-service-state="orders"][data-state="answered"]'));
        self::assertCount(1, $crawler->filter('[data-service-state="billing"][data-state="answered"]'));
        self::assertCount(0, $crawler->filter('meta[http-equiv="refresh"]'));
    }

    private function pulseClient(): KernelBrowser
    {
        $client = static::createClient();
        $client->disableReboot();
        $this->setUpPulseDatabase($client->getKernel());

        return $client;
    }
}
