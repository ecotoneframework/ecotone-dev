<?php

declare(strict_types=1);

namespace Test\Ecotone\Dbal\Integration\Recoverability;

use Ecotone\Api\Attribute\Aggregate;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\Header;
use Ecotone\Api\Attribute\Identifier;
use Ecotone\Api\Attribute\NamedEvent;
use Ecotone\Api\Attribute\PartitionDeadLetter;
use Ecotone\Api\Attribute\Reference;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\Dbal\ExtensionObject\DbalBackedMessageChannelBuilder;
use Ecotone\Api\Dbal\ExtensionObject\DbalConfiguration;
use Ecotone\Api\Dbal\Gateway\DeadLetterGateway;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Messaging\ErrorContext;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Api\Modelling\WithEvents;
use Ecotone\Test\LicenceTesting;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Test\Ecotone\Dbal\DbalMessagingTestCase;

/**
 * licence Apache-2.0
 * @internal
 */
final class PartitionOfAggregateWithSeveralIdentifiersTest extends DbalMessagingTestCase
{
    private const BOTH_IDENTIFIERS = '{"venue":"hall/Łódź","number":"7"}';
    private const BOTH_IDENTIFIERS_AS_WRITTEN_BEFORE = '{"venue":"hall\/\u0141\u00f3d\u017a","number":7}';

    public static function channels(): iterable
    {
        yield 'channel in memory' => [false];
        yield 'dbal channel' => [true];
    }

    public static function channelsWithAndWithoutAJsonConverter(): iterable
    {
        foreach (self::channels() as $channel => [$dbalChannel]) {
            yield $channel => [$dbalChannel, false];
            yield "{$channel}, headers converted to JSON" => [$dbalChannel, true];
        }
    }

    #[DataProvider('channelsWithAndWithoutAJsonConverter')]
    public function test_the_aggregate_id_header_of_a_recorded_event_is_a_json_object_of_every_identifier(bool $dbalChannel, bool $jsonConverter): void
    {
        $listener = $this->seatListener();
        $ecotone = $this->bootstrap(listener: $listener, dbalChannel: $dbalChannel, jsonConverter: $jsonConverter);

        $ecotone->sendCommandWithRouting('seat.add', metadata: ['number' => 7, 'venue' => 'hall/Łódź']);
        self::assertSame([self::BOTH_IDENTIFIERS], $listener->aggregateIdsInTheSameProcess);

        $this->consume($ecotone);
        self::assertSame([self::BOTH_IDENTIFIERS], $listener->aggregateIdsAfterTheChannel);
    }

    #[DataProvider('channelsWithAndWithoutAJsonConverter')]
    public function test_the_partition_key_of_an_event_is_the_aggregate_type_and_every_identifier(bool $dbalChannel, bool $jsonConverter): void
    {
        $ecotone = $this->bootstrap(listener: $this->seatListener(isBroken: true), dbalChannel: $dbalChannel, jsonConverter: $jsonConverter);

        $ecotone->sendCommandWithRouting('seat.add', metadata: ['number' => 7, 'venue' => 'hall/Łódź']);
        $this->consume($ecotone);

        self::assertSame([PartitionedSeat::class . ':' . self::BOTH_IDENTIFIERS], $this->heldPartitionKeys($ecotone));
    }

    #[DataProvider('channels')]
    public function test_an_event_that_waited_in_a_channel_with_the_earlier_form_of_its_aggregate_id_keeps_its_partition_key(bool $dbalChannel): void
    {
        $listener = $this->seatListener(isBroken: true);
        $ecotone = $this->bootstrap($listener, $dbalChannel);

        $ecotone->publishEventWithRouting('seat.added', new SeatAddedForPartitionTest('front'), metadata: [
            MessageHeaders::EVENT_AGGREGATE_TYPE => PartitionedSeat::class,
            MessageHeaders::EVENT_AGGREGATE_ID => self::BOTH_IDENTIFIERS_AS_WRITTEN_BEFORE,
        ]);
        $this->consume($ecotone);

        self::assertSame([self::BOTH_IDENTIFIERS_AS_WRITTEN_BEFORE], array_unique($listener->aggregateIdsAfterTheChannel));
        self::assertSame([PartitionedSeat::class . ':' . self::BOTH_IDENTIFIERS_AS_WRITTEN_BEFORE], $this->heldPartitionKeys($ecotone));
    }

