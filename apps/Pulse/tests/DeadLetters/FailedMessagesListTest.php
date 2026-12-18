<?php

declare(strict_types=1);

namespace App\Tests\DeadLetters;

use App\Tests\Support\DeadLetterServicesTrait;
use App\Tests\Support\ReleasingWebTestCase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;

/**
 * @internal
 */
final class FailedMessagesListTest extends ReleasingWebTestCase
{
    use DeadLetterServicesTrait;

    public function test_the_failed_messages_page_lists_each_failed_message_with_a_replay_and_a_delete_button(): void
    {
        $client = $this->pulseWithFailures();

        $list = $this->freshView($client, '/dead-letters');

        $rows = $list->filter('[data-failed-message]');
        self::assertCount(3, $rows);
        $rows->each(static function (Crawler $row): void {
            self::assertSame('orders', $row->attr('data-service'));
            self::assertCount(1, $row->filter('button[data-replay-one]'));
            self::assertCount(1, $row->filter('button[data-delete-one]'));
            self::assertMatchesRegularExpression('/(Runtime|Logic)Exception/', $row->text());
            self::assertMatchesRegularExpression('/^(Runtime|Logic)Exception$/', (string) $row->filter('[data-failure-class]')->attr('title'));
        });
        self::assertCount(0, $list->filter('[data-group]'));
        self::assertCount(0, $list->filter('[data-filter-form] [data-more-filters]'));
        self::assertCount(0, $list->filter('[data-filter-actions]'));
    }

    public function test_a_row_tells_messages_of_the_same_name_apart_by_their_id_and_keeps_the_whole_exception_message(): void
    {
        $client = $this->pulseWithFailures();

        $list = $this->freshView($client, '/dead-letters');

        $places = $list->filter('[data-failed-message][data-message-name="order.place"]');
        self::assertSame($places->extract(['data-message-id']), $places->filter('[data-row-message-id]')->each(static fn (Crawler $id): string => $id->text()));
        self::assertEqualsCanonicalizing(['place failed for order 3', 'place failed for order 1'], $places->filter('[data-failure-message]')->each(static fn (Crawler $message): string => $message->text()));
    }

    public function test_the_list_says_what_replay_and_delete_do_before_they_are_pressed_and_where_to_select_several(): void
    {
        $client = $this->pulseWithFailures();

        $list = $this->freshView($client, '/dead-letters');

        self::assertSame('These messages still failed after their retries. Open one to see why. Replay sends it back to its channel right away, to be handled again. Delete removes it for good, after you confirm.', $list->filter('.lead')->text());
        self::assertStringContainsString('select several messages', $list->filter('[data-view-bar] [data-bulk-hint]')->text());
        $row = $list->filter('[data-failed-message]')->first();
        self::assertSame('/dead-letters/orders/' . $row->attr('data-message-id'), $row->filter('a[data-open-one]')->attr('href'));
    }

    public function test_a_service_that_answered_seconds_ago_is_connected_while_pulse_asks_it_again(): void
    {
        $client = $this->pulseWithFailures();
        $this->freshView($client, '/dead-letters');
        $this->advanceTimeBy(5);
        $client->request('POST', '/refresh');

        foreach (['/dead-letters', '/dead-letters?view=groups'] as $uri) {
            self::assertStringEndsWith('· connected · asking again now', trim($client->request('GET', $uri)->filter('[data-service-section="orders"] .service-head')->children('span')->text()));
        }
    }

    public function test_replay_on_one_row_replays_only_that_message(): void
    {
        $client = $this->pulseWithFailures();
        $list = $this->freshView($client, '/dead-letters');
        $this->work->failing = false;
        $cancel = $list->filter('[data-failed-message][data-message-name="order.cancel"]');

        $client->submit($cancel->filter('button[data-replay-one]')->form());
        $this->deliver($client);
        $this->replayWorkOf($this->services['orders']);

        self::assertSame(['order.cancel:2'], $this->work->handled);
    }

    public function test_delete_on_one_row_asks_for_confirmation_and_deletes_only_that_message(): void
    {
        $client = $this->pulseWithFailures();
        $list = $this->freshView($client, '/dead-letters');
        $cancel = $list->filter('[data-failed-message][data-message-name="order.cancel"]');

        $confirmation = $client->submit($cancel->filter('button[data-delete-one]')->form());
        $client->submit($confirmation->filter('[data-confirm-delete] button')->form());
        $this->deliver($client);

        $names = $this->freshView($client, '/dead-letters')->filter('[data-failed-message]')->each(static fn (Crawler $row) => $row->attr('data-message-name'));
        self::assertSame(['order.place', 'order.place'], $names);
    }

    public function test_grouping_filters_and_bulk_actions_are_one_click_away(): void
    {
        $client = $this->pulseWithFailures();
        $list = $this->freshView($client, '/dead-letters');

        $grouped = $client->click($list->filter('a[data-view-groups]')->link());

        self::assertSame('Single messages', $list->filter('[data-view-bar] strong')->first()->text());
        self::assertSame('Failure groups & bulk actions', $grouped->filter('[data-view-bar] strong')->first()->text());
        self::assertSame('true', $list->filter('[data-view-bar] strong')->first()->attr('aria-current'));
        self::assertSame('true', $grouped->filter('[data-view-bar] strong')->first()->attr('aria-current'));
        self::assertSame('Clear selection', $grouped->filter('[data-selection-bar] [data-clear-selection]')->text());
        self::assertSame('Failure groups & bulk actions', $list->filter('[data-view-groups]')->text());
        self::assertSame('Single messages', $grouped->filter('[data-view-list]')->text());
        self::assertStringContainsString('Entire failure group', $grouped->filter('[data-group]')->first()->text());
        self::assertCount(2, $grouped->filter('[data-group]'));
        self::assertCount(1, $grouped->filter('[data-filter-form] [data-more-filters]'));
        self::assertCount(1, $grouped->filter('[data-filter-actions]'));
        self::assertCount(1, $grouped->filter('a[data-view-list]'));
    }

    public function test_a_filter_opens_the_grouped_view(): void
    {
        $client = $this->pulseWithFailures();
        $this->freshView($client, '/dead-letters');

        $crawler = $client->request('GET', '/dead-letters?messageName=order.place');

        self::assertCount(1, $crawler->filter('[data-group]'));
    }

    private function pulseWithFailures(): KernelBrowser
    {
        $this->configurePulseWithServices('orders');
        $client = static::createClient();
        $client->disableReboot();
        $this->setUpPulseDatabase($client->getKernel());
        $orders = $this->serviceWithDeadLetters('orders');
        $this->failOrder($orders, 'order.place', 1);
        $this->failOrder($orders, 'order.cancel', 2);
        $this->failOrder($orders, 'order.place', 3);

        return $client;
    }

    private function freshView(KernelBrowser $client, string $uri): Crawler
    {
        $client->request('POST', '/refresh');
        $this->deliver($client);

        return $client->request('GET', $uri);
    }

    private function deliver(KernelBrowser $client): void
    {
        $this->runAllServices();
        $this->runPulseWorker($client->getKernel());
    }
}
