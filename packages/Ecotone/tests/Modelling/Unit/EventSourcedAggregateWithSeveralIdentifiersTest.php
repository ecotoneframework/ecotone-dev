<?php

declare(strict_types=1);

namespace Test\Ecotone\Modelling\Unit;

use Ecotone\Api\Attribute\Apply;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\EventSourcingAggregate;
use Ecotone\Api\Attribute\EventSourcingSaga;
use Ecotone\Api\Attribute\Identifier;
use Ecotone\Api\Attribute\IdentifierMethod;
use Ecotone\Api\Attribute\Repository;
use Ecotone\Api\ErrorCode\ModellingErrorCode;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Modelling\EventSourcedRepository;
use Ecotone\Api\Modelling\EventStream;
use Ecotone\Api\Modelling\WithAggregateVersioning;
use Ecotone\Messaging\Config\ConfigurationException;
use PHPUnit\Framework\TestCase;

/**
 * licence Apache-2.0
 * @internal
 */
final class EventSourcedAggregateWithSeveralIdentifiersTest extends TestCase
{
    public function test_an_event_sourced_aggregate_with_several_identifiers_is_refused_at_bootstrap(): void
    {
        $aggregate = new #[EventSourcingAggregate] class () {
            use WithAggregateVersioning;

            #[Identifier]
            private string $warehouseId;
            #[Identifier]
            private string $productId;

            #[CommandHandler('stock.receive')]
            public static function receive(): array
            {
                return [new StockReceivedForEventSourcedRefusal('w1', 'p1')];
            }

            #[Apply]
            public function whenReceived(StockReceivedForEventSourcedRefusal $event): void
            {
                $this->warehouseId = $event->warehouseId;
                $this->productId = $event->productId;
            }
        };