    #[DataProvider('channels')]
    public function test_commands_for_two_aggregates_whose_identifiers_are_equal_when_joined_do_not_hold_each_other_back(bool $dbalChannel): void
    {
        $ecotone = $this->bootstrap($this->seatListener(), $dbalChannel);
        $ecotone->sendCommandWithRouting('seat.add', metadata: ['venue' => 'a,b', 'number' => 'c']);
        $ecotone->sendCommandWithRouting('seat.add', metadata: ['venue' => 'a', 'number' => 'b,c']);

        $ecotone->sendCommandWithRouting('seat.reserve', 'broken', metadata: ['aggregate.id' => ['venue' => 'a,b', 'number' => 'c']]);
        $ecotone->sendCommandWithRouting('seat.reserve', 'Anna', metadata: ['aggregate.id' => ['venue' => 'a', 'number' => 'b,c']]);
        $this->consume($ecotone);

        self::assertSame([PartitionedSeat::class . ':{"venue":"a,b","number":"c"}'], $this->heldPartitionKeys($ecotone));
        self::assertSame('Anna', $ecotone->getAggregate(PartitionedSeat::class, ['venue' => 'a', 'number' => 'b,c'])->reservedFor);
    }

    #[DataProvider('channels')]
    public function test_a_command_naming_the_identifiers_in_another_order_is_held_behind_the_failed_one_of_its_aggregate(bool $dbalChannel): void
    {
        $ecotone = $this->bootstrap($this->seatListener(), $dbalChannel);
        $ecotone->sendCommandWithRouting('seat.add', metadata: ['venue' => 'hall/Łódź', 'number' => 7]);

        $ecotone->sendCommandWithRouting('seat.reserve', 'broken', metadata: ['aggregate.id' => ['venue' => 'hall/Łódź', 'number' => 7]]);
        $ecotone->sendCommandWithRouting('seat.reserve', 'Anna', metadata: ['aggregate.id' => ['number' => 7, 'venue' => 'hall/Łódź']]);
        $this->consume($ecotone);

        $partitionKey = PartitionedSeat::class . ':' . self::BOTH_IDENTIFIERS;
        self::assertSame([$partitionKey, $partitionKey], $this->heldPartitionKeys($ecotone));
        self::assertNull($ecotone->getAggregate(PartitionedSeat::class, ['venue' => 'hall/Łódź', 'number' => 7])->reservedFor);
    }

    #[DataProvider('channels')]
    public function test_a_command_without_one_of_the_identifiers_fails_naming_it_and_its_partition_key_shows_null_for_it(bool $dbalChannel): void
    {
        $ecotone = $this->bootstrap($this->seatListener(), $dbalChannel);

        $ecotone->sendCommandWithRouting('seat.reserve', 'Anna', metadata: ['id' => 'm-1', 'aggregate.id' => ['venue' => 'hall']]);
        $this->consume($ecotone);

        self::assertSame([PartitionedSeat::class . ':{"venue":"hall","number":null}'], $this->heldPartitionKeys($ecotone));
        self::assertStringContainsString(
            'has several identifiers (venue, number), and number has no value',
            $ecotone->getGateway(DeadLetterGateway::class)->show('m-1')->getHeaders()->get(ErrorContext::EXCEPTION_MESSAGE),
        );
    }

