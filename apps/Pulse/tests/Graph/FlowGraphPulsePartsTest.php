<?php

declare(strict_types=1);

namespace App\Tests\Graph;

use App\Tests\Support\Diagram;
use App\Tests\Support\PulseServicesTrait;
use App\Tests\Support\ReleasingWebTestCase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;

/**
 * @internal
 */
final class FlowGraphPulsePartsTest extends ReleasingWebTestCase
{
    use PulseServicesTrait;

    public function test_the_bus_and_the_channel_a_service_answers_pulse_through_are_not_drawn_for_a_service_that_still_reports_them(): void
    {
        $client = $this->ordersReporting(
            serviceMaps: [['referenceName' => 'ecotone.pulse.distributed_bus', 'commandMapping' => ['ecotone_pulse' => 'monitoring_replies'], 'eventSubscriptions' => [], 'asynchronousChannel' => null]],
            pulseNodes: [
                ['id' => 'channel:monitoring_replies', 'kind' => 'channel', 'label' => 'monitoring_replies', 'attributes' => ['name' => 'monitoring_replies', 'pollable' => true]],
                ['id' => 'distributed:ecotone.pulse.distributed_bus', 'kind' => 'distributedBus', 'label' => 'Distributed Bus: ecotone.pulse.distributed_bus', 'attributes' => ['reference' => 'ecotone.pulse.distributed_bus', 'commandMapping' => ['ecotone_pulse' => 'monitoring_replies'], 'eventSubscriptions' => []]],
            ],
            pulseEdges: [['from' => 'distributed:ecotone.pulse.distributed_bus', 'to' => 'channel:monitoring_replies', 'kind' => 'sendsTo', 'attributes' => ['targetService' => 'ecotone_pulse']]]
        );

        self::assertSame(['CommandHandler order.place Orders::place'], $this->labelsOf($client->request('GET', '/flow')));
    }

    public function test_a_bus_of_the_application_stays_drawn_without_its_way_to_pulse(): void
    {
        $client = $this->ordersReporting(
            serviceMaps: [['referenceName' => 'Ecotone\Api\Gateway\DistributedBus', 'commandMapping' => ['billing' => 'billing_channel', 'ecotone_pulse' => 'monitoring_replies'], 'eventSubscriptions' => [], 'asynchronousChannel' => null]],
            pulseNodes: [
                ['id' => 'channel:monitoring_replies', 'kind' => 'channel', 'label' => 'monitoring_replies', 'attributes' => ['name' => 'monitoring_replies', 'pollable' => true]],
                ['id' => 'channel:billing_channel', 'kind' => 'channel', 'label' => 'billing_channel', 'attributes' => ['name' => 'billing_channel', 'pollable' => true]],
                ['id' => 'distributed:Ecotone\Api\Gateway\DistributedBus', 'kind' => 'distributedBus', 'label' => 'Distributed Bus', 'attributes' => ['reference' => 'Ecotone\Api\Gateway\DistributedBus', 'commandMapping' => ['billing' => 'billing_channel', 'ecotone_pulse' => 'monitoring_replies'], 'eventSubscriptions' => []]],
            ],
            pulseEdges: [
                ['from' => 'distributed:Ecotone\Api\Gateway\DistributedBus', 'to' => 'channel:monitoring_replies', 'kind' => 'sendsTo', 'attributes' => ['targetService' => 'ecotone_pulse']],
                ['from' => 'distributed:Ecotone\Api\Gateway\DistributedBus', 'to' => 'channel:billing_channel', 'kind' => 'sendsTo', 'attributes' => ['targetService' => 'billing']],
            ]
        );

        $diagram = Diagram::fromPage($client->request('GET', '/flow?channels=show'));

        self::assertSame(['Channel billing_channel', 'CommandHandler order.place Orders::place', 'Distributed Bus'], $this->labelsOf($client->getCrawler()));
        self::assertSame(['to billing'], array_values(array_filter(array_column($diagram->edges, 'label'))));
    }

    public function test_searching_for_the_channel_a_service_answers_pulse_through_finds_nothing(): void
    {
        $client = $this->ordersReporting(
            serviceMaps: [['referenceName' => 'ecotone.pulse.distributed_bus', 'commandMapping' => ['ecotone_pulse' => 'monitoring_replies'], 'eventSubscriptions' => [], 'asynchronousChannel' => null]],
            pulseNodes: [
                ['id' => 'channel:monitoring_replies', 'kind' => 'channel', 'label' => 'monitoring_replies', 'attributes' => ['name' => 'monitoring_replies', 'pollable' => true]],
                ['id' => 'distributed:ecotone.pulse.distributed_bus', 'kind' => 'distributedBus', 'label' => 'Distributed Bus: ecotone.pulse.distributed_bus', 'attributes' => ['reference' => 'ecotone.pulse.distributed_bus', 'commandMapping' => ['ecotone_pulse' => 'monitoring_replies'], 'eventSubscriptions' => []]],
            ],
            pulseEdges: [['from' => 'distributed:ecotone.pulse.distributed_bus', 'to' => 'channel:monitoring_replies', 'kind' => 'sendsTo', 'attributes' => ['targetService' => 'ecotone_pulse']]]
        );

        foreach (['monitoring_replies', 'ecotone.pulse', 'Distributed Bus'] as $query) {
            $page = $client->request('GET', '/search?q=' . urlencode($query));

            self::assertResponseIsSuccessful();
            self::assertCount(0, $page->filter('[data-search-result]'));
        }
        $client->request('GET', '/search?q=order.place');
        self::assertResponseRedirects();
    }

    /**
     * @param list<array<string, mixed>> $serviceMaps
     * @param list<array<string, mixed>> $pulseNodes
     * @param list<array<string, mixed>> $pulseEdges
     */
    private function ordersReporting(array $serviceMaps, array $pulseNodes, array $pulseEdges): KernelBrowser
    {
        $this->configurePulseWithServices('orders');
        $client = static::createClient();
        $client->disableReboot();
        $this->setUpPulseDatabase($client->getKernel());
        $orders = $this->serviceAnsweringWith('orders', json_encode([
            'schemaVersion' => 2,
            'serviceName' => 'orders',
            'takenAt' => '2026-10-20T12:00:00+00:00',
            'overview' => ['ecotoneVersion' => '2.0.0-beta.14', 'phpVersion' => '8.5.3', 'framework' => 'symfony', 'licence' => ['enterprise' => true, 'expiresAt' => null]],
            'flowGraph' => [
                'nodes' => [
                    ...$pulseNodes,
                    ['id' => 'handler:App\Orders::place', 'kind' => 'commandHandler', 'label' => 'App\Orders::place', 'attributes' => ['class' => 'App\Orders', 'method' => 'place']],
                    ['id' => 'message:order.place', 'kind' => 'command', 'label' => 'order.place', 'attributes' => ['routingKey' => 'order.place', 'class' => null, 'handled' => true]],
                ],
                'edges' => [
                    ...$pulseEdges,
                    ['from' => 'message:order.place', 'to' => 'handler:App\Orders::place', 'kind' => 'routedTo', 'attributes' => []],
                ],
            ],
            'topology' => ['serviceMaps' => $serviceMaps],
            'channels' => [],
        ], JSON_THROW_ON_ERROR));
        $client->request('GET', '/services');
        $this->runService($orders, 'orders');
        $this->runPulseWorker($client->getKernel());

        return $client;
    }

    /**
     * @return list<string>
     */
    private function labelsOf(Crawler $page): array
    {
        $labels = array_values(array_column(Diagram::fromPage($page)->nodes, 'label'));
        sort($labels);

        return $labels;
    }
}
