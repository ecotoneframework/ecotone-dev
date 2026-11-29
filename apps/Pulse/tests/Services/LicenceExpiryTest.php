<?php

declare(strict_types=1);

namespace App\Tests\Services;

use App\Tests\Support\DeadLetterServicesTrait;
use App\Tests\Support\ReleasingWebTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;

/**
 * @internal
 */
final class LicenceExpiryTest extends ReleasingWebTestCase
{
    use DeadLetterServicesTrait;

    public function test_a_licence_expiring_within_two_weeks_is_a_warning_on_the_home_board_and_the_services_table(): void
    {
        $client = $this->pulseWithOrdersLicence(['enterprise' => true, 'expiresAt' => '2026-10-30T12:00:00+00:00', 'testing' => false]);

        $home = $client->request('GET', '/');
        $services = $client->request('GET', '/services');

        self::assertSame([['kind' => 'licence-expiring', 'severity' => 'warning', 'text' => 'Ecotone Enterprise licence expires on 2026-10-30, in 10 days']], $this->licenceProblemsOf($home));
        self::assertSame('warning', $services->filter('tr[data-service="orders"] [data-licence]')->attr('data-licence-status'));
    }

    public function test_a_licence_expiring_within_one_week_is_critical(): void
    {
        $client = $this->pulseWithOrdersLicence(['enterprise' => true, 'expiresAt' => '2026-10-25T12:00:00+00:00', 'testing' => false]);

        $home = $client->request('GET', '/');
        $hub = $client->request('GET', '/services/orders');

        self::assertSame([['kind' => 'licence-expiring', 'severity' => 'critical', 'text' => 'Ecotone Enterprise licence expires on 2026-10-25, in 5 days']], $this->licenceProblemsOf($home));
        self::assertSame('critical', $hub->filter('[data-hub-versions] [data-licence]')->attr('data-licence-status'));
        self::assertSame('Renew the licence', $home->filter('[data-home-problems] [data-problem="licence-expiring"] .pri')->text());
        self::assertSame('https://ecotone.tech/pricing', $home->filter('[data-home-problems] [data-problem="licence-expiring"] .pri')->attr('href'));
    }

    public function test_an_expired_licence_is_critical(): void
    {
        $client = $this->pulseWithOrdersLicence(['enterprise' => true, 'expiresAt' => '2026-10-18T12:00:00+00:00', 'testing' => false]);

        $home = $client->request('GET', '/');

        self::assertSame([['kind' => 'licence-expiring', 'severity' => 'critical', 'text' => 'Ecotone Enterprise licence expired on 2026-10-18']], $this->licenceProblemsOf($home));
    }

    public function test_a_licence_expiring_in_more_than_two_weeks_is_not_a_problem(): void
    {
        $client = $this->pulseWithOrdersLicence(['enterprise' => true, 'expiresAt' => '2026-11-03T12:00:01+00:00', 'testing' => false]);

        $home = $client->request('GET', '/');
        $services = $client->request('GET', '/services');

        self::assertSame([], $this->licenceProblemsOf($home));
        self::assertSame('ok', $services->filter('tr[data-service="orders"] [data-licence]')->attr('data-licence-status'));
    }

    public static function expiryEdges(): iterable
    {
        yield 'exactly one week left is critical' => ['2026-10-27T12:00:00+00:00', 'critical'];
        yield 'one week and one second left is a warning' => ['2026-10-27T12:00:01+00:00', 'warning'];
        yield 'exactly two weeks left is a warning' => ['2026-11-03T12:00:00+00:00', 'warning'];
    }

    #[DataProvider('expiryEdges')]
    public function test_the_week_and_two_week_edges_decide_the_severity(string $expiresAt, string $severity): void
    {
        $client = $this->pulseWithOrdersLicence(['enterprise' => true, 'expiresAt' => $expiresAt, 'testing' => false]);

        $home = $client->request('GET', '/');

        self::assertSame([$severity], array_column($this->licenceProblemsOf($home), 'severity'));
    }

    public function test_the_testing_licence_is_not_a_problem(): void
    {
        $client = $this->pulseWithOrdersLicence(['enterprise' => true, 'expiresAt' => '2026-10-21T12:00:00+00:00', 'testing' => true]);

        $home = $client->request('GET', '/');

        self::assertSame([], $this->licenceProblemsOf($home));
    }

    /**
     * @param array<string, mixed> $licence
     */
    private function pulseWithOrdersLicence(array $licence): KernelBrowser
    {
        $this->configurePulseWithServices('orders');
        $client = static::createClient();
        $client->disableReboot();
        $this->setUpPulseDatabase($client->getKernel());
        $orders = $this->serviceAnsweringWith('orders', json_encode(['schemaVersion' => 2, 'serviceName' => 'orders', 'takenAt' => '2026-10-20T12:00:00+00:00', 'overview' => ['ecotoneVersion' => '2.0.0', 'phpVersion' => '8.5.3', 'framework' => 'symfony', 'licence' => $licence], 'flowGraph' => ['nodes' => [], 'edges' => []], 'topology' => ['serviceMaps' => []]], JSON_THROW_ON_ERROR));
        $client->request('GET', '/services');
        $this->runService($orders, 'orders');
        $this->runPulseWorker($client->getKernel());

        return $client;
    }

    /**
     * @return list<array{kind: string, severity: string, text: string}>
     */
    private function licenceProblemsOf(Crawler $home): array
    {
        return array_values(array_filter($home->filter('[data-tile="orders"] [data-problem]')->each(static fn (Crawler $problem): array => [
            'kind' => (string) $problem->attr('data-problem'),
            'severity' => (string) $problem->attr('data-problem-severity'),
            'text' => trim($problem->filter('a')->text()),
        ]), static fn (array $problem): bool => $problem['kind'] === 'licence-expiring'));
    }
}
