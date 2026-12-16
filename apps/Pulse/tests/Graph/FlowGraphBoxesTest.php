<?php

declare(strict_types=1);

namespace App\Tests\Graph;

use App\Tests\Support\Diagram;
use App\Tests\Support\DistributedServicesTrait;
use App\Tests\Support\ReleasingWebTestCase;
use Ecotone\Api\Attribute\Aggregate;
use Ecotone\Api\Attribute\Apply;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\EventSourcingAggregate;
use Ecotone\Api\Attribute\Identifier;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\Attribute\Saga;
use Ecotone\Api\ExtensionObject\DistributedServiceMap;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\Gateway\EventBus;
use Ecotone\Api\Modelling\WithAggregateVersioning;
use Ecotone\Api\Projecting\FromStream;
use Ecotone\Api\Projecting\Projection;
use Ecotone\Api\Projecting\ProjectionBackfill;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * @internal
 */
final class FlowGraphBoxesTest extends ReleasingWebTestCase
{
    use DistributedServicesTrait;

    public function test_an_aggregate_is_a_box_holding_every_handler_it_exposes(): void
    {
        $diagram = Diagram::fromPage($this->ticketing()->request('GET', '/flow?queries=show'));

        self::assertSame([['kind' => 'aggregate', 'title' => 'BoxedConcert', 'nodes' => ['concert.cancel', 'concert.schedule', 'concert.seats', 'whenSalesClosed']]], $this->boxesNamed($diagram, 'BoxedConcert'));
        self::assertSame([], array_values(array_filter($diagram->nodes, fn (array $node) => $node['kind'] === 'aggregate')));
    }

    public function test_a_handler_in_a_box_is_named_by_its_method_alone(): void
    {
        $diagram = Diagram::fromPage($this->ticketing()->request('GET', '/flow'));

        $schedule = array_values(array_filter($diagram->nodes, fn (array $node) => $node['name'] === 'concert.schedule'))[0];
        self::assertSame('schedule', $schedule['secondary']);
        self::assertSame('BoxedConcert', $schedule['box']);
    }

    public function test_a_class_with_one_handler_is_a_box_like_a_class_with_several(): void
    {
        $diagram = Diagram::fromPage($this->ticketing()->request('GET', '/flow'));

        $lone = array_values(array_filter($diagram->nodes, fn (array $node) => $node['name'] === 'usher.seat'))[0];
        self::assertSame('class@anonymous', $lone['box']);
        self::assertSame('seat', $lone['secondary']);
        self::assertContains(['kind' => 'class', 'title' => 'class@anonymous', 'nodes' => ['usher.seat']], $this->boxesNamed($diagram, 'class@anonymous'));
        self::assertContains(['kind' => 'class', 'title' => 'class@anonymous', 'nodes' => ['box-office.close', 'box-office.open']], $this->boxesNamed($diagram, 'class@anonymous'));
        self::assertSame([], array_values(array_filter($diagram->nodes, static fn (array $node): bool => $node['box'] === null && str_ends_with($node['kind'], 'Handler'))));
    }

    public function test_an_arrow_ends_at_the_handler_inside_the_box(): void
    {
        $diagram = Diagram::fromPage($this->ticketing()->request('GET', '/flow'));

        self::assertTrue($diagram->hasEdge(fromService: 'ticketing', fromLabel: 'sales.closed', label: '', toService: 'ticketing', toLabel: 'BoxedConcert::whenSalesClosed'));
    }

    public function test_the_box_of_a_projection_names_the_channel_it_runs_on(): void
    {
        $this->configurePulseWithServices('ticketing');
        $client = $this->pulseWebClient();
        $handlers = new class () {
            #[CommandHandler('tickets.hold', endpointId: 'tickets.hold.handler')]
            public function hold(array $payload): void
            {
            }
        };
        $projection = new #[Projection('seat_map'), FromStream('seats'), ProjectionBackfill(asyncChannelName: 'seat_map_backfill')] class () {
            #[EventHandler('seat.held')]
            public function whenSeatHeld(array $event): void
            {
            }
        };
        $this->pulseHavingHeardFrom($client, ['ticketing' => $this->distributedService(service: 'ticketing', handler: $handlers, serviceMap: DistributedServiceMap::initialize(), extensionObjects: [SimpleMessageChannelBuilder::createQueueChannel('seat_map_backfill')], otherHandlers: [$projection])]);

        $boxes = Diagram::fromPage($client->request('GET', '/flow'))->boxes;

