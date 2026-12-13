<?php

declare(strict_types=1);

namespace App\Tests\Graph;

use App\Tests\Support\Diagram;
use App\Tests\Support\DistributedServicesTrait;
use App\Tests\Support\ReleasingWebTestCase;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\InternalHandler;
use Ecotone\Api\ExtensionObject\DistributedServiceMap;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * @internal
 */
final class FlowGraphInternalHandlerTest extends ReleasingWebTestCase
{
    use DistributedServicesTrait;

    public function test_an_internal_handler_names_the_channel_it_listens_on(): void
    {
        $diagram = Diagram::fromPage($this->warehouse()->request('GET', '/flow'));

        $label = array_values(array_filter($diagram->nodes, fn (array $node) => $node['kind'] === 'internalHandler'))[0];
        self::assertSame('listens on parcel.label', $label['detail']);
    }

    public function test_the_legend_says_an_internal_handler_is_the_applications_own_and_no_bus_reaches_it(): void
    {
        $legend = $this->warehouse()->request('GET', '/flow')->filter('[data-graph-legend] [data-legend-node="internal"]');

        self::assertSame('Internal handler a handler of the application itself that listens on a named channel: no Command, Event or Query Bus reaches it', trim((string) preg_replace('/\s+/', ' ', $legend->text())));
    }

    public function test_the_page_of_an_internal_handler_says_how_a_message_reaches_it(): void
    {
        $client = $this->warehouse();
        $label = array_values(array_filter(Diagram::fromPage($client->request('GET', '/flow'))->nodes, fn (array $node) => $node['kind'] === 'internalHandler'))[0];
        parse_str((string) parse_url((string) $label['href'], PHP_URL_QUERY), $query);

        $page = $client->request('GET', '/catalogue/warehouse/node?id=' . urlencode(substr((string) $query['focus'], strlen('warehouse:'))));

        self::assertResponseIsSuccessful();
        self::assertSame('An internal handler of warehouse: a handler of the application itself that listens on channel parcel.label. No Command, Event or Query Bus reaches it, a message gets to it only through that channel. It runs synchronously, in the process that sends the message.', $page->filter('[data-node-sentence]')->text());
    }

    private function warehouse(): KernelBrowser
    {
        $this->configurePulseWithServices('warehouse');
        $client = $this->pulseWebClient();
        $handlers = new class () {
            #[CommandHandler('parcel.pack', endpointId: 'parcel.pack.handler', outputChannelName: 'parcel.label')]
            public function pack(array $payload): array
            {
                return $payload;
            }

            #[InternalHandler('parcel.label', endpointId: 'parcel.label.handler')]
            public function label(array $payload): void
            {
            }
        };
        $this->pulseHavingHeardFrom($client, ['warehouse' => $this->distributedService(service: 'warehouse', handler: $handlers, serviceMap: DistributedServiceMap::initialize())]);

        return $client;
    }
}
