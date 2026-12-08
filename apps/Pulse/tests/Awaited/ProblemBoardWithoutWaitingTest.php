<?php

declare(strict_types=1);

namespace App\Tests\Awaited;

use App\Tests\Support\ProblemBoardServicesTrait;
use App\Tests\Support\ReleasingWebTestCase;

/**
 * @internal
 */
final class ProblemBoardWithoutWaitingTest extends ReleasingWebTestCase
{
    use ProblemBoardServicesTrait;

    public function test_a_page_of_connected_services_with_projections_renders_without_waiting_for_their_tracked_operations(): void
    {
        $client = $this->boardWith(['orders' => null], ['PULSE_AWAIT_TIMEOUT' => '30']);
        $this->pinnedWaitClock();
        $this->boardState['orders']->projections = [$this->projectionReport('totals')];
        $this->settleBoard($client);
        $this->advanceTimeBy(5);
        $clock = $this->pinnedWaitClock();

        foreach (['/', '/services', '/services/orders'] as $page) {
            $client->request('GET', $page);
            self::assertResponseIsSuccessful();
        }

        self::assertSame('2026-10-20 12:00:00', $clock->now()->format('Y-m-d H:i:s'));
    }

    public function test_tracked_operations_asked_for_by_one_page_view_show_on_the_next_one(): void
    {
        $client = $this->boardWith(['orders' => null], ['PULSE_AWAIT_TIMEOUT' => '30']);
        $this->pinnedWaitClock();
        $this->boardState['orders']->projections = [$this->projectionReport('totals')];
        $this->boardState['orders']->trackings = [$this->tracking('totals', 'failed')];
        $this->settleBoard($client);
        $this->advanceTimeBy(5);
        $this->pinnedWaitClock();

        $client->request('GET', '/');
        $this->runService($this->boardServices['orders'], 'orders');
        $this->runPulseWorker($client->getKernel());
        $crawler = $client->request('GET', '/');

        self::assertContains('rebuild-failed', array_column($this->problemsOf($crawler, 'orders'), 'kind'));
    }
}