    public static function emptyAggregateIds(): iterable
    {
        foreach (self::channels() as $channel => [$dbalChannel]) {
            yield "{$channel}, empty array" => [$dbalChannel, []];
            yield "{$channel}, empty JSON object" => [$dbalChannel, '{}'];
        }
    }

    #[DataProvider('emptyAggregateIds')]
    public function test_a_command_with_an_empty_aggregate_id_fails_naming_every_identifier_and_belongs_to_no_partition(bool $dbalChannel, array|string $aggregateId): void
    {
        $ecotone = $this->bootstrap($this->seatListener(), $dbalChannel);

        $ecotone->sendCommandWithRouting('seat.reserve', 'Anna', metadata: ['id' => 'm-1', 'aggregate.id' => $aggregateId]);
        $this->consume($ecotone);

        self::assertSame([null], $this->heldPartitionKeys($ecotone));
        self::assertStringContainsString(
            'has several identifiers (venue, number), and venue, number have no value',
            $ecotone->getGateway(DeadLetterGateway::class)->show('m-1')->getHeaders()->get(ErrorContext::EXCEPTION_MESSAGE),
        );
    }

    #[DataProvider('channels')]
    public function test_replaying_the_failed_command_releases_the_ones_held_behind_it_in_order(bool $dbalChannel): void
    {
        $listener = $this->seatListener();
        $ecotone = $this->bootstrap($listener, $dbalChannel);
        $ecotone->sendCommandWithRouting('seat.add', metadata: ['venue' => 'hall/Łódź', 'number' => 7]);
        $ecotone->sendCommandWithRouting('seat.reserve', 'broken once', metadata: ['id' => 'm-1', 'aggregate.id' => ['venue' => 'hall/Łódź', 'number' => 7]]);
        $ecotone->sendCommandWithRouting('seat.reserve', 'Anna', metadata: ['aggregate.id' => ['number' => 7, 'venue' => 'hall/Łódź']]);
        $ecotone->sendCommandWithRouting('seat.reserve', 'Bob', metadata: ['aggregate.id' => ['venue' => 'hall/Łódź', 'number' => 7]]);
        $this->consume($ecotone);
        self::assertCount(3, $this->heldPartitionKeys($ecotone));

        $listener->isRepaired = true;
        $ecotone->getGateway(DeadLetterGateway::class)->replay('m-1');
        $this->consume($ecotone);

        self::assertSame([], $this->heldPartitionKeys($ecotone));
        self::assertSame(['broken once', 'Anna', 'Bob'], $ecotone->getAggregate(PartitionedSeat::class, ['venue' => 'hall/Łódź', 'number' => 7])->guests);
    }

    #[DataProvider('channels')]
    public function test_the_partition_key_of_a_command_and_an_event_of_an_aggregate_with_one_identifier_is_its_plain_value(bool $dbalChannel): void
    {
        $ecotone = $this->bootstrap($this->seatListener(isBroken: true), $dbalChannel);
        $ecotone->sendCommandWithRouting('hall.open', metadata: ['hallId' => 'hall/Łódź']);

        $ecotone->sendCommandWithRouting('hall.close', metadata: ['aggregate.id' => 'hall/Łódź']);
        $this->consume($ecotone);

        $partitionKey = PartitionedHall::class . ':hall/Łódź';
        self::assertSame([$partitionKey, $partitionKey], $this->heldPartitionKeys($ecotone));
    }

    /**
     * @return array<?string>
     */
    private function heldPartitionKeys(FlowTestSupport $ecotone): array
    {
        return array_map(
            static fn (ErrorContext $errorContext): ?string => $errorContext->partitionKey,
            $ecotone->getGateway(DeadLetterGateway::class)->list(100, 0),
        );
    }

