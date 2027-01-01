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
        yield 'slash, letters outside ASCII, an integer' => ['hall/Łódź', 7, '{"venue":"hall/Łódź","number":"7"}'];
        yield 'quote and line separators' => ["say \"hi\"\u{2028}\u{2029}", 'b', "{\"venue\":\"say \\\"hi\\\"\u{2028}\u{2029}\",\"number\":\"b\"}"];
        yield 'an identifier without a value' => ['B', null, '{"venue":"B","number":null}'];
    }

    #[DataProvider('identifiers')]
    public function test_the_aggregate_id_header_of_an_event_is_a_json_object_of_every_identifier_in_declared_order(string $venue, string|int|null $number, string $aggregateId): void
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
        $ecotone = EcotoneLite::bootstrapFlowTesting(
            [$seat::class, $announcements::class, $repositoryOfTheApplication::class],
            [$announcements, $repositoryOfTheApplication],
            enabledModules: [],
        );

        $ecotone->sendCommandWithRouting('seat.announce', ['number' => $number, 'venue' => $venue]);

        self::assertSame([$aggregateId], $ecotone->sendQueryWithRouting('announcements.aggregateIds'));
    }
}

#[NamedEvent('seat.announced')]
final class SeatAnnouncedForEventHeaderTest
{
}
