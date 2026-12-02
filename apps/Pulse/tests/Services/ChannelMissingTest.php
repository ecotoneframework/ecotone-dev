<?php

declare(strict_types=1);

namespace App\Tests\Services;

use App\Tests\Support\Brokers;
use App\Tests\Support\PulseServicesTrait;
use App\Tests\Support\ReleasingWebTestCase;
use Ecotone\Api\Amqp\AmqpBackedMessageChannelBuilder;
use Ecotone\Api\Amqp\AmqpExtConnectionFactory;
use Ecotone\Api\Amqp\AmqpLibConnectionFactory;
use Ecotone\Api\ExtensionObject\DistributedServiceMap;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Pulse\PulseConfiguration;
use Ecotone\Test\LicenceTesting;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * @internal
 */
final class ChannelMissingTest extends ReleasingWebTestCase
{
    use PulseServicesTrait;


    public function test_a_service_whose_channel_does_not_exist_on_the_broker_is_shown_as_channel_missing_with_the_destination(): void
    {
        $client = $this->pulseOnAmqp();

        $crawler = $client->request('GET', '/services');

        self::assertResponseIsSuccessful();
        self::assertSame('channel_missing', $crawler->filter('[data-service="orders"] [data-status]')->attr('data-status'));
        self::assertStringContainsString(sprintf("'%s' does not exist", $this->serviceChannels['orders']), $crawler->filter('[data-service="orders"] [data-request-error]')->text());
    }

    public function test_the_home_tile_of_a_service_whose_channel_is_missing_is_critical_and_names_the_channel(): void
    {
        $client = $this->pulseOnAmqp();

        $crawler = $client->request('GET', '/');

        $problem = $crawler->filter('[data-tile="orders"] [data-problem="channel-missing"]');
        self::assertSame('critical', $problem->attr('data-problem-severity'));
        self::assertSame(sprintf('Request channel "%s" does not exist on the broker', $this->serviceChannels['orders']), trim($problem->filter('a')->text()));
        self::assertSame('/services/orders#diagnose', $problem->filter('a')->attr('href'));
    }

    public function test_the_service_becomes_connected_once_it_has_created_its_channel(): void
    {
        $client = $this->pulseOnAmqp();
        $client->request('GET', '/services');
        $this->runPulseWorker($client->getKernel());
        $orders = $this->amqpService('orders');
        $orders->run($this->serviceChannels['orders'], ExecutionPollingMetadata::createWithTestingSetup());

        $this->advanceTimeBy(60);
        $client->request('GET', '/services');
        $this->runService($orders, 'orders');
        $this->runPulseWorker($client->getKernel());
        $crawler = $client->request('GET', '/services');

        self::assertSame('connected', $crawler->filter('[data-service="orders"] [data-status]')->attr('data-status'));
        self::assertCount(0, $crawler->filter('[data-service="orders"] [data-request-error]'));
    }

    public function test_the_page_of_a_service_whose_channel_exists_again_says_so_instead_of_calling_it_missing(): void
    {
        $client = $this->pulseOnAmqp();
        $client->request('GET', '/services');
        $this->runPulseWorker($client->getKernel());
        $orders = $this->amqpService('orders');
        $orders->run($this->serviceChannels['orders'], ExecutionPollingMetadata::createWithTestingSetup());

        $crawler = $client->request('GET', '/services/orders');

        $channel = $this->serviceChannels['orders'];
        self::assertSame('warning', $crawler->filter('main [data-verdict]')->first()->attr('data-verdict'));
        self::assertSame(sprintf('The request channel %s of orders was missing when Pulse last asked and exists again; Pulse asks orders again within 20 s.', $channel), $crawler->filter('main [data-verdict-sentence]')->first()->text());
        self::assertSame('Channel was missing', $crawler->filter('[data-hub-status]')->text());
        $problem = $crawler->filter('[data-hub-problems] [data-problem="channel-missing"]');
        self::assertSame('warning', $problem->attr('data-problem-severity'));
        self::assertSame(sprintf('Request channel "%s" was missing when Pulse last asked; it exists again', $channel), $problem->filter('[data-problem-text]')->text());
        self::assertCount(1, $crawler->filter('[data-hub-refresh] button'));
    }

    public function test_a_missing_channel_is_asked_again_only_once_the_snapshot_freshness_window_has_passed(): void
    {
        $client = $this->pulseOnAmqp();
        $client->request('GET', '/services');
        $this->runPulseWorker($client->getKernel());
        $orders = $this->amqpService('orders');
        $orders->run($this->serviceChannels['orders'], ExecutionPollingMetadata::createWithTestingSetup());

        $crawler = $client->request('GET', '/services');
        self::assertSame('channel_missing', $crawler->filter('[data-service="orders"] [data-status]')->attr('data-status'));

        $this->advanceTimeBy(60);
        $crawler = $client->request('GET', '/services');
        self::assertSame('waiting', $crawler->filter('[data-service="orders"] [data-status]')->attr('data-status'));
    }

    private function pulseOnAmqp(): KernelBrowser
    {
        $suffix = uniqid();
        $this->pulseChannel = 'pulse_' . $suffix;
        $this->serviceChannels = ['orders' => 'orders_' . $suffix];
        $this->configurePulse([
            'PULSE_CHANNEL' => $this->pulseChannel,
            'PULSE_TRANSPORT_DSN' => Brokers::amqpDsn(),
            'PULSE_SERVICES' => 'orders:' . $this->serviceChannels['orders'],
        ]);

        $client = static::createClient();
        $client->disableReboot();
        $this->setUpPulseInternalStorage($client->getKernel());

        return $client;
    }

    private function amqpService(string $service): FlowTestSupport
    {
        $connection = new AmqpExtConnectionFactory(['dsn' => Brokers::amqpDsn()]);

        return EcotoneLite::bootstrapFlowTesting(
            containerOrAvailableServices: [AmqpExtConnectionFactory::class => $connection, AmqpLibConnectionFactory::class => $connection],
            extensionObjects: [
                AmqpBackedMessageChannelBuilder::create($this->serviceChannels[$service])->withReceiveTimeout(1),
                AmqpBackedMessageChannelBuilder::create($this->pulseChannel),
                DistributedServiceMap::initialize()->withCommandMapping(targetServiceName: 'ecotone_pulse', channelName: $this->pulseChannel),
                ServiceConfiguration::createWithDefaults()->withServiceName($service),
                PulseConfiguration::createWithDefaults('ecotone_pulse'),
            ],
            enabledModules: [ModulePackageList::AMQP_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }
}
