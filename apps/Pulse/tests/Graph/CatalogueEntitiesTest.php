<?php

declare(strict_types=1);

namespace App\Tests\Graph;

use App\Tests\Support\DistributedServicesTrait;
use App\Tests\Support\ReleasingWebTestCase;
use Ecotone\Api\Attribute\Aggregate;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\Identifier;
use Ecotone\Api\Attribute\NamedEvent;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\ExtensionObject\DistributedServiceMap;
use Ecotone\Api\Modelling\WithEvents;
use Ecotone\Api\Projecting\FromStream;
use Ecotone\Api\Projecting\Projection;
use Symfony\Component\DomCrawler\Crawler;

/**
 * @internal
 */
final class CatalogueEntitiesTest extends ReleasingWebTestCase
{
    use DistributedServicesTrait;

    public function test_the_catalogue_offers_aggregates_and_projections_beside_the_kinds_of_messages(): void
    {
        $crawler = $this->catalogueOf('/catalogue');

        self::assertStringContainsString('Aggregates · 1', $crawler->filter('[data-catalogue-kind-filter="aggregate"]')->text());
        self::assertStringContainsString('Projections · 1', $crawler->filter('[data-catalogue-kind-filter="projection"]')->text());
    }

    public function test_an_aggregate_is_listed_with_the_commands_it_handles_the_events_it_records_and_the_queries_it_answers(): void
    {
        $crawler = $this->catalogueOf('/catalogue?kind=aggregate');

        $aggregate = $crawler->filter('[data-catalogue-entity="aggregate"][data-service="orders"][data-name="CatalogueEntityCart"]');
        self::assertCount(1, $aggregate);
        self::assertStringContainsString('cart.open', $aggregate->filter('[data-entity-commands]')->text());
        self::assertStringContainsString('CatalogueEntityCartOpened', $aggregate->filter('[data-entity-events]')->text());
        self::assertStringContainsString('cart.items', $aggregate->filter('[data-entity-queries]')->text());
        self::assertStringStartsWith('/catalogue/orders/node?id=', (string) $aggregate->filter('[data-entity-page]')->attr('href'));
        self::assertSame('/catalogue/orders/node?id=' . urlencode('message:cart.open'), str_replace('message:', urlencode('message:'), (string) $aggregate->filter('[data-entity-commands] a')->attr('href')));
        self::assertSame(['CatalogueEntityCartOpened'], $aggregate->filter('[data-entity-events] a')->each(static fn (Crawler $message): string => $message->text()));
        self::assertCount(0, $crawler->filter('[data-catalogue-entity="projection"]'));
        self::assertCount(0, $crawler->filter('[data-message]'));
    }

    public function test_a_projection_is_listed_with_the_events_it_projects_and_the_streams_it_reads(): void
    {
        $crawler = $this->catalogueOf('/catalogue?kind=projection');

        $projection = $crawler->filter('[data-catalogue-entity="projection"][data-service="orders"][data-name="cart_list"]');
        self::assertCount(1, $projection);
        self::assertStringContainsString('CatalogueEntityCartOpened', $projection->filter('[data-entity-events]')->text());
        self::assertStringContainsString('carts', $projection->filter('[data-entity-streams]')->text());
        self::assertSame('/services/orders/projections', $projection->filter('[data-entity-status-page]')->attr('href'));
        self::assertCount(0, $crawler->filter('[data-catalogue-entity="aggregate"]'));
    }

    public function test_the_search_finds_an_aggregate_and_a_projection_by_name(): void
    {
        $crawler = $this->catalogueOf('/catalogue?q=cart_list');

        self::assertCount(1, $crawler->filter('[data-catalogue-entity="projection"][data-name="cart_list"]'));
        self::assertCount(0, $crawler->filter('[data-catalogue-entity="aggregate"]'));
    }

    public function test_services_with_messages_only_offer_no_aggregates_and_no_projections(): void
    {
        $this->configurePulseWithServices('orders', 'billing');
        $client = $this->pulseWebClient();
        $this->pulseHavingHeardFrom($client, ['orders' => $this->ordersSendingInvoiceCommandToBilling(), 'billing' => $this->billingCreatingInvoices()]);

        $catalogue = $client->request('GET', '/catalogue');
        $aggregates = $client->request('GET', '/catalogue?kind=aggregate');

        self::assertCount(0, $catalogue->filter('[data-catalogue-kind-filter="aggregate"]'));
        self::assertCount(0, $catalogue->filter('[data-catalogue-kind-filter="projection"]'));
        self::assertResponseIsSuccessful();
        self::assertCount(0, $aggregates->filter('[data-catalogue-entity]'));
        self::assertStringContainsString('Aggregates · 0', $aggregates->filter('[data-catalogue-kind-filter="aggregate"]')->text());
    }

    private function catalogueOf(string $uri): Crawler
    {
        $this->configurePulseWithServices('orders');
        $client = $this->pulseWebClient();
        $handlers = new class () {
            #[EventHandler(endpointId: 'cart.opened.notifier')]
            public function whenOpened(CatalogueEntityCartOpened $event): void
            {
            }
        };
        $projection = new #[Projection('cart_list'), FromStream('carts')] class () {
            #[EventHandler(endpointId: 'cart_list.opened')]
            public function whenOpened(CatalogueEntityCartOpened $event): void
            {
            }
        };
        $this->pulseHavingHeardFrom($client, ['orders' => $this->distributedService('orders', $handlers, DistributedServiceMap::initialize(), [], [new CatalogueEntityCart(), $projection])]);

        return $client->request('GET', $uri);
    }
}

#[NamedEvent('cart.opened')]
final class CatalogueEntityCartOpened
{
}

#[Aggregate]
final class CatalogueEntityCart
{
    use WithEvents;

    #[Identifier]
    private string $id = 'cart';

    #[CommandHandler('cart.open', endpointId: 'cart.open.handler')]
    public static function open(array $payload): static
    {
        $cart = new static();
        $cart->recordThat(new CatalogueEntityCartOpened());

        return $cart;
    }

    #[QueryHandler('cart.items', endpointId: 'cart.items.handler')]
    public function items(): array
    {
        return [];
    }
}
