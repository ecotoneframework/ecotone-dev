<?php

declare(strict_types=1);

namespace App\Tests\Services;

use App\Tests\Support\ProblemBoardServicesTrait;
use App\Tests\Support\ReleasingWebTestCase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;

/**
 * @internal
 */
final class HomeBoardTest extends ReleasingWebTestCase
{
    use ProblemBoardServicesTrait;

    public function test_a_service_without_problems_says_all_clear(): void
    {
        $client = $this->boardWith(['orders' => null]);

        $crawler = $this->observeBoard($client);

        self::assertSame('All clear', trim($crawler->filter('[data-tile="orders"] [data-all-clear]')->text()));
        self::assertSame('connected', $crawler->filter('[data-tile="orders"] [data-status]')->attr('data-status'));
    }

    public function test_a_service_that_has_not_answered_yet_is_waiting_not_all_clear(): void
    {
        $this->configurePulseWithServices('orders');
        $client = static::createClient();
        $client->disableReboot();
        $this->setUpPulseDatabase($client->getKernel());

        $crawler = $client->request('GET', '/');

        self::assertCount(1, $crawler->filter('[data-tile="orders"] [data-waiting]'));
        self::assertCount(0, $crawler->filter('[data-tile="orders"] [data-all-clear]'));
    }

    public function test_tiles_are_ordered_unreachable_first_then_by_severity_then_problem_count_then_name(): void
    {
        $client = $this->boardWith(['alpha' => null, 'bravo' => null, 'charlie' => null, 'delta' => null, 'echo' => null]);
        $this->boardState['bravo']->deadLetters = ['total' => 1, 'groups' => [$this->failureGroup('A', 1)], 'recent' => []];
        $this->boardState['charlie']->channels = [$this->channel('invoices', 20000)];
        $this->boardState['delta']->channels = [$this->channel('invoices', 20000), $this->channel('emails', 30000)];
        $this->boardState['echo']->deadLetters = ['total' => 1, 'groups' => [$this->failureGroup('A', 1)], 'recent' => []];
        unset($this->boardServices['alpha']);

        $client->request('POST', '/refresh');
        $this->advanceTimeBy(10);
        $crawler = $this->observeBoard($client);

        self::assertSame(['alpha', 'delta', 'charlie', 'bravo', 'echo'], $this->tileOrder($crawler));
    }

    public function test_the_summary_strip_counts_critical_error_warning_and_healthy_tiles(): void
    {
        $client = $this->boardWith(['alpha' => null, 'bravo' => null, 'charlie' => null, 'delta' => null]);
        $this->boardState['alpha']->channels = [$this->channel('invoices', 20000)];
        $this->boardState['bravo']->deadLetters = ['total' => 1, 'groups' => [$this->failureGroup('A', 1)], 'recent' => []];
        $this->boardState['charlie']->channels = [$this->channel('invoices', 2000)];

        $crawler = $this->observeBoard($client);

        self::assertSame('1', $crawler->filter('[data-summary="critical"] b')->text());
        self::assertSame('1', $crawler->filter('[data-summary="error"] b')->text());
        self::assertSame('1', $crawler->filter('[data-summary="warning"] b')->text());
        self::assertSame('1', $crawler->filter('[data-summary="healthy"] b')->text());
        self::assertStringStartsWith('Services by their worst problem: 1 critical · 1 with errors · 1 with warnings', trim((string) preg_replace('/\s+/', ' ', $crawler->filter('[data-verdict-meta]')->text())));
    }

    public function test_the_verdict_names_the_failed_messages_among_other_problems(): void
    {
        $client = $this->boardWith(['alpha' => null]);
        $this->boardState['alpha']->deadLetters = ['total' => 3, 'groups' => [$this->failureGroup('A', 3)], 'recent' => []];
        $this->boardState['alpha']->channels = [$this->channel('invoices', 20000)];

        $crawler = $this->observeBoard($client);

        self::assertSame('1 of 1 services needs attention: alpha has 2 problems, 3 failed messages among them.', $crawler->filter('[data-verdict-sentence]')->text());
        self::assertSame('alpha is connected; 2 problems, 3 failed messages among them, need attention.', $client->request('GET', '/services/alpha')->filter('[data-verdict-sentence]')->text());
    }

