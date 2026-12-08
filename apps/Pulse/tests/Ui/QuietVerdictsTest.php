<?php

declare(strict_types=1);

namespace App\Tests\Ui;

use App\Tests\Support\DistributedServicesTrait;
use App\Tests\Support\ReleasingWebTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * @internal
 */
final class QuietVerdictsTest extends ReleasingWebTestCase
{
    use DistributedServicesTrait;

    #[DataProvider('pagesOfAHealthyEstate')]
    public function test_a_page_where_everything_is_fine_shows_no_status_box(string $page): void
    {
        $this->configurePulseWithServices('orders', 'billing');
        $client = $this->pulseWebClient();
        $this->pulseHavingHeardFrom($client, ['orders' => $this->ordersSendingInvoiceCommandToBilling(), 'billing' => $this->billingCreatingInvoices()]);

        $crawler = $client->request('GET', $page);

        self::assertSame('ok', $crawler->filter('main [data-verdict]')->attr('data-verdict'));
        self::assertCount(0, $crawler->filter('main [data-verdict] [data-status-pill]'));
    }

    public static function pagesOfAHealthyEstate(): iterable
    {
        yield '/services' => ['/services'];
        yield '/services/orders' => ['/services/orders'];
        yield '/dead-letters' => ['/dead-letters'];
        yield '/catalogue' => ['/catalogue'];
        yield '/service-map' => ['/service-map'];
    }

    #[DataProvider('descriptivePages')]
    public function test_a_stale_answer_does_not_turn_a_descriptive_page_into_a_warning(string $page): void
    {
        $this->configurePulseWithServices('orders', 'billing');
        $client = $this->pulseWebClient();
        $this->pulseHavingHeardFrom($client, ['orders' => $this->ordersSendingInvoiceCommandToBilling(), 'billing' => $this->billingCreatingInvoices()]);
        $this->advanceTimeBy(70);
        $client->request('GET', '/catalogue');
        $this->advanceTimeBy(20);

        $crawler = $client->request('GET', $page);

        self::assertNotSame('warning', $crawler->filter('main [data-verdict]')->attr('data-verdict'));
        self::assertGreaterThan(0, $crawler->filter('[data-notice="stale"]')->count());
    }

    public static function descriptivePages(): iterable
    {
        yield '/catalogue' => ['/catalogue'];
        yield '/flow' => ['/flow'];
        yield '/service-map' => ['/service-map'];
    }
}
