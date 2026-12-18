<?php

declare(strict_types=1);

namespace App\Tests\Services;

use App\Tests\Support\DeadLetterServicesTrait;
use App\Tests\Support\ReleasingWebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * @internal
 */
final class ServiceConsumersTest extends ReleasingWebTestCase
{
    use DeadLetterServicesTrait;

    public function test_each_consumer_lists_its_handlers_and_its_own_configuration_below_the_global_settings_shared_by_every_consumer(): void
    {
        $crawler = $this->pageOfSnapshot(['consumers' => [
            ['name' => 'orders', 'kind' => 'polling', 'handlers' => ['order.place.endpoint'], 'features' => [
                ['name' => 'Database transaction', 'value' => 'on', 'scope' => 'global', 'handler' => null],
                ['name' => 'Delayed retries', 'value' => '2 retries: after 500 ms and 1000 ms, then no further retry', 'scope' => 'consumer-level config', 'handler' => 'order.place.endpoint'],
            ]],
            ['name' => 'reports', 'kind' => 'inbound', 'handlers' => [], 'features' => [
                ['name' => 'Poller', 'value' => 'every 1 minute', 'scope' => 'consumer-level config', 'handler' => null],
            ]],
        ]]);

        $orders = $crawler->filter('[data-hub-consumers] [data-consumer="orders"]');
        self::assertSame('polling', trim($orders->filter('[data-consumer-kind]')->text()));
        self::assertSame(['order.place.endpoint'], $orders->filter('[data-consumer-handlers] li')->each(static fn (Crawler $handler): string => trim($handler->text())));
        $transaction = $crawler->filter('[data-hub-consumers] [data-consumer-shared] [data-consumer-feature="Database transaction"]');
        self::assertSame('on', trim($transaction->filter('[data-consumer-feature-value]')->text()));
        self::assertSame('global', trim($transaction->filter('[data-consumer-feature-scope]')->text()));
        $delayed = $orders->filter('[data-consumer-feature="Delayed retries"]');
        self::assertSame('consumer-level config', trim($delayed->filter('[data-consumer-feature-scope]')->text()));
        self::assertSame('order.place.endpoint', trim($delayed->filter('[data-consumer-feature-handler]')->text()));
        self::assertSame('inbound', trim($crawler->filter('[data-consumer="reports"] [data-consumer-kind]')->text()));
    }

    public function test_a_channel_whose_broker_does_not_count_consumers_shows_the_consumer_the_service_declares_for_it(): void
    {
        $crawler = $this->pageOfSnapshot([
            'channels' => [['name' => 'orders_async', 'kind' => 'async', 'ready' => null, 'delayed' => null, 'inFlight' => null, 'consumers' => null, 'probeError' => null, 'consumerToRun' => 'orders_async', 'handlers' => ['OrderPlaced → place', 'OrderPaid → ship']]],
            'consumers' => [
                ['name' => 'orders_async', 'kind' => 'polling', 'handlers' => ['order.place.endpoint', 'order.ship.endpoint'], 'features' => []],
                ['name' => 'reports', 'kind' => 'inbound', 'handlers' => [], 'features' => []],
            ],
        ]);

        $row = $crawler->filter('[data-hub-channels] tr[data-channel="orders_async"]');
        self::assertSame('1 declared running: not reported', $row->filter('[data-consumers]')->text());
        self::assertSame('async', $row->filter('[data-channel-kind]')->text());
        self::assertSame('1 channel: 1 size unknown.', $crawler->filter('[data-verdict-sentence]')->text());
        self::assertSame('orders_async: its transport does not report queue size, so Pulse cannot tell whether messages pile up there; that is a limit of the transport, not a fault', $crawler->filter('[data-verdict-meta]')->text());
        self::assertSame(['OrderPlaced → place', 'OrderPaid → ship'], $crawler->filter('[data-channel-routes="orders_async"] [data-channel-handlers] li')->extract(['_text']));
        self::assertSame('2 · 1 polling, 1 inbound', $crawler->filter('[data-hub-consumers] h2 [data-summary-state]')->text());
        self::assertSame('2 handlers it runs', $crawler->filter('[data-consumer="orders_async"] details summary')->text());
    }

