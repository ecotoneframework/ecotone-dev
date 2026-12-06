<?php

declare(strict_types=1);

namespace App\Tests\Ui;

use App\Tests\Support\DistributedServicesTrait;
use App\Tests\Support\ReleasingWebTestCase;

/**
 * @internal
 */
final class QuietVerdictsTest extends ReleasingWebTestCase
{
    use DistributedServicesTrait;

    public function test_pages_where_everything_is_fine_show_no_status_box(): void
    {
        $this->configurePulseWithServices('orders', 'billing');
        $client = $this->pulseWebClient();
        $this->pulseHavingHeardFrom($client, ['orders' => $this->ordersSendingInvoiceCommandToBilling(), 'billing' => $this->billingCreatingInvoices()]);

        foreach (['/services', '/services/orders', '/dead-letters', '/catalogue', '/service-map'] as $page) {
            $crawler = $client->request('GET', $page);

            self::assertSame('ok', $crawler->filter('main [data-verdict]')->attr('data-verdict'), $page);
            self::assertCount(0, $crawler->filter('main [data-verdict] [data-status-pill]'), $page);
        }
    }

    public function test_a_stale_answer_does_not_turn_a_descriptive_page_into_a_warning(): void
    {
        $this->configurePulseWithServices('orders', 'billing');
        $client = $this->pulseWebClient();
        $this->pulseHavingHeardFrom($client, ['orders' => $this->ordersSendingInvoiceCommandToBilling(), 'billing' => $this->billingCreatingInvoices()]);
        $this->advanceTimeBy(70);
        $client->request('GET', '/catalogue');
        $this->advanceTimeBy(20);

        foreach (['/catalogue', '/flow', '/service-map'] as $page) {
            $crawler = $client->request('GET', $page);

            self::assertNotSame('warning', $crawler->filter('main [data-verdict]')->attr('data-verdict'), $page);
            self::assertGreaterThan(0, $crawler->filter('[data-notice="stale"]')->count(), $page);
        }
    }
}