        $this->assertRefused(class: $aggregate::class, identifiers: 'warehouseId, productId', kind: 'Event-sourced aggregate');
    }

    public function test_an_event_sourced_saga_with_several_identifiers_is_refused_at_bootstrap(): void
    {
        $saga = new #[EventSourcingSaga] class () {
            use WithAggregateVersioning;

            #[Identifier]
            private string $warehouseId;
            #[Identifier]
            private string $productId;

            #[CommandHandler('stock.receive')]
            public static function receive(): array
            {
                return [new StockReceivedForEventSourcedRefusal('w1', 'p1')];
            }

            #[Apply]
            public function whenReceived(StockReceivedForEventSourcedRefusal $event): void
            {
                $this->warehouseId = $event->warehouseId;
                $this->productId = $event->productId;
            }
        };

        $this->assertRefused(class: $saga::class, identifiers: 'warehouseId, productId', kind: 'Event-sourced saga');
    }

    public function test_an_identifier_inherited_from_a_parent_is_counted(): void
    {
        $aggregate = new #[EventSourcingAggregate] class () extends StockOfWarehouseForEventSourcedRefusal {
            use WithAggregateVersioning;

            #[Identifier]
            private string $productId;

            #[CommandHandler('stock.receive')]
            public static function receive(): array
            {
                return [new StockReceivedForEventSourcedRefusal('w1', 'p1')];
            }

            #[Apply]
            public function whenReceived(StockReceivedForEventSourcedRefusal $event): void
            {
                $this->receivedIn($event->warehouseId);
                $this->productId = $event->productId;
            }
        };

        $this->assertRefused(class: $aggregate::class, identifiers: 'productId, warehouseId', kind: 'Event-sourced aggregate');
    }

    public function test_an_identifier_from_a_trait_is_counted(): void
    {
        $aggregate = new #[EventSourcingAggregate] class () {
            use WithAggregateVersioning;
            use IdentifiedByWarehouseForEventSourcedRefusal;

            #[Identifier]
            private string $productId;

            #[CommandHandler('stock.receive')]
            public static function receive(): array
            {
                return [new StockReceivedForEventSourcedRefusal('w1', 'p1')];
            }

            #[Apply]
            public function whenReceived(StockReceivedForEventSourcedRefusal $event): void
            {
                $this->warehouseId = $event->warehouseId;
                $this->productId = $event->productId;
            }
        };

        $this->assertRefused(class: $aggregate::class, identifiers: 'productId, warehouseId', kind: 'Event-sourced aggregate');
    }

    public function test_an_identifier_returned_by_a_method_is_counted(): void
    {
        $aggregate = new #[EventSourcingAggregate] class () {
            use WithAggregateVersioning;

            #[Identifier]
            private string $warehouseId;
            private string $product;

            #[CommandHandler('stock.receive')]
            public static function receive(): array
            {
                return [new StockReceivedForEventSourcedRefusal('w1', 'p1')];
            }

            #[Apply]
            public function whenReceived(StockReceivedForEventSourcedRefusal $event): void
            {
                $this->warehouseId = $event->warehouseId;
                $this->product = $event->productId;
            }

            #[IdentifierMethod('productId')]
            public function productId(): string
            {
                return $this->product;
            }
        };

        $this->assertRefused(class: $aggregate::class, identifiers: 'warehouseId, productId', kind: 'Event-sourced aggregate');
    }

    public function test_an_event_sourced_aggregate_with_several_identifiers_is_refused_with_a_repository_of_the_application(): void
    {
        $aggregate = new #[EventSourcingAggregate] class () {
            use WithAggregateVersioning;

            #[Identifier]
            private string $warehouseId;
            #[Identifier]
            private string $productId;

            #[CommandHandler('stock.receive')]
            public static function receive(): array
            {
                return [new StockReceivedForEventSourcedRefusal('w1', 'p1')];
            }

            #[Apply]
            public function whenReceived(StockReceivedForEventSourcedRefusal $event): void
            {
                $this->warehouseId = $event->warehouseId;
                $this->productId = $event->productId;
            }
        };
        $repository = new #[Repository] class () implements EventSourcedRepository {
            public function canHandle(string $aggregateClassName): bool
            {
                return true;
            }

            public function findBy(string $aggregateClassName, array $identifiers, int $fromVersion = 1): EventStream
            {
                return EventStream::createEmpty();
            }

            public function save(array $identifiers, string $aggregateClassName, array $events, array $metadata, int $versionBeforeHandling): void
            {
            }
        };

        $this->assertRefused(class: $aggregate::class, identifiers: 'warehouseId, productId', kind: 'Event-sourced aggregate', repository: $repository);
    }

    public function test_a_property_and_a_method_naming_one_identifier_are_one_identifier(): void
    {
        $aggregate = new #[EventSourcingAggregate] class () {
            use WithAggregateVersioning;

            #[Identifier]
            private string $warehouseId;

            #[CommandHandler('stock.receive')]
            public static function receive(): array
            {
                return [new StockReceivedForEventSourcedRefusal('w1', 'p1')];
            }

            #[Apply]
            public function whenReceived(StockReceivedForEventSourcedRefusal $event): void
            {
                $this->warehouseId = $event->warehouseId;
            }

            #[IdentifierMethod('warehouseId')]
            public function warehouseId(): string
            {
                return $this->warehouseId;
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting([$aggregate::class], enabledModules: []);

        $ecotone->sendCommandWithRouting('stock.receive');

        self::assertSame('w1', $ecotone->getAggregate($aggregate::class, 'w1')->warehouseId());
    }

    private function assertRefused(string $class, string $identifiers, string $kind, ?object $repository = null): void
    {
        try {
            EcotoneLite::bootstrapFlowTesting(
                [$class, ...($repository === null ? [] : [$repository::class])],
                $repository === null ? [] : [$repository],
                enabledModules: [],
            );
        } catch (ConfigurationException $exception) {
            self::assertSame(ModellingErrorCode::EventSourcedAggregateWithSeveralIdentifiers, $exception->errorCode());
            self::assertStringContainsString("{$kind} {$class} has several identifiers: {$identifiers}.", $exception->getMessage());
            self::assertStringContainsString('Keep one #[Identifier] made of all the values', $exception->getMessage());

            return;
        }

        self::fail('Expected the event-sourced class with several identifiers to be refused');
    }
}

final readonly class StockReceivedForEventSourcedRefusal
{
    public function __construct(public string $warehouseId, public string $productId)
    {
    }
}

abstract class StockOfWarehouseForEventSourcedRefusal
{
    #[Identifier]
    private string $warehouseId;

    protected function receivedIn(string $warehouseId): void
    {
        $this->warehouseId = $warehouseId;
    }
}

trait IdentifiedByWarehouseForEventSourcedRefusal
{
    #[Identifier]
    private string $warehouseId;
}
