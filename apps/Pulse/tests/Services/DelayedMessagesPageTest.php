<?php

declare(strict_types=1);

namespace App\Tests\Services;

use App\Tests\Support\PulseServicesTrait;
use App\Tests\Support\ReleasingWebTestCase;
use DateTimeImmutable;
use DateTimeZone;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Dbal\ExtensionObject\DbalBackedMessageChannelBuilder;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Messaging\MessageHeaders;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;

/**
 * @internal
 */
final class DelayedMessagesPageTest extends ReleasingWebTestCase
{
    use PulseServicesTrait;

    public function test_the_scheduled_count_of_a_database_channel_links_to_its_scheduled_messages(): void
    {
        [$client, $orders] = $this->pulseWithOrders();
        $this->schedule($orders, 'parcel for Anna');

        $crawler = $this->snapshotTaken($client, $orders)->request('GET', '/services/orders/channels');

        $link = $crawler->filter('tr[data-channel="parcels"] [data-delayed] a[data-delayed-messages]');
        self::assertSame('1', $link->text());
        self::assertSame('/services/orders/channels/parcels/delayed', $link->attr('href'));
    }

    public function test_the_first_view_waits_for_the_service_and_refreshes_itself(): void
    {
        [$client, $orders] = $this->pulseWithOrders();
        $this->schedule($orders, 'parcel for Anna');
        $this->snapshotTaken($client, $orders);

        $crawler = $client->request('GET', '/services/orders/channels/parcels/delayed');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-waiting="orders"]'));
        self::assertCount(1, $crawler->filter('meta[http-equiv="refresh"]'));
        self::assertCount(0, $crawler->filter('[data-delayed-message]'));
    }

    public function test_a_scheduled_message_is_listed_with_its_name_the_time_it_is_scheduled_for_and_its_content(): void
    {
        [$client, $orders] = $this->pulseWithOrders();
        $this->schedule($orders, 'parcel for Anna', ['parcelId' => 'parcel-7']);
        $this->snapshotTaken($client, $orders);

        $crawler = $this->answered($client, $orders, '/services/orders/channels/parcels/delayed');

        $row = $crawler->filter('[data-delayed-message]');
        self::assertCount(1, $row);
        self::assertSame('parcel.send', $row->filter('[data-column="messageName"]')->text());
        self::assertSame('2026-10-20 13:00:00', $row->filter('[data-column="delayedUntil"]')->text());
        self::assertSame('2026-10-20 12:00:00', $row->filter('[data-column="publishedAt"]')->text());
        self::assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $row->filter('[data-column="messageId"]')->text());
        self::assertSame('parcel for Anna', $crawler->filter('[data-delayed-payload]')->text());
        self::assertSame('parcel-7', $crawler->filter('[data-delayed-header="parcelId"]')->text());
        self::assertSame('1 message is scheduled on parcels.', $crawler->filter('[data-verdict-sentence]')->text());
    }

    public function test_a_search_lists_only_the_scheduled_messages_that_contain_it_and_stays_in_the_search_box(): void
    {
        [$client, $orders] = $this->pulseWithOrders();
        $this->schedule($orders, 'parcel for Anna', ['parcelId' => 'parcel-7']);
        $this->schedule($orders, 'parcel for Bob', ['parcelId' => 'parcel-8']);
        $this->snapshotTaken($client, $orders);

        $crawler = $this->answered($client, $orders, '/services/orders/channels/parcels/delayed?q=parcel-8');

        self::assertSame(['parcel for Bob'], $crawler->filter('[data-delayed-payload]')->each(static fn (Crawler $payload): string => $payload->text()));
        self::assertSame('parcel-8', $crawler->filter('form[data-delayed-search] input[name="q"]')->attr('value'));
        self::assertSame('1 message scheduled on parcels contains "parcel-8".', $crawler->filter('[data-verdict-sentence]')->text());
    }

    public function test_a_search_that_matches_nothing_says_so_and_offers_to_clear_it(): void
    {
        [$client, $orders] = $this->pulseWithOrders();
        $this->schedule($orders, 'parcel for Anna');
        $this->snapshotTaken($client, $orders);

        $crawler = $this->answered($client, $orders, '/services/orders/channels/parcels/delayed?q=nothing-like-it');

        self::assertCount(0, $crawler->filter('[data-delayed-message]'));
        self::assertSame('No message scheduled on parcels contains "nothing-like-it". The search looks in the headers and the payload of every scheduled message, ignoring case.', $crawler->filter('[data-empty] .empty-sentence')->text());
        self::assertSame('/services/orders/channels/parcels/delayed', $crawler->filter('[data-empty] a')->attr('href'));
    }

    public function test_a_channel_with_nothing_scheduled_says_so(): void
    {
        [$client, $orders] = $this->pulseWithOrders();
        $this->snapshotTaken($client, $orders);

        $crawler = $this->answered($client, $orders, '/services/orders/channels/parcels/delayed');

        self::assertSame('No message is scheduled on parcels. A message appears here when it is sent with a delay, or when a failed message waits for its delayed retry.', $crawler->filter('[data-empty] .empty-sentence')->text());
    }

    public function test_more_scheduled_messages_than_fit_a_page_are_paged_keeping_the_search(): void
    {
        [$client, $orders] = $this->pulseWithOrders();
        foreach (range(1, 27) as $number) {
            $this->schedule($orders, 'parcel ' . $number, delayInMilliseconds: 60_000 * $number);
        }
        $this->snapshotTaken($client, $orders);

        $first = $this->answered($client, $orders, '/services/orders/channels/parcels/delayed?q=parcel');
        $second = $this->answered($client, $orders, '/services/orders/channels/parcels/delayed?q=parcel&page=2');

        self::assertCount(25, $first->filter('[data-delayed-message]'));
        self::assertSame('Scheduled messages 1–25 of 27, soonest first', $first->filter('[data-delayed-range]')->text());
        self::assertSame('/services/orders/channels/parcels/delayed?q=parcel&page=2', $first->filter('[data-page-next]')->attr('href'));
        self::assertSame(['parcel 26', 'parcel 27'], $second->filter('[data-delayed-payload]')->each(static fn (Crawler $payload): string => $payload->text()));
        self::assertSame('/services/orders/channels/parcels/delayed?q=parcel', $second->filter('[data-page-previous]')->attr('href'));
    }

    public function test_the_scheduled_count_of_a_channel_of_another_transport_is_not_a_link_and_has_no_list(): void
    {
        $this->configurePulseWithServices('orders');
        $client = static::createClient();
        $client->disableReboot();
        $this->setUpPulseDatabase($client->getKernel());
        $orders = $this->serviceAnsweringWith('orders', json_encode([
            'schemaVersion' => 2,
            'serviceName' => 'orders',
            'takenAt' => '2026-10-20T12:00:00+00:00',
            'overview' => ['ecotoneVersion' => '2.0.0', 'phpVersion' => '8.5.3', 'framework' => 'symfony', 'licence' => ['enterprise' => true, 'expiresAt' => null]],
            'flowGraph' => ['nodes' => [], 'edges' => []],
            'topology' => ['serviceMaps' => []],
            'channels' => [
                ['name' => 'emails', 'kind' => 'async', 'transport' => 'redis', 'ready' => 1, 'delayed' => 3, 'inFlight' => 0, 'consumers' => null, 'probeError' => null],
                ['name' => 'parcels', 'kind' => 'async', 'transport' => 'dbal', 'ready' => 1, 'delayed' => 2, 'inFlight' => 0, 'consumers' => null, 'probeError' => null],
            ],
        ], JSON_THROW_ON_ERROR));
        $this->snapshotTaken($client, $orders);

        $crawler = $client->request('GET', '/services/orders/channels');
        $client->request('GET', '/services/orders/channels/emails/delayed');

        self::assertSame('3', $crawler->filter('tr[data-channel="emails"] [data-delayed]')->text());
        self::assertCount(0, $crawler->filter('tr[data-channel="emails"] [data-delayed] a'));
        self::assertCount(1, $crawler->filter('tr[data-channel="parcels"] [data-delayed] a[data-delayed-messages]'));
        self::assertResponseStatusCodeSame(404);
        self::assertStringContainsString('Its database channels: parcels.', (string) $client->getResponse()->getContent());
    }

    public function test_a_channel_the_service_does_not_report_is_not_found_naming_its_database_channels(): void
    {
        [$client, $orders] = $this->pulseWithOrders();
        $this->snapshotTaken($client, $orders);

        $client->request('GET', '/services/orders/channels/unknown/delayed');

        self::assertResponseStatusCodeSame(404);
        self::assertStringContainsString('orders reports no database (DBAL) channel named "unknown"', (string) $client->getResponse()->getContent());
    }

    /**
     * @return array{KernelBrowser, FlowTestSupport}
     */
    private function pulseWithOrders(): array
    {
        $this->configurePulseWithServices('orders');
        $client = static::createClient();
        $client->disableReboot();
        $this->setUpPulseDatabase($client->getKernel());
        $handler = new class () {
            #[Asynchronous('parcels')]
            #[CommandHandler('parcel.send', endpointId: 'parcel.sending')]
            public function send(string $parcel): void
            {
            }
        };

        return [$client, $this->serviceApplication('orders', [$handler::class], [$handler], extensionObjects: [DbalBackedMessageChannelBuilder::create('parcels')], initialTime: new DateTimeImmutable('2026-10-20 12:00:00', new DateTimeZone('UTC')))];
    }

    /**
     * @param array<string, string> $metadata
     */
    private function schedule(FlowTestSupport $orders, string $parcel, array $metadata = [], int $delayInMilliseconds = 3_600_000): void
    {
        $orders->sendCommandWithRouting('parcel.send', $parcel, metadata: [...$metadata, MessageHeaders::DELIVERY_DELAY => $delayInMilliseconds]);
    }

    private function snapshotTaken(KernelBrowser $client, FlowTestSupport $orders): KernelBrowser
    {
        $client->request('GET', '/services');
        $this->runService($orders, 'orders');
        $this->runPulseWorker($client->getKernel());

        return $client;
    }

    private function answered(KernelBrowser $client, FlowTestSupport $orders, string $uri): Crawler
    {
        $client->request('GET', $uri);
        $this->runService($orders, 'orders');
        $this->runPulseWorker($client->getKernel());

        return $client->request('GET', $uri);
    }
}
