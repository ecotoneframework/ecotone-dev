<?php

declare(strict_types=1);

namespace App\Tests\Services;

use App\Tests\Support\PulseServicesTrait;
use App\Tests\Support\ReleasingWebTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * @internal
 */
final class ChannelDepthTest extends ReleasingWebTestCase
{
    use PulseServicesTrait;

    public function test_the_channels_view_lists_every_channel_with_its_depth_and_a_level_against_the_thresholds(): void
    {
        $this->configurePulseWithServices('orders');
        $this->configurePulse([
            ...$this->currentEnvironment(),
            'PULSE_QUEUE_WARNING' => 'orders:invoices=500,*=1000',
            'PULSE_QUEUE_CRITICAL' => 'orders:invoices=800,*=5000',
        ]);
        $client = $this->clientAnswering($this->channels());

        $crawler = $client->request('GET', '/services/orders/channels');

        $rows = [];
        foreach (['invoices', 'emails', 'bulk', 'small'] as $channel) {
            $row = $crawler->filter(sprintf('[data-hub-channels] tr[data-channel="%s"]', $channel));
            $rows[$channel] = [$row->filter('[data-ready]')->text(), $row->filter('[data-level]')->attr('data-level')];
        }
        self::assertSame(['invoices' => ['600', 'warning'], 'emails' => ['1,500', 'warning'], 'bulk' => ['6,000', 'critical'], 'small' => ['5', 'ok']], $rows);
    }

    public function test_the_consumers_column_counts_consumers_where_the_broker_reports_them_and_says_not_reported_where_it_does_not(): void
    {
        $this->configurePulseWithServices('orders');
        $client = $this->clientAnswering($this->channels());

        $crawler = $client->request('GET', '/services/orders/channels');

        self::assertSame('2', $crawler->filter('tr[data-channel="invoices"] [data-consumers]')->text());
        self::assertSame('not reported', $crawler->filter('tr[data-channel="emails"] [data-consumers]')->text());
        self::assertSame('not reported', $crawler->filter('tr[data-channel="small"] [data-consumers]')->text());
        self::assertSame('3', $crawler->filter('tr[data-channel="emails"] [data-delayed]')->text());
    }

    public function test_each_channel_names_its_transport_and_the_page_says_which_numbers_each_transport_does_not_report(): void
    {
        $this->configurePulseWithServices('orders');
        $client = $this->clientAnswering([
            ['name' => 'parcels', 'kind' => 'async', 'transport' => 'kafka', 'ready' => 4, 'delayed' => null, 'inFlight' => null, 'consumers' => null, 'probeError' => null],
            ['name' => 'invoices', 'kind' => 'async', 'transport' => 'amqp', 'ready' => 1, 'delayed' => null, 'inFlight' => null, 'consumers' => 2, 'probeError' => null],
            ['name' => 'local', 'kind' => 'queue', 'transport' => 'in_memory', 'ready' => null, 'delayed' => null, 'inFlight' => null, 'consumers' => null, 'probeError' => null],
        ]);

        $crawler = $client->request('GET', '/services/orders/channels');

        self::assertSame('Kafka', $crawler->filter('tr[data-channel="parcels"] [data-channel-transport]')->text());
        self::assertSame('RabbitMQ', $crawler->filter('tr[data-channel="invoices"] [data-channel-transport]')->text());
        self::assertSame('in memory', $crawler->filter('tr[data-channel="local"] [data-channel-transport]')->text());
        self::assertSame(["Kafka reports waiting (the consumer group's lag); not scheduled, being handled or running consumers.", 'RabbitMQ reports waiting and running consumers; not scheduled or being handled.'], $crawler->filter('[data-transport-reports] li')->each(static fn ($item): string => $item->text()));
        self::assertSame('What each transport reports', $crawler->filter('[data-transport-reports] h3')->text());
    }