    private function seatListener(bool $isBroken = false): object
    {
        return new class ($isBroken) {
            public array $aggregateIdsInTheSameProcess = [];
            public array $aggregateIdsAfterTheChannel = [];
            public bool $isRepaired = false;

            public function __construct(private bool $isBroken = false)
            {
            }

            #[EventHandler('seat.added', endpointId: 'seat.listener.sameProcess')]
            public function inTheSameProcess(#[Header(MessageHeaders::EVENT_AGGREGATE_ID)] mixed $aggregateId): void
            {
                $this->aggregateIdsInTheSameProcess[] = $aggregateId;
            }

            #[PartitionDeadLetter]
            #[Asynchronous('seats')]
            #[EventHandler('seat.added', endpointId: 'seat.listener.afterTheChannel')]
            public function afterTheChannel(#[Header(MessageHeaders::EVENT_AGGREGATE_ID)] mixed $aggregateId): void
            {
                $this->aggregateIdsAfterTheChannel[] = $aggregateId;
                if ($this->isBroken) {
                    throw new RuntimeException('cannot handle the added seat');
                }
            }
        };
    }

    private function consume(FlowTestSupport $ecotone): void
    {
        $ecotone->run('seats', ExecutionPollingMetadata::createWithFinishWhenNoMessages(stopOnError: false));
    }

    private function bootstrap(object $listener, bool $dbalChannel, bool $jsonConverter = false): FlowTestSupport
    {
        return $this->bootstrapFlowTesting(
            classesToResolve: [PartitionedSeat::class, PartitionedHall::class, $listener::class, SeatAddedForPartitionTest::class],
            containerOrAvailableServices: [$listener, 'seatListener' => $listener, DbalConnectionFactory::class => $this->getConnectionFactory()],
            extensionObjects: [
                ServiceConfiguration::createWithDefaults()->withDefaultErrorChannel('dbal_dead_letter'),
                DbalConfiguration::createWithDefaults()->withDeadLetter(true),
                $dbalChannel ? DbalBackedMessageChannelBuilder::create('seats') : SimpleMessageChannelBuilder::createQueueChannel('seats'),
            ],
            enabledModules: [ModulePackageList::DBAL_PACKAGE, ...($jsonConverter ? [ModulePackageList::JMS_CONVERTER_PACKAGE] : [])],
            licenceKey: LicenceTesting::VALID_LICENCE,
        )->setupDatabaseTables();
    }
}

#[NamedEvent('seat.added')]
final class SeatAddedForPartitionTest
{
    public function __construct(public readonly string $row)
    {
    }
}

#[Aggregate]
final class PartitionedSeat
{
    use WithEvents;

    public ?string $reservedFor = null;
    public array $guests = [];

    private function __construct(
        #[Identifier] public string $venue,
        #[Identifier] public string|int $number,
    ) {
        $this->recordThat(new SeatAddedForPartitionTest('front'));
    }

    #[CommandHandler('seat.add')]
    public static function add(#[Header('venue')] string $venue, #[Header('number')] string|int $number): self
    {
        return new self($venue, $number);
    }

    #[PartitionDeadLetter]
    #[Asynchronous('seats')]
    #[CommandHandler('seat.reserve', endpointId: 'seat.reserve.endpoint')]
    public function reserve(string $guest, #[Reference('seatListener')] object $listener): void
    {
        if ($guest === 'broken' || ($guest === 'broken once' && ! $listener->isRepaired)) {
            throw new RuntimeException('cannot reserve the seat');
        }

        $this->reservedFor = $guest;
        $this->guests[] = $guest;
    }
}

#[Aggregate]
final class PartitionedHall
{
    use WithEvents;

    private function __construct(#[Identifier] public string $hallId)
    {
        $this->recordThat(new SeatAddedForPartitionTest('front'));
    }

    #[CommandHandler('hall.open')]
    public static function open(#[Header('hallId')] string $hallId): self
    {
        return new self($hallId);
    }

    #[PartitionDeadLetter]
    #[Asynchronous('seats')]
    #[CommandHandler('hall.close', endpointId: 'hall.close.endpoint')]
    public function close(): void
    {
        throw new RuntimeException('cannot close the hall');
    }
}