    public function test_a_long_exception_message_is_cut_and_can_be_read_whole_on_the_card(): void
    {
        $client = $this->boardWith(['alpha' => null]);
        $message = str_repeat('The payment provider is unavailable. ', 12) . 'Replay it later.';
        $this->boardState['alpha']->deadLetters = ['total' => 2, 'groups' => [['exceptionMessage' => $message] + $this->failureGroup('A', 1), $this->failureGroup('B', 1, 'f-b')], 'recent' => []];

        $cards = $this->observeBoard($client)->filter('[data-home-problems] [data-problem]');

        self::assertStringEndsWith('…', $cards->eq(0)->filter('[data-problem-evidence]')->text());
        self::assertSame($message, $cards->eq(0)->filter('details[data-problem-full] p')->text());
        self::assertCount(0, $cards->eq(1)->filter('[data-problem-full]'));
    }

    public function test_all_clear_says_which_channel_sizes_pulse_does_not_know_instead_of_calling_every_channel_not_stuck(): void
    {
        $client = $this->boardWith(['alpha' => null, 'bravo' => null]);
        $this->boardState['alpha']->channels = [$this->channel('emails', 0), ['ready' => null] + $this->channel('storefront_async', 0)];
        $this->boardState['bravo']->channels = [$this->channel('storefront_async', 0)];

        $crawler = $this->observeBoard($client);

        self::assertSame('ok', $crawler->filter('[data-verdict]')->attr('data-verdict'));
        self::assertSame('All clear: 2 services answered, 3 channels, none known to be stuck, 1 size unknown, no failed messages, no projections.', $crawler->filter('[data-verdict-sentence]')->text());
    }

    public function test_all_clear_claims_nothing_about_channels_when_pulse_knows_no_size(): void
    {
        $client = $this->boardWith(['alpha' => null]);
        $this->boardState['alpha']->channels = [['ready' => null] + $this->channel('storefront_async', 0)];

        $crawler = $this->observeBoard($client);

        self::assertSame('All clear: 1 service answered, 1 channel, size unknown, no failed messages, no projections.', $crawler->filter('[data-verdict-sentence]')->text());
    }

    public function test_the_problems_come_before_the_shortcuts_and_say_once_what_a_failed_message_is(): void
    {
        $client = $this->boardWith(['alpha' => null]);
        $this->boardState['alpha']->deadLetters = ['total' => 3, 'groups' => [$this->failureGroup('A', 1), $this->failureGroup('B', 2, 'f-b')], 'recent' => []];

        $crawler = $this->observeBoard($client);

        $html = (string) $client->getResponse()->getContent();
        self::assertLessThan(strpos($html, 'data-shortcuts'), strpos($html, 'data-home-problems'));
        self::assertSame('2 problems · 2 errors', $crawler->filter('[data-tile="alpha"] [data-summary-state]')->text());
        self::assertCount(1, $crawler->filter('[data-failed-note]'));
    }

    public function test_the_summary_strip_explains_that_a_failed_message_is_an_error_and_an_unreachable_service_is_critical(): void
    {
        $client = $this->boardWith(['alpha' => null]);
        $this->boardState['alpha']->deadLetters = ['total' => 1, 'groups' => [$this->failureGroup('A', 1)], 'recent' => []];

        $crawler = $this->observeBoard($client);

        $severity = $crawler->filter('[data-verdict-meta] [data-concept="severity"]');
        self::assertCount(1, $severity);
        self::assertStringContainsString('Error is a failed message', $severity->filter('[data-concept-what]')->text());
        self::assertStringContainsString('Critical needs action now, because Pulse cannot reach a service', $severity->filter('[data-concept-what]')->text());
    }