    public function test_a_channel_held_by_a_transport_without_a_depth_probe_is_named_after_it_and_one_whose_transport_the_service_does_not_name_says_not_reported(): void
    {
        $this->configurePulseWithServices('orders');
        $client = $this->clientAnswering([
            ['name' => 'audit', 'kind' => 'async', 'transport' => 'amqp_stream', 'ready' => null, 'delayed' => null, 'inFlight' => null, 'consumers' => null, 'probeError' => null],
            ['name' => 'laravel', 'kind' => 'async', 'transport' => 'laravel_queue', 'ready' => null, 'delayed' => null, 'inFlight' => null, 'consumers' => null, 'probeError' => null],
            ['name' => 'messenger', 'kind' => 'async', 'transport' => 'symfony_messenger', 'ready' => null, 'delayed' => null, 'inFlight' => null, 'consumers' => null, 'probeError' => null],
            ['name' => 'custom', 'kind' => 'queue', 'transport' => null, 'ready' => null, 'delayed' => null, 'inFlight' => null, 'consumers' => null, 'probeError' => null],
        ]);

        $crawler = $client->request('GET', '/services/orders/channels');

        $transports = [];
        foreach (['audit', 'laravel', 'messenger', 'custom'] as $channel) {
            $pill = $crawler->filter(sprintf('tr[data-channel="%s"] [data-channel-transport]', $channel));
            $transports[$channel] = [$pill->text(), $pill->attr('title')];
        }
        self::assertSame([
            'audit' => ['RabbitMQ Streams', 'The transport that holds this channel'],
            'laravel' => ['Laravel Queue', 'The transport that holds this channel'],
            'messenger' => ['Symfony Messenger', 'The transport that holds this channel'],
            'custom' => ['not reported', 'The service does not report which transport holds this channel'],
        ], $transports);
        self::assertSame(['RabbitMQ Streams reports nothing; not waiting, scheduled, being handled or running consumers.', 'Laravel Queue reports nothing; not waiting, scheduled, being handled or running consumers.', 'Symfony Messenger reports nothing; not waiting, scheduled, being handled or running consumers.'], $crawler->filter('[data-transport-reports] li')->each(static fn ($item): string => $item->text()));
        self::assertSame('4 channels: 4 size unknown.', $crawler->filter('[data-verdict-sentence]')->text());
        self::assertSame('Size unknown: see what each transport reports · custom: its transport does not report queue size, so Pulse cannot tell whether messages pile up there; that is a limit of the transport, not a fault', preg_replace('/\s+/', ' ', trim($crawler->filter('[data-verdict-meta]')->text())));
        self::assertSame('#' . $crawler->filter('[data-transport-reports]')->attr('id'), $crawler->filter('[data-verdict-meta] a')->attr('href'));
    }

    public function test_the_channels_view_says_when_pulse_marks_a_channel(): void
    {
        $this->configurePulseWithServices('orders');
        $this->configurePulse([...$this->currentEnvironment(), 'PULSE_QUEUE_WARNING' => 'orders:invoices=500,*=1000', 'PULSE_QUEUE_CRITICAL' => '5000', 'PULSE_CHANNEL_STALLED_AFTER' => '120']);
        $client = $this->clientAnswering($this->channels());

        $crawler = $client->request('GET', '/services/orders/channels');

        self::assertSame('Pulse marks a channel as warning at orders:invoices=500, *=1000 waiting messages, critical at 5,000 and not draining when the waiting messages have not gone down for more than 2 min.', preg_replace('/\s+/', ' ', $crawler->filter('[data-channel-limits]')->text()));
    }

    public function test_a_channel_whose_size_is_unknown_is_never_counted_as_not_stuck(): void
    {
        $this->configurePulseWithServices('orders');
        $client = $this->clientAnswering([
            ['name' => 'small', 'kind' => 'queue', 'ready' => 5, 'delayed' => 0, 'inFlight' => 0, 'consumers' => null, 'probeError' => null],
            ['name' => 'laravel', 'kind' => 'async', 'transport' => 'laravel_queue', 'ready' => null, 'delayed' => null, 'inFlight' => null, 'consumers' => null, 'probeError' => null],
        ]);

        self::assertSame('2 channels: 1 not stuck · 1 size unknown.', $client->request('GET', '/services/orders/channels')->filter('[data-verdict-sentence]')->text());
        self::assertSame('2 channels · 1 not stuck · 1 size unknown', trim((string) preg_replace('/\s+/', ' ', $client->request('GET', '/services')->filter('tr[data-service="orders"] td[data-column="channels"]')->text())));
    }

