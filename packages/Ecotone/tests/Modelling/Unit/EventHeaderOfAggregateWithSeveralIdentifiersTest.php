<?php

declare(strict_types=1);

namespace Test\Ecotone\Modelling\Unit;

use Ecotone\Api\Attribute\Aggregate;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\Header;
use Ecotone\Api\Attribute\Identifier;
use Ecotone\Api\Attribute\IdentifierMethod;
use Ecotone\Api\Attribute\NamedEvent;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\Attribute\Repository;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Api\Modelling\StateStoredRepository;
use Ecotone\Api\Modelling\WithEvents;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * licence Apache-2.0
 * @internal
 */
final class EventHeaderOfAggregateWithSeveralIdentifiersTest extends TestCase
{
    public static function identifiers(): iterable
    {
        yield 'slash, letters outside ASCII, an integer' => ['hall/Łódź', 7, '{"number":"7","venue":"hall/Łódź"}'];
        yield 'quote and line separators' => ["say \"hi\"\u{2028}\u{2029}", 'b', "{\"number\":\"b\",\"venue\":\"say \\\"hi\\\"\u{2028}\u{2029}\"}"];
        yield 'an identifier without a value' => ['B', null, '{"number":null,"venue":"B"}'];
    }

    #[DataProvider('identifiers')]
    public function test_the_aggregate_id_header_of_an_event_is_a_json_object_of_every_identifier(string $venue, string|int|null $number, string $aggregateId): void
    {
        $seat = new #[Aggregate] class () {
            use WithEvents;

            #[Identifier]
            private string $venue;
            private string|int|null $seatNumber;

            #[CommandHandler('seat.announce')]
            public static function announce(array $command): self
            {
                $seat = new self();
                $seat->venue = $command['venue'];
                $seat->seatNumber = $command['number'];
                $seat->recordThat(new SeatAnnouncedForEventHeaderTest());

                return $seat;
            }

            #[IdentifierMethod('number')]
            public function number(): string|int|null
            {
                return $this->seatNumber;
            }
        };
        $ecotone = $this->bootstrap($seat);

        $ecotone->sendCommandWithRouting('seat.announce', ['number' => $number, 'venue' => $venue]);

        self::assertSame([$aggregateId], $ecotone->sendQueryWithRouting('announcements.aggregateIds'));
    }

    public static function aggregatesDeclaringTheirIdentifiersInAnyOrder(): iterable
    {
        yield 'row, number' => [new #[Aggregate] class () {
            use AnnouncedForEventHeaderTest;

            public function __construct(#[Identifier] public string $row = '', #[Identifier] public string|int $number = '')
            {
            }
        }, ['row' => 'B', 'number' => 7], '{"number":"7","row":"B"}'];
        yield 'number, row' => [new #[Aggregate] class () {
            use AnnouncedForEventHeaderTest;

            public function __construct(#[Identifier] public string|int $number = '', #[Identifier] public string $row = '')
            {
            }
        }, ['row' => 'B', 'number' => 7], '{"number":"7","row":"B"}'];
        yield 'idB, ida' => [new #[Aggregate] class () {
            use AnnouncedForEventHeaderTest;

            public function __construct(#[Identifier] public string $idB = '', #[Identifier] public string $ida = '')
            {
            }
        }, ['idB' => '1', 'ida' => '2'], '{"ida":"2","idB":"1"}'];
        yield 'id_b, ida' => [new #[Aggregate] class () {
            use AnnouncedForEventHeaderTest;

            public function __construct(#[Identifier] public string $id_b = '', #[Identifier] public string $ida = '')
            {
            }
        }, ['id_b' => '1', 'ida' => '2'], '{"ida":"2","id_b":"1"}'];
        yield 'orders, orderId' => [new #[Aggregate] class () {
            use AnnouncedForEventHeaderTest;

            public function __construct(#[Identifier] public string $orders = '', #[Identifier] public string $orderId = '')
            {
            }
        }, ['orders' => '1', 'orderId' => '2'], '{"orderId":"2","orders":"1"}'];
        yield 'orders, order_id' => [new #[Aggregate] class () {
            use AnnouncedForEventHeaderTest;

            public function __construct(#[Identifier] public string $orders = '', #[Identifier] public string $order_id = '')
            {
            }
        }, ['orders' => '1', 'order_id' => '2'], '{"order_id":"2","orders":"1"}'];
        yield 'orderId, order' => [new #[Aggregate] class () {
            use AnnouncedForEventHeaderTest;

            public function __construct(#[Identifier] public string $orderId = '', #[Identifier] public string $order = '')
            {
            }
        }, ['orderId' => '1', 'order' => '2'], '{"order":"2","orderId":"1"}'];
        yield 'order2, order10, order1' => [new #[Aggregate] class () {
            use AnnouncedForEventHeaderTest;

            public function __construct(#[Identifier] public string $order2 = '', #[Identifier] public string $order10 = '', #[Identifier] public string $order1 = '')
            {
            }
        }, ['order2' => '1', 'order10' => '2', 'order1' => '3'], '{"order1":"3","order10":"2","order2":"1"}'];
        yield 'order_id, orderId' => [new #[Aggregate] class () {
            use AnnouncedForEventHeaderTest;

            public function __construct(#[Identifier] public string $order_id = '', #[Identifier] public string $orderId = '')
            {
            }
        }, ['order_id' => '1', 'orderId' => '2'], '{"orderId":"2","order_id":"1"}'];
    }

    #[DataProvider('aggregatesDeclaringTheirIdentifiersInAnyOrder')]
    public function test_the_aggregate_id_header_has_the_identifiers_in_alphabetical_order_of_their_names(object $aggregate, array $identifiers, string $aggregateId): void
    {
        $ecotone = $this->bootstrap($aggregate);

        $ecotone->sendCommandWithRouting('aggregate.announce', $identifiers);

        self::assertSame([$aggregateId], $ecotone->sendQueryWithRouting('announcements.aggregateIds'));
    }

    private function bootstrap(object $aggregate): FlowTestSupport
    {
        $repositoryOfTheApplication = new #[Repository] class () implements StateStoredRepository {
            public function canHandle(string $aggregateClassName): bool
            {
                return true;
            }

            public function findBy(string $aggregateClassName, array $identifiers): ?object
            {
                return null;
            }

            public function save(array $identifiers, object $aggregate, array $metadata, ?int $versionBeforeHandling): void
            {
            }
        };
        $announcements = new class () {
            private array $aggregateIds = [];

            #[EventHandler]
            public function whenAdded(SeatAnnouncedForEventHeaderTest $event, #[Header(MessageHeaders::EVENT_AGGREGATE_ID)] mixed $aggregateId): void
            {
                $this->aggregateIds[] = $aggregateId;
            }

            #[QueryHandler('announcements.aggregateIds')]
            public function aggregateIds(): array
            {
                return $this->aggregateIds;
            }
        };

        return EcotoneLite::bootstrapFlowTesting(
            [$aggregate::class, $announcements::class, $repositoryOfTheApplication::class],
            [$announcements, $repositoryOfTheApplication],
            enabledModules: [],
        );
    }
}

#[NamedEvent('seat.announced')]
final class SeatAnnouncedForEventHeaderTest
{
}

trait AnnouncedForEventHeaderTest
{
    use WithEvents;

    #[CommandHandler('aggregate.announce')]
    public static function announce(array $identifiers): self
    {
        $aggregate = new self(...$identifiers);
        $aggregate->recordThat(new SeatAnnouncedForEventHeaderTest());

        return $aggregate;
    }
}