    public function test_the_page_shows_at_most_three_problem_cards_worst_first_and_says_how_many_more(): void
    {
        $client = $this->boardWith(['orders' => null]);
        $this->boardState['orders']->channels = [...array_map(fn (int $number): array => $this->channel('queue_' . $number, 2000), range(1, 5)), $this->channel('invoices', 20000)];

        $crawler = $this->observeBoard($client);

        $cards = $crawler->filter('[data-home-problems] [data-problem]');
        self::assertCount(3, $cards);
        self::assertSame(['critical', 'warning', 'warning'], $cards->each(static fn (Crawler $card): string => (string) $card->attr('data-problem-severity')));
        self::assertSame('invoices: 20 000 ready (critical)', $cards->first()->filter('[data-problem-text]')->text());
        self::assertSame(['orders', 'invoices'], $cards->first()->filter('[data-problem-where] li')->each(static fn (Crawler $place): string => $place->text()));
        self::assertSame('Open the channels', $cards->first()->filter('.pri')->text());
        self::assertSame('/services/orders/channels', $cards->first()->filter('.pri')->attr('href'));
        self::assertSame('3 more problems in the services below', trim($crawler->filter('[data-more-problems]')->text()));
        self::assertSame('#services', $crawler->filter('[data-more-problems] a')->attr('href'));
    }

    public function test_the_tile_lists_every_problem_of_its_service_collapsed_under_a_count(): void
    {
        $client = $this->boardWith(['orders' => null]);
        $this->boardState['orders']->channels = [...array_map(fn (int $number): array => $this->channel('queue_' . $number, 2000), range(1, 5)), $this->channel('invoices', 20000)];

        $crawler = $this->observeBoard($client);

        $list = $crawler->filter('[data-tile="orders"] details[data-tile-problems]');
        self::assertNull($list->attr('open'));
        self::assertSame('6 problems · 1 critical, 5 warnings', $list->filter('summary [data-summary-state]')->text());
        self::assertCount(6, $list->filter('[data-problem]'));
        self::assertCount(0, $crawler->filter('details details'));
    }

    public function test_the_page_opens_with_one_verdict_that_names_the_services_needing_attention(): void
    {
        $client = $this->boardWith(['alpha' => null, 'bravo' => null]);
        $this->boardState['bravo']->deadLetters = ['total' => 1, 'groups' => [$this->failureGroup('A', 1)], 'recent' => []];

        $crawler = $this->observeBoard($client);

        $verdict = $crawler->filter('[data-verdict]');
        self::assertCount(1, $verdict);
        self::assertSame('error', $verdict->attr('data-verdict'));
        self::assertSame('1 of 2 services needs attention: bravo has 1 failed message in 1 failure group.', $verdict->filter('[data-verdict-sentence]')->text());
        $html = (string) $client->getResponse()->getContent();
        self::assertLessThan(strpos($html, 'data-home-problems'), strpos($html, 'data-verdict='));
        self::assertLessThan(strpos($html, 'data-tile='), strpos($html, 'data-verdict='));
    }

    public function test_a_service_that_stopped_answering_keeps_the_problems_of_its_last_answer_in_the_verdict_and_on_its_tile(): void
    {
        $client = $this->boardWith(['alpha' => null, 'bravo' => null]);
        $this->boardState['bravo']->deadLetters = ['total' => 12, 'groups' => [$this->failureGroup('A', 12)], 'recent' => []];
        $this->observeBoard($client);

        $crawler = $this->boardAfterBravoStoppedAnswering($client);

        self::assertSame('critical', $crawler->filter('[data-verdict]')->attr('data-verdict'));
        self::assertSame('1 of 2 services needs attention: bravo is not answering and had 12 failed messages in 1 failure group in its last answer.', $crawler->filter('[data-verdict-sentence]')->text());
        self::assertSame(['unreachable', 'dead-letters'], array_column($this->problemsOf($crawler, 'bravo'), 'kind'));
        self::assertSame('2 problems · 1 critical, 1 error', $crawler->filter('[data-tile="bravo"] [data-summary-state]')->text());
        self::assertSame('12 failed messages · in 1 failure group', $crawler->filter('[data-tile="bravo"] [data-tile-fact="dead-letters"]')->text());
    }