    public function test_a_channel_that_could_not_be_measured_shows_why(): void
    {
        $this->configurePulseWithServices('orders');
        $client = $this->clientAnswering($this->channels());

        $crawler = $client->request('GET', '/services/orders/channels');

        $row = $crawler->filter('tr[data-channel="ghost"]');
        self::assertStringContainsString("queue 'ghost' does not exist", $row->filter('[data-probe-error]')->text());
        self::assertSame('unknown', $row->filter('[data-level]')->attr('data-level'));
    }

    public function test_the_services_table_counts_the_channels_over_a_threshold_and_links_to_them(): void
    {
        $this->configurePulseWithServices('orders');
        $client = $this->clientAnswering($this->channels());

        $crawler = $client->request('GET', '/services');

        $badge = $crawler->filter('tr[data-service="orders"] [data-channels-over]');
        self::assertSame('2', $badge->text());
        self::assertSame('/services/orders/channels', $badge->filter('a')->attr('href'));
    }

    public function test_a_service_with_no_channel_over_a_threshold_shows_none_over(): void
    {
        $this->configurePulseWithServices('orders');
        $client = $this->clientAnswering([['name' => 'small', 'kind' => 'queue', 'ready' => 5, 'delayed' => 0, 'inFlight' => 0, 'consumers' => null, 'probeError' => null]]);

        $crawler = $client->request('GET', '/services');

        self::assertCount(0, $crawler->filter('tr[data-service="orders"] [data-channels-over]'));
        self::assertSame('1 channel · none stuck', trim((string) preg_replace('/\s+/', ' ', $crawler->filter('tr[data-service="orders"] td[data-column="channels"]')->text())));
    }

    public function test_the_channel_a_service_answers_pulse_through_is_left_out_of_its_channels_while_pulse_reads_it(): void
    {
        $this->configurePulseWithServices('orders');
        $client = $this->clientAnswering([
            ['name' => 'small', 'kind' => 'queue', 'ready' => 5, 'delayed' => 0, 'inFlight' => 0, 'consumers' => null, 'probeError' => null],
            ['name' => 'monitoring_replies', 'kind' => 'queue', 'ready' => 1, 'delayed' => 0, 'inFlight' => 0, 'consumers' => 1, 'probeError' => null],
        ], $this->answeringPulseThrough('monitoring_replies'));

        $crawler = $client->request('GET', '/services/orders/channels');

        self::assertSame(['small'], $crawler->filter('[data-hub-channels] tr[data-channel]')->each(static fn ($row): string => (string) $row->attr('data-channel')));
        self::assertSame('1 channel · none stuck', trim((string) preg_replace('/\s+/', ' ', $client->request('GET', '/services')->filter('tr[data-service="orders"] td[data-column="channels"]')->text())));
    }

    public function test_the_channel_a_service_answers_pulse_through_is_listed_with_the_reason_when_no_consumer_reads_it(): void
    {
        $this->configurePulseWithServices('orders');
        $client = $this->clientAnswering([
            ['name' => 'monitoring_replies', 'kind' => 'queue', 'ready' => 0, 'delayed' => 0, 'inFlight' => 0, 'consumers' => 0, 'probeError' => null],
        ], $this->answeringPulseThrough('monitoring_replies'));

        $row = $client->request('GET', '/services/orders/channels')->filter('[data-hub-channels] tr[data-channel="monitoring_replies"]');

        self::assertSame('orders answers Pulse through this channel, and no consumer reads it, so Pulse stops hearing from orders. Start the consumer of monitoring_replies in Pulse: bin/console ecotone:run monitoring_replies.', $row->filter('[data-pulse-reply-channel]')->text());
    }