        self::assertContains(['projection', 'seat_map', 'on channel seat_map_backfill'], array_map(fn (array $box) => [$box['kind'], $box['title'], $box['note']], $boxes));
    }

    public function test_an_event_only_the_aggregate_is_known_to_apply_keeps_an_arrow_from_the_box_of_that_aggregate(): void
    {
        $this->configurePulseWithServices('ticketing');
        $client = $this->pulseWebClient();
        $this->pulseHavingHeardFrom($client, ['ticketing' => $this->distributedService(service: 'ticketing', handler: new BoxedBasket(), serviceMap: DistributedServiceMap::initialize())]);

        $diagram = Diagram::fromPage($client->request('GET', '/flow'));

        $owner = array_values(array_filter($diagram->nodes, fn (array $node) => $node['kind'] === 'aggregate'));
        self::assertSame([['BoxedBasket', 'BoxedBasket']], array_map(fn (array $node) => [$node['name'], $node['box']], $owner));
        self::assertTrue($diagram->hasEdge(fromService: 'ticketing', fromLabel: 'BoxedBasket', label: 'applies', toService: 'ticketing', toLabel: 'BoxedBasketStopped'));
    }

    public function test_an_event_the_aggregate_applies_keeps_its_arrow_when_only_another_class_is_seen_publishing_it(): void
    {
        $this->configurePulseWithServices('ticketing');
        $client = $this->pulseWebClient();
        $importer = new class () {
            #[CommandHandler('basket.import', endpointId: 'basket.import.handler')]
            public function import(array $payload, EventBus $eventBus): void
            {
                $eventBus->publish(new BoxedBasketStopped());
            }
        };
        $this->pulseHavingHeardFrom($client, ['ticketing' => $this->distributedService(service: 'ticketing', handler: new BoxedBasket(), serviceMap: DistributedServiceMap::initialize(), extensionObjects: [], otherHandlers: [$importer])]);

        $whole = Diagram::fromPage($client->request('GET', '/flow'));
        $followed = Diagram::fromPage($client->request('GET', (string) array_values(array_filter($whole->boxes, fn (array $box) => $box['title'] === 'BoxedBasket'))[0]['href']));

        self::assertTrue($whole->hasEdge(fromService: 'ticketing', fromLabel: '::import', label: 'emits', toService: 'ticketing', toLabel: 'BoxedBasketStopped'));
        self::assertTrue($whole->hasEdge(fromService: 'ticketing', fromLabel: 'BoxedBasket', label: 'applies', toService: 'ticketing', toLabel: 'BoxedBasketStopped'));
        self::assertTrue($followed->hasEdge(fromService: 'ticketing', fromLabel: 'BoxedBasket', label: 'applies', toService: 'ticketing', toLabel: 'BoxedBasketStopped'));
    }

    public function test_the_channel_of_a_projection_is_connected_to_its_box_when_channels_are_shown(): void
    {
        $this->configurePulseWithServices('ticketing');
        $client = $this->pulseWebClient();
        $handlers = new class () {
            #[CommandHandler('tickets.hold', endpointId: 'tickets.hold.handler')]
            public function hold(array $payload): void
            {
            }
        };
        $projection = new #[Projection('seat_map'), FromStream('seats'), ProjectionBackfill(asyncChannelName: 'seat_map_backfill')] class () {
            #[EventHandler('seat.held')]
            public function whenSeatHeld(array $event): void
            {
            }
        };
        $this->pulseHavingHeardFrom($client, ['ticketing' => $this->distributedService(service: 'ticketing', handler: $handlers, serviceMap: DistributedServiceMap::initialize(), extensionObjects: [SimpleMessageChannelBuilder::createQueueChannel('seat_map_backfill')], otherHandlers: [$projection])]);

        $diagram = Diagram::fromPage($client->request('GET', '/flow?channels=show'));

        self::assertNotNull($diagram->edgeBetween(fromService: 'ticketing', fromLabel: 'Channel seat_map_backfill', toService: 'ticketing', toLabel: 'seat_map'));
        self::assertSame('seat_map', array_values(array_filter($diagram->nodes, fn (array $node) => $node['kind'] === 'projection'))[0]['box']);
        self::assertSame([], array_values(array_filter($diagram->edges, fn (array $edge) => $edge['label'] === 'projects into')));
    }

    public function test_a_saga_is_a_box_holding_its_handlers(): void
    {
        $this->configurePulseWithServices('ticketing');
        $client = $this->pulseWebClient();
        $this->pulseHavingHeardFrom($client, ['ticketing' => $this->distributedService(service: 'ticketing', handler: new BoxedRefund(), serviceMap: DistributedServiceMap::initialize())]);

        $diagram = Diagram::fromPage($client->request('GET', '/flow'));

        self::assertSame([['kind' => 'saga', 'title' => 'BoxedRefund', 'nodes' => ['refund.start', 'whenPaidBack']]], $this->boxesNamed($diagram, 'BoxedRefund'));
    }

    public function test_the_title_of_a_box_follows_the_whole_class(): void
    {
        $client = $this->ticketing();
        $box = array_values(array_filter(Diagram::fromPage($client->request('GET', '/flow'))->boxes, fn (array $box) => $box['title'] === 'BoxedConcert'))[0];

        $followed = $client->request('GET', (string) $box['href']);

        self::assertResponseIsSuccessful();
        self::assertSame('Following BoxedConcert in ticketing', $followed->filter('[data-focus] h2')->text());
        $diagram = Diagram::fromPage($followed);
        self::assertSame(['concert.cancel', 'concert.schedule', 'sales.closed', 'whenSalesClosed'], $this->sorted(array_column($diagram->nodes, 'name')));
        self::assertTrue(array_values(array_filter($diagram->boxes, fn (array $box) => $box['title'] === 'BoxedConcert'))[0]['focused']);
    }

    public function test_an_address_that_followed_the_aggregate_follows_its_whole_class(): void
    {
        $client = $this->ticketing();

        $followed = $client->request('GET', '/flow?focus=' . urlencode('ticketing:aggregate:' . BoxedConcert::class));

        self::assertResponseIsSuccessful();
        self::assertSame(['concert.cancel', 'concert.schedule', 'sales.closed', 'whenSalesClosed'], $this->sorted(array_column(Diagram::fromPage($followed)->nodes, 'name')));
    }

    /**
     * @return list<array{kind: string, title: string, nodes: list<string>}>
     */
    private function boxesNamed(Diagram $diagram, string $title): array
    {
        return array_values(array_map(
            fn (array $box): array => ['kind' => $box['kind'], 'title' => $box['title'], 'nodes' => $this->sorted(array_column(array_filter($diagram->nodes, fn (array $node) => $node['boxId'] === $box['id']), 'name'))],
            array_filter($diagram->boxes, fn (array $box) => $box['title'] === $title),
        ));
    }

    /**
     * @param list<string> $values
     * @return list<string>
     */
    private function sorted(array $values): array
    {
        sort($values);

        return array_values($values);
    }

    private function ticketing(): KernelBrowser
    {
        $this->configurePulseWithServices('ticketing');
        $client = $this->pulseWebClient();
        $boxOffice = new class () {
            #[CommandHandler('box-office.open', endpointId: 'box-office.open.handler')]
            public function open(array $payload): void
            {
            }

            #[CommandHandler('box-office.close', endpointId: 'box-office.close.handler')]
            public function close(array $payload): void
            {
            }
        };
        $usher = new class () {
            #[CommandHandler('usher.seat', endpointId: 'usher.seat.handler')]
            public function seat(array $payload): void
            {
            }
        };
        $this->pulseHavingHeardFrom($client, ['ticketing' => $this->distributedService(service: 'ticketing', handler: $boxOffice, serviceMap: DistributedServiceMap::initialize(), extensionObjects: [], otherHandlers: [$usher, new BoxedConcert()])]);

        return $client;
    }
}