    public function test_a_service_being_asked_again_keeps_its_problems_on_every_page(): void
    {
        $client = $this->boardWith(['alpha' => null, 'bravo' => null]);
        $this->boardState['bravo']->deadLetters = ['total' => 12, 'groups' => [$this->failureGroup('A', 12)], 'recent' => []];
        $this->observeBoard($client);
        $this->advanceTimeBy(5);
        $client->request('POST', '/refresh');

        $home = $client->request('GET', '/');
        self::assertSame('1 of 2 services needs attention: bravo has 12 failed messages in 1 failure group.', $home->filter('[data-verdict-sentence]')->text());
        self::assertSame(['dead-letters'], array_column($this->problemsOf($home, 'bravo'), 'kind'));
        self::assertCount(0, $home->filter('[data-problem-last-answer]'));
        self::assertSame('1', $home->filter('[data-summary="healthy"] b')->text());

        $services = $client->request('GET', '/services');
        self::assertSame('bravo needs attention; 2 services, both connected; Ecotone versions match.', $services->filter('[data-verdict-sentence]')->text());

        $hub = $client->request('GET', '/services/bravo');
        self::assertSame('bravo is connected; 12 failed messages in 1 failure group need attention.', $hub->filter('[data-verdict-sentence]')->text());
        self::assertCount(1, $hub->filter('[data-asking-again]'));
    }

    public function test_the_problems_of_a_service_whose_answer_is_no_longer_fresh_stay_and_say_they_are_from_its_last_answer(): void
    {
        $client = $this->boardWith(['alpha' => null, 'bravo' => null]);
        $this->boardState['bravo']->deadLetters = ['total' => 12, 'groups' => [$this->failureGroup('A', 12)], 'recent' => []];
        $this->observeBoard($client);
        $this->advanceTimeBy(60);

        $crawler = $client->request('GET', '/');

        self::assertSame('1 of 2 services needs attention: bravo had 12 failed messages in 1 failure group in its last answer.', $crawler->filter('[data-verdict-sentence]')->text());
        self::assertSame('From the last answer of bravo, 60 s ago; Pulse asked it again and waits for the reply.', $crawler->filter('[data-home-problems] [data-problem-last-answer]')->text());
    }

    public function test_the_problems_of_a_service_that_stopped_answering_are_marked_as_from_its_last_answer(): void
    {
        $client = $this->boardWith(['alpha' => null, 'bravo' => null]);
        $this->boardState['bravo']->deadLetters = ['total' => 12, 'groups' => [$this->failureGroup('A', 12)], 'recent' => []];
        $this->observeBoard($client);

        $crawler = $this->boardAfterBravoStoppedAnswering($client);

        $card = $crawler->filter('[data-home-problems] [data-problem="dead-letters"]');
        self::assertSame('From the last answer of bravo, 30 s ago; it is not answering now.', $card->filter('[data-problem-last-answer]')->text());
        self::assertCount(0, $crawler->filter('[data-home-problems] [data-problem="unreachable"] [data-problem-last-answer]'));
        self::assertSame('from the last answer', $crawler->filter('[data-tile="bravo"] [data-problem="dead-letters"] [data-problem-last-answer]')->text());
        self::assertCount(0, $crawler->filter('[data-tile="bravo"] [data-problem="unreachable"] [data-problem-last-answer]'));
    }

    public function test_an_all_clear_verdict_names_what_it_checked_across_every_service(): void
    {
        $client = $this->boardWith(['alpha' => null, 'bravo' => null]);
        $this->boardState['alpha']->channels = [$this->channel('invoices', 3), $this->channel('emails', 0)];
        $this->boardState['bravo']->projections = [$this->projectionReport('totals')];

        $crawler = $this->observeBoard($client);

        self::assertSame('ok', $crawler->filter('[data-verdict]')->attr('data-verdict'));
        self::assertSame('All clear: 2 services answered, 2 channels, none stuck, no failed messages, 1 projection, none behind.', $crawler->filter('[data-verdict-sentence]')->text());
        self::assertCount(0, $crawler->filter('[data-problem]'));
    }

