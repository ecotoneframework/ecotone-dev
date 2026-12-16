<?php

declare(strict_types=1);

namespace App\Tests\Graph;

use App\Tests\Support\Diagram;
use App\Tests\Support\DistributedServicesTrait;
use App\Tests\Support\ReleasingWebTestCase;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\ExtensionObject\DistributedServiceMap;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * @internal
 */
final class FlowGraphCarriedSettingsTest extends ReleasingWebTestCase
{
    use DistributedServicesTrait;

    public function test_a_handler_names_the_asynchronous_channel_it_runs_on_while_channels_are_hidden(): void
    {
        $client = $this->shippingWorkingAsynchronously();

        $diagram = Diagram::fromPage($client->request('GET', '/flow'));

        self::assertSame([], array_values(array_filter($diagram->nodes, fn (array $node) => $node['label'] === 'Channel shipping_work')));
        self::assertSame(['shipping.pack' => 'shipping_work', 'shipping.label' => 'shipping_work'], array_column($diagram->nodes, 'async', 'name'));
    }

    public function test_finding_a_node_keeps_the_shown_channels_and_the_scope(): void
    {
        $client = $this->ordersAndBilling();
        $page = $client->request('GET', '/flow?channels=show&service=orders');

        $client->submit($page->filter('[data-flow-find]')->form(['find' => 'order.place']));

        self::assertResponseRedirects();
        parse_str((string) parse_url((string) $client->getResponse()->headers->get('Location'), PHP_URL_QUERY), $query);
        self::assertArrayNotHasKey('collapse', $query);
        self::assertSame('show', $query['channels']);
        self::assertSame('orders', $query['service']);
        self::assertStringStartsWith('orders:', $query['focus']);
    }

    public function test_choosing_services_or_a_scope_keeps_the_shown_channels(): void
    {
        $client = $this->ordersAndBilling();
        $page = $client->request('GET', '/flow?channels=show');

        foreach ($page->filter('[data-view-services] a')->links() as $choice) {
            $client->click($choice);

            self::assertSame('show', $client->getRequest()->query->getString('channels'));
        }
        self::assertCount(3, $page->filter('[data-view-services] a'));
    }

    public function test_folding_anything_but_channels_is_refused_naming_how_channels_are_shown_now(): void
    {
        $client = $this->shippingWorkingAsynchronously();

        $client->request('GET', '/flow?fold=handlers');

        self::assertResponseStatusCodeSame(404);
        self::assertStringContainsString('Cannot fold &quot;handlers&quot;: only channels could be folded, and they are hidden without it now. Remove the fold parameter to keep channels hidden, or use channels=show to draw every channel.', (string) $client->getResponse()->getContent());
    }

    public function test_asking_for_channels_with_anything_but_show_is_refused_naming_how_they_are_shown_and_hidden(): void
    {
        $client = $this->shippingWorkingAsynchronously();

        $client->request('GET', '/flow?channels=hide');

        self::assertResponseStatusCodeSame(404);
        self::assertStringContainsString('Cannot draw channels &quot;hide&quot;: channels and the Distributed Bus are hidden unless the address says channels=show. Use channels=show to draw them, or remove the channels parameter to keep them hidden.', (string) $client->getResponse()->getContent());
    }

    private function shippingWorkingAsynchronously(): KernelBrowser
    {
        $this->configurePulseWithServices('shipping');
        $client = $this->pulseWebClient();
        $handlers = new class () {
            #[Asynchronous('shipping_work')]
            #[CommandHandler('shipping.pack', endpointId: 'shipping.pack.handler')]
            public function pack(array $payload): void
            {
            }

            #[Asynchronous('shipping_work')]
            #[CommandHandler('shipping.label', endpointId: 'shipping.label.handler')]
            public function label(array $payload): void
            {
            }
        };
        $this->pulseHavingHeardFrom($client, ['shipping' => $this->distributedService(service: 'shipping', handler: $handlers, serviceMap: DistributedServiceMap::initialize(), extensionObjects: [SimpleMessageChannelBuilder::createQueueChannel('shipping_work')])]);

        return $client;
    }

    private function ordersAndBilling(): KernelBrowser
    {
        $this->configurePulseWithServices('orders', 'billing');
        $client = $this->pulseWebClient();
        $this->pulseHavingHeardFrom($client, ['orders' => $this->ordersSendingInvoiceCommandToBilling(), 'billing' => $this->billingCreatingInvoices()]);

        return $client;
    }
}
