<?php

declare(strict_types=1);

namespace App\Tests\Http;

use App\Tests\Support\PulseServicesTrait;
use App\Tests\Support\ReleasingWebTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * @internal
 */
final class ThemeTest extends ReleasingWebTestCase
{
    use PulseServicesTrait;

    public function test_every_page_offers_a_theme_toggle_and_applies_the_stored_theme_before_it_paints(): void
    {
        $client = $this->pulseClient();

        foreach (['/', '/dead-letters', '/flow', '/service-map', '/traces', '/connect', '/catalogue'] as $path) {
            $crawler = $client->request('GET', $path);

            self::assertCount(1, $crawler->filter('button[data-theme-toggle]'), $path);
            $head = $crawler->filter('head script')->first()->text('', false);
            self::assertStringContainsString("localStorage.getItem('pulse-theme')", $head, $path);
            self::assertStringContainsString('documentElement.dataset.theme', $head, $path);
        }
    }

    public static function pages(): iterable
    {
        foreach (['/', '/dead-letters', '/flow', '/service-map', '/traces', '/connect', '/catalogue'] as $path) {
            yield $path => [$path];
        }
    }

    #[DataProvider('pages')]
    public function test_a_page_offers_a_toggle_that_hides_warning_boxes_before_it_paints(string $path): void
    {
        $crawler = $this->pulseClient()->request('GET', $path);

        self::assertSame('true', $crawler->filter('.topbar button[data-warning-boxes-toggle]')->attr('aria-pressed'));
        $head = implode("\n", $crawler->filter('head script')->each(static fn ($script): string => $script->text('', false)));
        self::assertStringContainsString("localStorage.getItem('pulse-warning-boxes')", $head);
        self::assertStringContainsString('documentElement.dataset.warningBoxes', $head);
    }

    private function pulseClient(): KernelBrowser
    {
        $this->configurePulseWithServices('orders');
        $client = static::createClient();
        $client->disableReboot();
        $this->setUpPulseDatabase($client->getKernel());

        return $client;
    }
}