    public function test_each_tile_says_whether_the_service_is_connected_and_links_its_channels_failures_and_projections(): void
    {
        $client = $this->boardWith(['orders' => null]);
        $this->boardState['orders']->channels = [$this->channel('invoices', 3)];
        $this->boardState['orders']->deadLetters = ['total' => 2, 'groups' => [$this->failureGroup('OrderPlaced', 2)], 'recent' => []];
        $this->boardState['orders']->projections = [$this->projectionReport('totals')];

        $crawler = $this->observeBoard($client);

        $tile = $crawler->filter('[data-tile="orders"]');
        self::assertSame('ok', $tile->filter('[data-status] [data-status-pill]')->attr('data-status-pill'));
        self::assertSame('Connected', $tile->filter('[data-status] [data-status-pill]')->text());
        self::assertSame([
            ['channels', '1 channel · none stuck', '/services/orders/channels'],
            ['dead-letters', '2 failed messages · in 1 failure group', '/dead-letters?service=orders'],
            ['projections', '1 projection · up to date', '/services/orders/projections'],
        ], $tile->filter('[data-tile-fact]')->each(static fn (Crawler $fact): array => [$fact->attr('data-tile-fact'), trim($fact->filter('a')->text()), $fact->filter('a')->attr('href')]));
    }

    public function test_an_introduction_waiting_closed_explains_what_pulse_watches(): void
    {
        $client = $this->boardWith(['orders' => null]);

        $crawler = $this->observeBoard($client);

        $introduction = $crawler->filter('[data-hint="home-introduction"]');
        self::assertCount(1, $introduction);
        self::assertSame('hint.home-introduction', $introduction->filter('details')->attr('data-disclosure'));
        self::assertNull($introduction->filter('details')->attr('open'));
        self::assertSame('New to Pulse? How this page works', $introduction->filter('summary')->text());
        self::assertCount(1, $introduction->filter('[data-concept="service"]'));
        self::assertCount(1, $crawler->filter('[data-updated] [data-concept="snapshot"]'));
        self::assertCount(1, $crawler->filter('[data-shortcuts]'));
    }

    public function test_a_multi_tenant_service_has_one_tile_per_tenant_and_a_single_tenant_one_has_one(): void
    {
        $client = $this->boardWith(['orders' => ['tenant_a', 'tenant_b'], 'billing' => null]);
        $this->boardState['orders']->tenantSections = [
            'tenant_a' => ['channels' => [], 'deadLetters' => ['total' => 0, 'groups' => [], 'recent' => []], 'projections' => []],
            'tenant_b' => ['channels' => [], 'deadLetters' => ['total' => 1, 'groups' => [$this->failureGroup('A', 1)], 'recent' => []], 'projections' => []],
        ];

        $crawler = $this->observeBoard($client);

        self::assertSame(['orders@tenant_b', 'billing', 'orders@tenant_a'], $this->tileOrder($crawler));
        self::assertSame('tenant_b', $crawler->filter('[data-tile="orders@tenant_b"]')->attr('data-tile-tenant'));
        self::assertSame('/services/orders?tenant=tenant_b', $crawler->filter('[data-tile="orders@tenant_b"] [data-tile-link]')->attr('href'));
        self::assertSame('/services/billing', $crawler->filter('[data-tile="billing"] [data-tile-link]')->attr('href'));
    }

    public function test_refreshing_from_the_home_page_returns_to_it(): void
    {
        $client = $this->boardWith(['orders' => null]);

        $client->request('POST', '/refresh', ['return' => 'home']);

        self::assertResponseRedirects('/');
    }

    /**
     * @return list<string>
     */
    private function tileOrder(Crawler $crawler): array
    {
        return $crawler->filter('[data-tile]')->each(static fn (Crawler $tile): string => $tile->attr('data-tile'));
    }

    private function boardAfterBravoStoppedAnswering(KernelBrowser $client): Crawler
    {
        $this->advanceTimeBy(20);
        $client->request('POST', '/refresh');
        $this->runService($this->boardServices['alpha'], 'alpha');
        $this->runPulseWorker($client->getKernel());
        $this->advanceTimeBy(10);

        return $client->request('GET', '/');
    }
}