    public function test_the_channel_a_service_answers_pulse_through_is_listed_with_the_reason_when_answers_pile_up_on_it(): void
    {
        $this->configurePulseWithServices('orders');
        $client = $this->clientAnswering([
            ['name' => 'monitoring_replies', 'kind' => 'queue', 'ready' => 6000, 'delayed' => 0, 'inFlight' => 0, 'consumers' => null, 'probeError' => null],
        ], $this->answeringPulseThrough('monitoring_replies'));

        $row = $client->request('GET', '/services/orders/channels')->filter('[data-hub-channels] tr[data-channel="monitoring_replies"]');

        self::assertSame('orders answers Pulse through this channel, and its answers pile up here, so Pulse shows orders late or not at all. Check that the consumer of monitoring_replies runs in Pulse: bin/console ecotone:run monitoring_replies.', $row->filter('[data-pulse-reply-channel]')->text());
    }

    public function test_the_doctor_lists_the_effective_thresholds(): void
    {
        $this->configurePulseWithServices('orders');
        $this->configurePulse([
            ...$this->currentEnvironment(),
            'PULSE_QUEUE_WARNING' => 'orders:invoices=500,*=1000',
            'PULSE_QUEUE_CRITICAL' => '8000',
        ]);
        $command = new CommandTester((new Application(self::bootKernel()))->find('ecotone:pulse:doctor'));
        $command->execute(['--format' => 'json']);

        $checks = [];
        foreach (json_decode($command->getDisplay(), true, flags: JSON_THROW_ON_ERROR)['checks'] as $check) {
            $checks[$check['name']] = $check;
        }

        self::assertSame('info', $checks['queue thresholds']['status']);
        self::assertSame('warning: orders:invoices=500, *=1000; critical: 8000', $checks['queue thresholds']['message']);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function channels(): array
    {
        return [
            ['name' => 'invoices', 'kind' => 'async', 'ready' => 600, 'delayed' => 0, 'inFlight' => null, 'consumers' => 2, 'probeError' => null],
            ['name' => 'emails', 'kind' => 'async', 'ready' => 1500, 'delayed' => 3, 'inFlight' => 7, 'consumers' => null, 'probeError' => null],
            ['name' => 'bulk', 'kind' => 'queue', 'ready' => 6000, 'delayed' => 0, 'inFlight' => 0, 'consumers' => null, 'probeError' => null],
            ['name' => 'small', 'kind' => 'queue', 'ready' => 5, 'delayed' => null, 'inFlight' => null, 'consumers' => null, 'probeError' => null],
            ['name' => 'ghost', 'kind' => 'queue', 'ready' => null, 'delayed' => null, 'inFlight' => null, 'consumers' => null, 'probeError' => "RabbitMQ queue 'ghost' does not exist"],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function answeringPulseThrough(string $channel): array
    {
        return [['referenceName' => 'ecotone.pulse.distributed_bus', 'commandMapping' => ['ecotone_pulse' => $channel], 'eventSubscriptions' => [], 'asynchronousChannel' => null]];
    }

    /**
     * @param list<array<string, mixed>> $channels
     * @param list<array<string, mixed>> $serviceMaps
     */
    private function clientAnswering(array $channels, array $serviceMaps = []): KernelBrowser
    {
        $client = static::createClient();
        $client->disableReboot();
        $this->setUpPulseDatabase($client->getKernel());
        $orders = $this->serviceAnsweringWith('orders', json_encode([
            'schemaVersion' => 2,
            'serviceName' => 'orders',
            'takenAt' => '2026-10-20T12:00:00+00:00',
            'overview' => ['ecotoneVersion' => '2.0.0', 'phpVersion' => '8.5.3', 'framework' => 'symfony', 'licence' => ['enterprise' => true, 'expiresAt' => null]],
            'flowGraph' => ['nodes' => [], 'edges' => []],
            'topology' => ['serviceMaps' => $serviceMaps],
            'channels' => $channels,
        ], JSON_THROW_ON_ERROR));
        $client->request('GET', '/services');
        $this->runService($orders, 'orders');
        $this->runPulseWorker($client->getKernel());

        return $client;
    }

    /**
     * @return array<string, string>
     */
    private function currentEnvironment(): array
    {
        $environment = [];
        foreach (['ECOTONE_LICENCE_KEY', 'PULSE_SERVICE_NAME', 'PULSE_CHANNEL', 'PULSE_TRANSPORT_DSN', 'PULSE_SERVICES'] as $name) {
            $environment[$name] = $_SERVER[$name];
        }

        return $environment;
    }
}