#[Aggregate]
final class BoxedConcert
{
    #[Identifier]
    public string $concertId = '';

    #[CommandHandler('concert.schedule')]
    public static function schedule(array $payload): self
    {
        return new self();
    }

    #[CommandHandler('concert.cancel')]
    public function cancel(array $payload): void
    {
    }

    #[QueryHandler('concert.seats')]
    public function seats(array $payload): array
    {
        return [];
    }

    #[EventHandler('sales.closed')]
    public function whenSalesClosed(array $event): void
    {
    }
}

#[EventSourcingAggregate]
final class BoxedBasket
{
    use WithAggregateVersioning;

    #[Identifier]
    private string $id = 'basket';

    #[CommandHandler('basket.stop')]
    public static function stop(array $payload): array
    {
        return BoxedBasketEvents::ofStopping();
    }

    #[Apply]
    public function whenStopped(BoxedBasketStopped $event): void
    {
        $this->id = 'basket';
    }
}

final class BoxedBasketStopped
{
}

final class BoxedBasketEvents
{
    public static function ofStopping(): array
    {
        return [new BoxedBasketStopped()];
    }
}

#[Saga]
final class BoxedRefund
{
    #[Identifier]
    public string $refundId = '';

    #[CommandHandler('refund.start')]
    public static function start(array $payload): self
    {
        return new self();
    }

    #[EventHandler('refund.paid_back')]
    public function whenPaidBack(array $event): void
    {
    }
}