    public function test_inbound_consumers_are_listed_under_their_own_heading_beside_the_polling_ones(): void
    {
        $crawler = $this->pageOfSnapshot([
            'channels' => [['name' => 'orders_async', 'kind' => 'async', 'ready' => 0, 'delayed' => 0, 'inFlight' => 0, 'consumers' => 1, 'probeError' => null, 'consumerToRun' => 'orders_async', 'handlers' => []]],
            'consumers' => [
                ['name' => 'orders_async', 'kind' => 'polling', 'handlers' => [], 'features' => []],
                ['name' => 'reports.daily', 'kind' => 'inbound', 'handlers' => [], 'features' => []],
            ],
        ]);

        self::assertSame(['Polling consumers · 1', 'Inbound consumers · 1'], $crawler->filter('[data-hub-consumers] h3')->extract(['_text']));
        self::assertCount(0, $crawler->filter('[data-hub-consumers] details [data-consumer]'));
        self::assertSame(['reports.daily'], $crawler->filter('[data-inbound-consumers] [data-consumer]')->extract(['data-consumer']));
    }

    public function test_a_consumer_command_is_written_for_the_framework_of_the_service_and_once_for_a_channel(): void
    {
        $crawler = $this->pageOfSnapshot([
            'channels' => [['name' => 'orders_async', 'kind' => 'async', 'ready' => 0, 'delayed' => 0, 'inFlight' => 0, 'consumers' => 1, 'probeError' => null, 'consumerToRun' => 'orders_async', 'handlers' => []]],
            'consumers' => [
                ['name' => 'orders_async', 'kind' => 'polling', 'handlers' => [], 'features' => []],
                ['name' => 'reports.daily', 'kind' => 'inbound', 'handlers' => [], 'features' => []],
            ],
        ]);

        $command = $crawler->filter('[data-channel-routes="orders_async"] [data-run-command]');
        self::assertSame('bin/console ecotone:run orders_async', $command->text());
        self::assertSame('#' . $command->attr('id'), $crawler->filter('[data-channel-routes="orders_async"] button[data-copy]')->attr('data-copy'));
        self::assertSame('Its command is in the Channels table above.', $crawler->filter('[data-consumer="orders_async"] [data-consumer-command]')->text());
        $inbound = $crawler->filter('[data-consumer="reports.daily"] [data-consumer-command]');
        self::assertSame('bin/console ecotone:run reports.daily', $inbound->filter('code')->text());
        self::assertSame('#' . $inbound->filter('code')->attr('id'), $inbound->filter('button[data-copy]')->attr('data-copy'));
        self::assertMatchesRegularExpression('/^#[A-Za-z][A-Za-z0-9_-]*$/', (string) $inbound->filter('button[data-copy]')->attr('data-copy'));
    }

    public function test_the_channel_a_service_answers_pulse_through_is_not_listed_among_its_consumers(): void
    {
        $crawler = $this->pageOfSnapshot([
            'topology' => ['serviceMaps' => [['referenceName' => 'ecotone.pulse.distributed_bus', 'commandMapping' => ['ecotone_pulse' => 'monitoring_replies'], 'eventSubscriptions' => [], 'asynchronousChannel' => null]]],
            'consumers' => [
                ['name' => 'orders', 'kind' => 'polling', 'handlers' => ['order.place.endpoint'], 'features' => []],
                ['name' => 'monitoring_replies', 'kind' => 'inbound', 'handlers' => [], 'features' => []],
            ],
        ]);

        self::assertSame(['orders'], $crawler->filter('[data-hub-consumers] [data-consumer]')->each(static fn (Crawler $consumer): string => (string) $consumer->attr('data-consumer')));
        self::assertSame('1 · 1 polling, 0 inbound', $crawler->filter('[data-hub-consumers] h2 [data-summary-state]')->text());
    }

    public function test_a_service_that_reports_no_consumers_says_so(): void
    {
        $crawler = $this->pageOfSnapshot([]);

        self::assertCount(0, $crawler->filter('[data-hub-consumers] [data-consumer]'));
        self::assertStringContainsString('reports no consumers', $crawler->filter('[data-hub-consumers]')->text());
    }

    /**
     * @param array<string, mixed> $sections
     */
    private function pageOfSnapshot(array $sections): Crawler
    {
        $this->configurePulseWithServices('orders');
        $client = static::createClient();
        $client->disableReboot();
        $this->setUpPulseDatabase($client->getKernel());
        $orders = $this->serviceAnsweringWith('orders', json_encode([
            'schemaVersion' => 2, 'serviceName' => 'orders', 'takenAt' => '2026-10-20T12:00:00+00:00',
            'overview' => ['ecotoneVersion' => '2.0.0', 'phpVersion' => PHP_VERSION, 'framework' => 'symfony', 'licence' => ['enterprise' => true, 'expiresAt' => null]],
            'flowGraph' => ['nodes' => [], 'edges' => []], 'topology' => ['serviceMaps' => []],
            ...$sections,
        ], JSON_THROW_ON_ERROR));
        $client->request('GET', '/services');
        $this->runService($orders, 'orders');
        $this->runPulseWorker($client->getKernel());

        return $client->request('GET', '/services/orders/channels');
    }
}
