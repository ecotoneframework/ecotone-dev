<?php

declare(strict_types=1);

namespace Test\Ecotone\Modelling\Unit;

use Attribute;
use Ecotone\Api\Attribute\After;
use Ecotone\Api\Attribute\Aggregate;
use Ecotone\Api\Attribute\Apply;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\Before;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\EventSourcingAggregate;
use Ecotone\Api\Attribute\Identifier;
use Ecotone\Api\Attribute\InternalHandler;
use Ecotone\Api\Attribute\Presend;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\Attribute\Saga;
use Ecotone\Api\ErrorCode\ModellingErrorCode;
use Ecotone\Api\ExtensionObject\MediaType;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Modelling\WithAggregateVersioning;
use Ecotone\Api\Modelling\WithEvents;
use Exception;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * licence Apache-2.0
 * @internal
 */
final class IdentifierOfTheNextStepTest extends TestCase
{
    public static function aggregates(): iterable
    {
        yield 'state-stored' => ['stateStored'];
        yield 'event-sourced' => ['eventSourced'];
        yield 'saga' => ['saga'];
    }

    public static function aggregatesWithEachMapping(): iterable
    {
        foreach (self::aggregates() as $name => [$aggregate]) {
            yield "{$name}, identifierMapping" => [$aggregate, 'expression'];
            yield "{$name}, identifierMetadataMapping" => [$aggregate, 'header'];
        }
    }

    public static function aggregatesWithEachMappingAndNoValue(): iterable
    {
        foreach (self::aggregatesWithEachMapping() as $name => [$aggregate, $mapping]) {
            yield "{$name}, header missing" => [$aggregate, $mapping, []];
            yield "{$name}, header null" => [$aggregate, $mapping, ['orderId' => null]];
        }
    }

    public static function aggregatesWithEachMappingAndQueue(): iterable
    {
        foreach (self::aggregatesWithEachMapping() as $name => [$aggregate, $mapping]) {
            yield "{$name}, plain queue" => [$aggregate, $mapping, null];
            yield "{$name}, serializing queue" => [$aggregate, $mapping, MediaType::APPLICATION_X_PHP_SERIALIZED];
        }
    }

    public function test_an_unmapped_order_keeps_the_ticket_identifiers_when_the_names_are_declared_in_reverse_order(): void
    {
        $ticket = new #[Aggregate] class () {
            #[Identifier]
            private string $tenant;
            #[Identifier]
            private string $id;

            #[CommandHandler('ticket.open')]
            public static function open(array $command): self
            {
                $ticket = new self();
                $ticket->tenant = $command['tenant'];
                $ticket->id = $command['id'];

                return $ticket;
            }

            #[CommandHandler('ticket.close', outputChannelName: 'order.note')]
            public function close(string $orderId): NoteTenantOrderForNextStep
            {
                return new NoteTenantOrderForNextStep($orderId, $this->tenant);
            }
        };
        $order = new #[Aggregate] class () {
            #[Identifier]
            private string $id;
            #[Identifier]
            private string $tenant;
            private bool $noted = false;

            #[CommandHandler('order.place')]
            public static function place(array $command): self
            {
                $order = new self();
                $order->id = $command['id'];
                $order->tenant = $command['tenant'];

                return $order;
            }

            #[CommandHandler('order.note')]
            public function note(NoteTenantOrderForNextStep $command): void
            {
                $this->noted = true;
            }

            #[QueryHandler('order.noted')]
            public function noted(): bool
            {
                return $this->noted;
            }
        };
        $ticketId = ['tenant' => 't', 'id' => '7'];
        $ecotone = EcotoneLite::bootstrapFlowTesting(classesToResolve: [$ticket::class, $order::class], enabledModules: [])
            ->sendCommandWithRouting('order.place', ['id' => '7', 'tenant' => 't'])
            ->sendCommandWithRouting('order.place', ['id' => '42', 'tenant' => 't'])
            ->sendCommandWithRouting('ticket.open', $ticketId);

        $ecotone->sendCommandWithRouting('ticket.close', '42', metadata: ['aggregate.id' => $ticketId]);

        self::assertTrue($ecotone->sendQueryWithRouting('order.noted', metadata: ['aggregate.id' => ['id' => '7', 'tenant' => 't']]));
        self::assertFalse($ecotone->sendQueryWithRouting('order.noted', metadata: ['aggregate.id' => ['id' => '42', 'tenant' => 't']]));
    }

    #[DataProvider('aggregates')]
    public function test_the_message_identifies_the_next_aggregate_when_the_previous_one_has_more_identifiers(string $aggregate): void
    {
        $ticket = new #[Aggregate] class () {
            #[Identifier]
            private string $id;
            #[Identifier]
            private string $tenant;

            #[CommandHandler('ticket.open')]
            public static function open(array $command): self
            {
                $ticket = new self();
                $ticket->id = $command['id'];
                $ticket->tenant = $command['tenant'];

                return $ticket;
            }

            #[CommandHandler('ticket.close', outputChannelName: 'order.note.fromCommand')]
            public function close(string $orderId): NoteOrderForNextStep
            {
                return new NoteOrderForNextStep($orderId);
            }
        };
        $identifier = ['id' => '7', 'tenant' => 't'];
        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$ticket::class, self::orderClass($aggregate)],
            extensionObjects: [SimpleMessageChannelBuilder::createQueueChannel('async')],
            enabledModules: [],
        )
            ->sendCommandWithRouting('order.place', ['id' => '7'])
            ->sendCommandWithRouting('order.place', ['id' => '42'])
            ->sendCommandWithRouting('ticket.open', $identifier);

        $ecotone->sendCommandWithRouting('ticket.close', '42', metadata: ['aggregate.id' => $identifier]);

        self::assertSame(['by command'], $this->notesOf($ecotone, '42'));
        self::assertSame([], $this->notesOf($ecotone, '7'));
    }

    #[DataProvider('aggregatesWithEachMapping')]
    public function test_the_mapping_names_the_next_aggregate_when_another_one_was_called_before(string $aggregate, string $mapping): void
    {
        $ecotone = $this->bootstrap($aggregate)
            ->sendCommandWithRouting('order.place', ['id' => '7'])
            ->sendCommandWithRouting('order.place', ['id' => '42'])
            ->sendCommandWithRouting('ticket.open', ['id' => '7']);

        $ecotone->sendCommandWithRouting("ticket.close.{$mapping}", 'closed', metadata: ['aggregate.id' => '7', 'orderId' => '42']);

        self::assertSame(['closed'], $this->notesOf($ecotone, '42'));
        self::assertSame([], $this->notesOf($ecotone, '7'));
    }

    #[DataProvider('aggregatesWithEachMapping')]
    public function test_the_mapping_names_the_next_aggregate_when_none_has_the_identifier_of_the_one_called_before(string $aggregate, string $mapping): void
    {
        $ecotone = $this->bootstrap($aggregate)
            ->sendCommandWithRouting('order.place', ['id' => '42'])
            ->sendCommandWithRouting('ticket.open', ['id' => '7']);

        $ecotone->sendCommandWithRouting("ticket.close.{$mapping}", 'closed', metadata: ['aggregate.id' => '7', 'orderId' => '42']);

        self::assertSame(['closed'], $this->notesOf($ecotone, '42'));
    }

    #[DataProvider('aggregatesWithEachMapping')]
    public function test_the_mapping_names_another_instance_of_the_aggregate_called_before(string $aggregate, string $mapping): void
    {
        $ecotone = $this->bootstrap($aggregate)
            ->sendCommandWithRouting('order.place', ['id' => '7'])
            ->sendCommandWithRouting('order.place', ['id' => '42']);

        $ecotone->sendCommandWithRouting("order.pass.{$mapping}", 'passed', metadata: ['aggregate.id' => '7', 'orderId' => '42']);

        self::assertSame(['passed'], $this->notesOf($ecotone, '42'));
        self::assertSame([], $this->notesOf($ecotone, '7'));
    }

    #[DataProvider('aggregatesWithEachMappingAndNoValue')]
    public function test_a_mapping_without_a_value_is_refused_when_another_aggregate_was_called_before(string $aggregate, string $mapping, array $metadata): void
    {
        $ecotone = $this->bootstrap($aggregate)
            ->sendCommandWithRouting('order.place', ['id' => '7'])
            ->sendCommandWithRouting('ticket.open', ['id' => '7']);

        try {
            $ecotone->sendCommandWithRouting("ticket.close.{$mapping}", 'closed', metadata: ['aggregate.id' => '7', ...$metadata]);
            self::fail();
        } catch (Exception $exception) {
            $order = self::orderClass($aggregate);
            $ticket = self::ticketClass();
            [$method, $mappingName] = $mapping === 'expression' ? ['noteByExpression', 'identifierMapping'] : ['noteByHeader', 'identifierMetadataMapping'];
            self::assertSame(ModellingErrorCode::NextStepMappingGivesNoIdentifier->value, $exception->getCode());
            self::assertSame(
                "Handler {$order}::{$method} declares {$mappingName}, and for this message `id` has no value. The step before called aggregate {$ticket}, and its identifier is not taken for {$order}. "
                . "Let {$mappingName} give a value, for example from a header, or remove it from the handler to take the identifier of {$ticket} on purpose.",
                $exception->getMessage(),
            );
        }
        self::assertSame([], $this->notesOf($ecotone, '7'));
    }

    #[DataProvider('aggregatesWithEachMappingAndNoValue')]
    public function test_a_mapping_without_a_value_keeps_the_instance_when_the_same_aggregate_was_called_before(string $aggregate, string $mapping, array $metadata): void
    {
        $ecotone = $this->bootstrap($aggregate)->sendCommandWithRouting('order.place', ['id' => '7']);

        $ecotone->sendCommandWithRouting("order.pass.{$mapping}", 'passed', metadata: ['aggregate.id' => '7', ...$metadata]);

        self::assertSame(['passed'], $this->notesOf($ecotone, '7'));
    }

    #[DataProvider('aggregates')]
    public function test_a_handler_without_a_mapping_takes_the_identifier_of_the_aggregate_called_before(string $aggregate): void
    {
        $ecotone = $this->bootstrap($aggregate)
            ->sendCommandWithRouting('order.place', ['id' => '7'])
            ->sendCommandWithRouting('ticket.open', ['id' => '7']);

        $ecotone->sendCommandWithRouting('ticket.close.plain', 'closed', metadata: ['aggregate.id' => '7', 'orderId' => '42']);

        self::assertSame(['closed'], $this->notesOf($ecotone, '7'));
    }

    #[DataProvider('aggregates')]
    public function test_a_field_of_the_message_alone_does_not_name_the_next_aggregate_when_the_mapping_gives_no_value(string $aggregate): void
    {
        $ecotone = $this->bootstrap($aggregate)
            ->sendCommandWithRouting('order.place', ['id' => '42'])
            ->sendCommandWithRouting('ticket.open', ['id' => '7']);

        try {
            $ecotone->sendCommandWithRouting('ticket.close.command', '42', metadata: ['aggregate.id' => '7']);
            self::fail();
        } catch (Exception $exception) {
            self::assertSame(ModellingErrorCode::NextStepMappingGivesNoIdentifier->value, $exception->getCode());
        }
        self::assertSame([], $this->notesOf($ecotone, '42'));
    }

    #[DataProvider('aggregates')]
    public function test_the_failure_of_a_mapping_is_reported_when_another_aggregate_was_called_before(string $aggregate): void
    {
        $ecotone = $this->bootstrap($aggregate)
            ->sendCommandWithRouting('order.place', ['id' => '7'])
            ->sendCommandWithRouting('ticket.open', ['id' => '7']);

        $this->expectExceptionMessage('the order book is closed');

        $ecotone->sendCommandWithRouting('ticket.close.failing', 'closed', metadata: ['aggregate.id' => '7']);
    }

    #[DataProvider('aggregates')]
    public function test_the_failure_of_a_mapping_is_reported_when_the_same_aggregate_was_called_before(string $aggregate): void
    {
        $ecotone = $this->bootstrap($aggregate)->sendCommandWithRouting('order.place', ['id' => '7']);

        try {
            $ecotone->sendCommandWithRouting('order.pass.failing', 'passed', metadata: ['aggregate.id' => '7']);
            self::fail();
        } catch (RuntimeException $exception) {
            self::assertSame('the order book is closed', $exception->getMessage());
        }
        self::assertSame([], $this->notesOf($ecotone, '7'));
    }

    public static function aggregatesWithAMappingOfAMissingProperty(): iterable
    {
        foreach (self::aggregates() as $name => [$aggregate]) {
            yield "{$name}, text" => [$aggregate, 'property'];
            yield "{$name}, text read as an array" => [$aggregate, 'item'];
            yield "{$name}, command" => [$aggregate, 'commandProperty'];
        }
    }

    #[DataProvider('aggregatesWithAMappingOfAMissingProperty')]
    public function test_a_mapping_of_a_property_the_message_does_not_have_keeps_the_instance_of_the_same_aggregate(string $aggregate, string $mapping): void
    {
        $ecotone = $this->bootstrap($aggregate)->sendCommandWithRouting('order.place', ['id' => '7']);

        $ecotone->sendCommandWithRouting("order.pass.{$mapping}", 'passed', metadata: ['aggregate.id' => '7']);

        self::assertSame(['passed'], $this->notesOf($ecotone, '7'));
    }

    #[DataProvider('aggregatesWithAMappingOfAMissingProperty')]
    public function test_a_mapping_of_a_property_the_message_does_not_have_is_refused_when_another_aggregate_was_called_before(string $aggregate, string $mapping): void
    {
        $ecotone = $this->bootstrap($aggregate)
            ->sendCommandWithRouting('order.place', ['id' => '7'])
            ->sendCommandWithRouting('ticket.open', ['id' => '7']);

        try {
            $ecotone->sendCommandWithRouting("ticket.close.{$mapping}", 'closed', metadata: ['aggregate.id' => '7']);
            self::fail();
        } catch (Exception $exception) {
            self::assertSame(ModellingErrorCode::NextStepMappingGivesNoIdentifier->value, $exception->getCode());
        }
        self::assertSame([], $this->notesOf($ecotone, '7'));
    }

    #[DataProvider('aggregatesWithEachMapping')]
    public function test_an_empty_text_is_a_value_of_the_mapping(string $aggregate, string $mapping): void
    {
        $ecotone = $this->bootstrap($aggregate)->sendCommandWithRouting('order.place', ['id' => '7']);

        try {
            $ecotone->sendCommandWithRouting("order.pass.{$mapping}", 'passed', metadata: ['aggregate.id' => '7', 'orderId' => '']);
            self::fail();
        } catch (Exception $exception) {
            self::assertSame(ModellingErrorCode::AggregateNotFound->value, $exception->getCode());
        }
        self::assertSame([], $this->notesOf($ecotone, '7'));
    }

    #[DataProvider('aggregates')]
    public function test_a_header_given_by_an_after_interceptor_of_the_step_before_reaches_the_mapping(string $aggregate): void
    {
        $ecotone = $this->bootstrap($aggregate)
            ->sendCommandWithRouting('order.place', ['id' => '7'])
            ->sendCommandWithRouting('order.place', ['id' => '42']);

        $ecotone->sendCommandWithRouting('order.pass.after', 'passed', metadata: ['aggregate.id' => '7']);

        self::assertSame(['passed'], $this->notesOf($ecotone, '42'));
        self::assertSame([], $this->notesOf($ecotone, '7'));
    }

    public static function aggregatesWithAnInterceptorOfTheNextHandler(): iterable
    {
        foreach (self::aggregates() as $name => [$aggregate]) {
            yield "{$name}, before" => [$aggregate, 'before'];
            yield "{$name}, presend" => [$aggregate, 'presend'];
        }
    }

    #[DataProvider('aggregatesWithAnInterceptorOfTheNextHandler')]
    public function test_a_header_given_by_an_interceptor_of_the_next_handler_is_too_late_for_its_mapping(string $aggregate, string $interceptor): void
    {
        $ecotone = $this->bootstrap($aggregate)
            ->sendCommandWithRouting('order.place', ['id' => '7'])
            ->sendCommandWithRouting('order.place', ['id' => '42']);

        $ecotone->sendCommandWithRouting("order.pass.{$interceptor}", 'passed', metadata: ['aggregate.id' => '7']);

        self::assertSame(['passed'], $this->notesOf($ecotone, '7'));
        self::assertSame([], $this->notesOf($ecotone, '42'));
    }

    #[DataProvider('aggregates')]
    public function test_the_mapping_is_used_behind_a_service_called_at_once(string $aggregate): void
    {
        $ecotone = $this->bootstrap($aggregate)
            ->sendCommandWithRouting('order.place', ['id' => '7'])
            ->sendCommandWithRouting('order.place', ['id' => '42'])
            ->sendCommandWithRouting('ticket.open', ['id' => '7']);

        $ecotone->sendCommandWithRouting('ticket.close.service', 'closed', metadata: ['aggregate.id' => '7', 'orderId' => '42']);

        self::assertSame(['closed'], $this->notesOf($ecotone, '42'));
        self::assertSame([], $this->notesOf($ecotone, '7'));
    }

    #[DataProvider('aggregatesWithEachMappingAndQueue')]
    public function test_the_carried_identifier_is_taken_behind_an_asynchronous_service(string $aggregate, string $mapping, ?string $mediaType): void
    {
        $ecotone = $this->bootstrap($aggregate, $mediaType)
            ->sendCommandWithRouting('order.place', ['id' => '7'])
            ->sendCommandWithRouting('order.place', ['id' => '42'])
            ->sendCommandWithRouting('ticket.open', ['id' => '7']);

        $ecotone->sendCommandWithRouting("ticket.close.queued.{$mapping}", 'closed', metadata: ['aggregate.id' => '7', 'orderId' => '42']);
        $ecotone->run('async');

        self::assertSame(['closed'], $this->notesOf($ecotone, '7'));
        self::assertSame([], $this->notesOf($ecotone, '42'));
    }

    #[DataProvider('aggregatesWithEachMappingAndQueue')]
    public function test_the_mapping_names_the_aggregate_of_an_asynchronous_next_step(string $aggregate, string $mapping, ?string $mediaType): void
    {
        $ecotone = $this->bootstrap($aggregate, $mediaType)
            ->sendCommandWithRouting('order.place', ['id' => '7'])
            ->sendCommandWithRouting('order.place', ['id' => '42'])
            ->sendCommandWithRouting('ticket.open', ['id' => '7']);

        $ecotone->sendCommandWithRouting("ticket.close.async.{$mapping}", 'closed', metadata: ['aggregate.id' => '7', 'orderId' => '42']);
        $ecotone->run('async');

        self::assertSame(['closed'], $this->notesOf($ecotone, '42'));
        self::assertSame([], $this->notesOf($ecotone, '7'));
    }

    #[DataProvider('aggregates')]
    public function test_the_mapping_names_the_next_aggregate_behind_a_query_of_another_one(string $aggregate): void
    {
        $ecotone = $this->bootstrap($aggregate)
            ->sendCommandWithRouting('order.place', ['id' => '7'])
            ->sendCommandWithRouting('order.place', ['id' => '42'])
            ->sendCommandWithRouting('ticket.open', ['id' => '7']);

        $ecotone->sendQueryWithRouting('ticket.subject', metadata: ['aggregate.id' => '7', 'orderId' => '42']);

        self::assertSame(['subject of 7'], $this->notesOf($ecotone, '42'));
        self::assertSame([], $this->notesOf($ecotone, '7'));
    }

    #[DataProvider('aggregates')]
    public function test_the_mapping_names_the_next_aggregate_behind_a_factory_of_another_one(string $aggregate): void
    {
        $ecotone = $this->bootstrap($aggregate)
            ->sendCommandWithRouting('order.place', ['id' => '7'])
            ->sendCommandWithRouting('order.place', ['id' => '42']);

        $ecotone->sendCommandWithRouting('ticket.openForOrder', ['id' => '7'], metadata: ['orderId' => '42']);

        self::assertSame(['7'], $this->notesOf($ecotone, '42'));
        self::assertSame([], $this->notesOf($ecotone, '7'));
    }

    #[DataProvider('aggregates')]
    public function test_the_mapping_names_the_next_aggregate_of_a_factory_and_an_action_on_one_route(string $aggregate): void
    {
        $ecotone = $this->bootstrap($aggregate)
            ->sendCommandWithRouting('order.place', ['id' => '7'])
            ->sendCommandWithRouting('order.place', ['id' => '42'])
            ->sendCommandWithRouting('ticket.open', ['id' => '7']);

        $ecotone->sendCommandWithRouting('ticket.close.placeOrNote', 'closed', metadata: ['aggregate.id' => '7', 'orderId' => '42']);

        self::assertSame(['closed'], $this->notesOf($ecotone, '42'));
        self::assertSame([], $this->notesOf($ecotone, '7'));
    }

    public static function queriesInFrontOfAFactoryAndAnAction(): iterable
    {
        foreach (self::aggregates() as $name => [$aggregate]) {
            yield "{$name}, query of another aggregate" => [$aggregate, 'ticket.subject.placeOrNote', 'subject of 7'];
            yield "{$name}, query of the same aggregate" => [$aggregate, 'order.subject.placeOrNote', 'subject of 7'];
        }
    }

    #[DataProvider('queriesInFrontOfAFactoryAndAnAction')]
    public function test_the_mapping_names_the_next_aggregate_of_a_factory_and_an_action_on_one_route_behind_a_query(string $aggregate, string $query, string $note): void
    {
        $ecotone = $this->bootstrap($aggregate)
            ->sendCommandWithRouting('order.place', ['id' => '7'])
            ->sendCommandWithRouting('order.place', ['id' => '42'])
            ->sendCommandWithRouting('ticket.open', ['id' => '7']);

        $ecotone->sendQueryWithRouting($query, metadata: ['aggregate.id' => '7', 'orderId' => '42']);

        self::assertSame([$note], $this->notesOf($ecotone, '42'));
        self::assertSame([], $this->notesOf($ecotone, '7'));
    }

    #[DataProvider('aggregates')]
    public function test_a_mapping_without_a_value_is_refused_for_a_factory_and_an_action_on_one_route_behind_a_query_of_another_aggregate(string $aggregate): void
    {
        $ecotone = $this->bootstrap($aggregate)
            ->sendCommandWithRouting('order.place', ['id' => '7'])
            ->sendCommandWithRouting('ticket.open', ['id' => '7']);

        try {
            $ecotone->sendQueryWithRouting('ticket.subject.placeOrNote', metadata: ['aggregate.id' => '7']);
            self::fail();
        } catch (Exception $exception) {
            self::assertSame(ModellingErrorCode::NextStepMappingGivesNoIdentifier->value, $exception->getCode());
        }
        self::assertSame([], $this->notesOf($ecotone, '7'));
    }

    #[DataProvider('aggregatesWithEachMapping')]
    public function test_the_aggregate_id_a_sender_gives_wins_over_the_mapping(string $aggregate, string $mapping): void
    {
        $ecotone = $this->bootstrap($aggregate)
            ->sendCommandWithRouting('order.place', ['id' => '7'])
            ->sendCommandWithRouting('order.place', ['id' => '42']);

        $ecotone->sendCommandWithRouting("order.note.{$mapping}", 'sent', metadata: ['aggregate.id' => '7', 'orderId' => '42']);

        self::assertSame(['sent'], $this->notesOf($ecotone, '7'));
        self::assertSame([], $this->notesOf($ecotone, '42'));
    }

    #[DataProvider('aggregatesWithEachMapping')]
    public function test_carried_identifiers_a_sender_gives_itself_win_over_the_mapping(string $aggregate, string $mapping): void
    {
        $ecotone = $this->bootstrap($aggregate)
            ->sendCommandWithRouting('order.place', ['id' => '7'])
            ->sendCommandWithRouting('order.place', ['id' => '42']);

        $ecotone->sendCommandWithRouting("order.note.{$mapping}", 'sent', metadata: ['ecotone.modelling.aggregate.id' => ['id' => '7'], 'orderId' => '42']);

        self::assertSame(['sent'], $this->notesOf($ecotone, '7'));
        self::assertSame([], $this->notesOf($ecotone, '42'));
    }

    public static function commandsWithoutAnIdentifier(): iterable
    {
        yield 'no identifier' => ['order.note.plain', [], ModellingErrorCode::AggregateIdentifierHeaderMissing];
        yield 'identifier without a value' => ['order.note.plain', ['aggregate.id' => ['id' => null]], ModellingErrorCode::AggregateIdentifierValueMissing];
    }

    #[DataProvider('commandsWithoutAnIdentifier')]
    public function test_a_command_without_an_identifier_is_refused_naming_the_metadata_a_sender_can_set(string $routingKey, array $metadata, ModellingErrorCode $errorCode): void
    {
        try {
            $this->bootstrap('stateStored')->sendCommandWithRouting($routingKey, 'sent', metadata: $metadata);
            self::fail();
        } catch (Exception $exception) {
            self::assertSame($errorCode->value, $exception->getCode());
            self::assertStringEndsWith('Have you forgot to add #[TargetIdentifier] in your Command or `aggregate.id` in metadata?', $exception->getMessage());
        }
    }

    public static function mappingsOfSeveralIdentifiers(): iterable
    {
        yield 'identifierMapping' => ['expression'];
        yield 'identifierMetadataMapping' => ['header'];
    }

    #[DataProvider('mappingsOfSeveralIdentifiers')]
    public function test_the_mapping_names_every_identifier_of_the_next_aggregate(string $mapping): void
    {
        $ecotone = $this->bootstrapSeats();

        $ecotone->sendCommandWithRouting("stand.close.{$mapping}", 'closed', metadata: ['aggregate.id' => ['venue' => 'a', 'number' => '1'], 'toVenue' => 'b', 'toNumber' => '2']);

        self::assertSame(['closed'], $this->notesOfSeat(ecotone: $ecotone, venue: 'b', number: '2'));
        self::assertSame([], $this->notesOfSeat(ecotone: $ecotone, venue: 'a', number: '1'));
    }

    public function test_a_field_of_the_message_completes_the_identifiers_the_mapping_gives(): void
    {
        $ecotone = $this->bootstrapSeats();

        $ecotone->sendCommandWithRouting('stand.close.command', '2', metadata: ['aggregate.id' => ['venue' => 'a', 'number' => '1'], 'toVenue' => 'b']);

        self::assertSame(['by command'], $this->notesOfSeat(ecotone: $ecotone, venue: 'b', number: '2'));
        self::assertSame([], $this->notesOfSeat(ecotone: $ecotone, venue: 'a', number: '1'));
    }

    #[DataProvider('mappingsOfSeveralIdentifiers')]
    public function test_a_payload_field_cannot_replace_a_missing_mapped_identifier_after_another_aggregate(string $mapping): void
    {
        $ecotone = $this->bootstrapSeats();

        try {
            $ecotone->sendCommandWithRouting("stand.close.mapped.{$mapping}", '2', metadata: ['aggregate.id' => ['venue' => 'a', 'number' => '1'], 'toVenue' => 'b']);
            self::fail();
        } catch (Exception $exception) {
            self::assertSame(ModellingErrorCode::NextStepMappingGivesNoIdentifier->value, $exception->getCode());
            self::assertStringContainsString('`number` has no value', $exception->getMessage());
        }

        self::assertSame([], $this->notesOfSeat(ecotone: $ecotone, venue: 'b', number: '2'));
    }

    #[DataProvider('mappingsOfSeveralIdentifiers')]
    public function test_a_missing_mapped_identifier_keeps_the_same_seat_even_if_the_payload_has_that_field(string $mapping): void
    {
        $ecotone = $this->bootstrapSeats();

        $ecotone->sendCommandWithRouting("seat.pass.mapped.{$mapping}", '2', metadata: ['aggregate.id' => ['venue' => 'a', 'number' => '1'], 'toVenue' => 'b']);

        self::assertSame(['by command'], $this->notesOfSeat(ecotone: $ecotone, venue: 'a', number: '1'));
        self::assertSame([], $this->notesOfSeat(ecotone: $ecotone, venue: 'b', number: '2'));
    }

    public static function mappingsGivingNotEveryIdentifier(): iterable
    {
        foreach (['expression' => 'identifierMapping', 'header' => 'identifierMetadataMapping'] as $mapping => $mappingName) {
            yield "{$mappingName}, one missing" => [$mapping, $mappingName, ['toVenue' => 'b'], '`number` has no value'];
            yield "{$mappingName}, all missing" => [$mapping, $mappingName, [], '`venue`, `number` have no value'];
        }
    }

    #[DataProvider('mappingsGivingNotEveryIdentifier')]
    public function test_a_mapping_giving_not_every_identifier_is_refused_naming_the_missing_ones(string $mapping, string $mappingName, array $metadata, string $missing): void
    {
        $ecotone = $this->bootstrapSeats();

        try {
            $ecotone->sendCommandWithRouting("stand.close.{$mapping}", 'closed', metadata: ['aggregate.id' => ['venue' => 'a', 'number' => '1'], ...$metadata]);
            self::fail();
        } catch (Exception $exception) {
            self::assertSame(ModellingErrorCode::NextStepMappingGivesNoIdentifier->value, $exception->getCode());
            self::assertStringContainsString("declares {$mappingName}, and for this message {$missing}.", $exception->getMessage());
        }
        self::assertSame([], $this->notesOfSeat(ecotone: $ecotone, venue: 'a', number: '1'));
    }

    public static function metadataGivingNotEveryIdentifier(): iterable
    {
        foreach (self::mappingsGivingNotEveryIdentifier() as $name => [$mapping, , $metadata]) {
            yield $name => [$mapping, $metadata];
        }
    }

    #[DataProvider('metadataGivingNotEveryIdentifier')]
    public function test_the_whole_carried_identifier_is_taken_when_the_mapping_gives_not_every_one_after_the_same_aggregate(string $mapping, array $metadata): void
    {
        $ecotone = $this->bootstrapSeats();

        $ecotone->sendCommandWithRouting("seat.pass.{$mapping}", 'passed', metadata: ['aggregate.id' => ['venue' => 'a', 'number' => '1'], ...$metadata]);

        self::assertSame(['passed'], $this->notesOfSeat(ecotone: $ecotone, venue: 'a', number: '1'));
    }

    public function test_a_mapping_of_one_header_keeps_the_whole_carried_identifier_after_the_same_aggregate(): void
    {
        $ecotone = $this->bootstrapSeats();

        $ecotone->sendCommandWithRouting('seat.pass.oneHeader', 'passed', metadata: ['aggregate.id' => ['venue' => 'a', 'number' => '1'], 'toVenue' => 'b']);

        self::assertSame(['passed'], $this->notesOfSeat(ecotone: $ecotone, venue: 'a', number: '1'));
    }

    private function notesOf(FlowTestSupport $ecotone, string $orderId): array
    {
        return $ecotone->sendQueryWithRouting('order.notes', metadata: ['aggregate.id' => $orderId]);
    }

    private function notesOfSeat(FlowTestSupport $ecotone, string $venue, string $number): array
    {
        return $ecotone->sendQueryWithRouting('seat.notes', metadata: ['aggregate.id' => ['venue' => $venue, 'number' => $number]]);
    }

    private static function orderClass(string $aggregate): string
    {
        $order = match ($aggregate) {
            'stateStored' => new #[Aggregate] class () {
                use OrderOfNextStep;

                #[CommandHandler('order.place')]
                public static function place(array $command): self
                {
                    $order = new self();
                    $order->id = $command['id'];

                    return $order;
                }

                #[CommandHandler('order.placeOrNote', identifierMapping: ['id' => "headers['orderId']"])]
                public static function placeWhenMissing(string $note): self
                {
                    return self::place(['id' => $note]);
                }

                private function note(string $note): void
                {
                    $this->notes[] = $note;
                }
            },
            'eventSourced' => new #[EventSourcingAggregate(withInternalEventRecorder: true)] class () {
                use OrderOfNextStep;
                use WithAggregateVersioning;
                use WithEvents;

                #[CommandHandler('order.place')]
                public static function place(array $command): self
                {
                    $order = new self();
                    $order->recordThat(new OrderPlacedForNextStep($command['id']));

                    return $order;
                }

                #[CommandHandler('order.placeOrNote', identifierMapping: ['id' => "headers['orderId']"])]
                public static function placeWhenMissing(string $note): self
                {
                    return self::place(['id' => $note]);
                }

                #[Apply]
                public function applyPlaced(OrderPlacedForNextStep $event): void
                {
                    $this->id = $event->id;
                }

                #[Apply]
                public function applyNoted(OrderNotedForNextStep $event): void
                {
                    $this->notes[] = $event->note;
                }

                private function note(string $note): void
                {
                    $this->recordThat(new OrderNotedForNextStep($note));
                }
            },
            'saga' => new #[Saga] class () {
                use OrderOfNextStep;

                #[CommandHandler('order.place')]
                public static function place(array $command): self
                {
                    $order = new self();
                    $order->id = $command['id'];

                    return $order;
                }

                #[CommandHandler('order.placeOrNote', identifierMapping: ['id' => "headers['orderId']"])]
                public static function placeWhenMissing(string $note): self
                {
                    return self::place(['id' => $note]);
                }

                private function note(string $note): void
                {
                    $this->notes[] = $note;
                }
            },
        };

        return $order::class;
    }

    private static function ticketClass(): string
    {
        $ticket = new #[Aggregate] class () {
            #[Identifier]
            private string $id;

            #[CommandHandler('ticket.open')]
            public static function open(array $command): self
            {
                $ticket = new self();
                $ticket->id = $command['id'];

                return $ticket;
            }

            #[CommandHandler('ticket.openForOrder', outputChannelName: 'order.note.expression')]
            public static function openForOrder(array $command): self
            {
                return self::open($command);
            }

            #[CommandHandler('ticket.close.expression', outputChannelName: 'order.note.expression')]
            public function closeToExpression(string $note): string
            {
                return $note;
            }

            #[CommandHandler('ticket.close.header', outputChannelName: 'order.note.header')]
            public function closeToHeader(string $note): string
            {
                return $note;
            }

            #[CommandHandler('ticket.close.plain', outputChannelName: 'order.note.plain')]
            public function closeToPlain(string $note): string
            {
                return $note;
            }

            #[CommandHandler('ticket.close.failing', outputChannelName: 'order.note.failing')]
            public function closeToFailing(string $note): string
            {
                return $note;
            }

            #[CommandHandler('ticket.close.command', outputChannelName: 'order.note.command')]
            public function closeToCommand(string $orderId): NoteOrderForNextStep
            {
                return new NoteOrderForNextStep($orderId);
            }

            #[CommandHandler('ticket.close.service', outputChannelName: 'service.now')]
            public function closeToService(string $note): string
            {
                return $note;
            }

            #[CommandHandler('ticket.close.queued.expression', outputChannelName: 'service.queued.expression')]
            public function closeToQueuedExpression(string $note): string
            {
                return $note;
            }

            #[CommandHandler('ticket.close.queued.header', outputChannelName: 'service.queued.header')]
            public function closeToQueuedHeader(string $note): string
            {
                return $note;
            }

            #[CommandHandler('ticket.close.async.expression', outputChannelName: 'order.note.async.expression')]
            public function closeToAsynchronousExpression(string $note): string
            {
                return $note;
            }

            #[CommandHandler('ticket.close.async.header', outputChannelName: 'order.note.async.header')]
            public function closeToAsynchronousHeader(string $note): string
            {
                return $note;
            }

            #[CommandHandler('ticket.close.placeOrNote', outputChannelName: 'order.placeOrNote')]
            public function closeToPlaceOrNote(string $note): string
            {
                return $note;
            }

            #[CommandHandler('ticket.close.property', outputChannelName: 'order.note.property')]
            public function closeToProperty(string $note): string
            {
                return $note;
            }

            #[CommandHandler('ticket.close.item', outputChannelName: 'order.note.item')]
            public function closeToItem(string $note): string
            {
                return $note;
            }

            #[CommandHandler('ticket.close.commandProperty', outputChannelName: 'order.note.commandProperty')]
            public function closeToCommandProperty(string $note): AddNoteForNextStep
            {
                return new AddNoteForNextStep($note);
            }

            #[QueryHandler('ticket.subject.placeOrNote', outputChannelName: 'order.placeOrNote')]
            public function subjectToPlaceOrNote(): string
            {
                return "subject of {$this->id}";
            }

            #[QueryHandler('ticket.subject', outputChannelName: 'order.note.expression')]
            public function subject(): string
            {
                return "subject of {$this->id}";
            }
        };

        return $ticket::class;
    }

    private function bootstrap(string $aggregate, ?string $mediaType = null): FlowTestSupport
    {
        $services = new class () {
            #[InternalHandler('service.now', outputChannelName: 'order.note.expression')]
            public function now(string $note): string
            {
                return $note;
            }

            #[Asynchronous('async')]
            #[InternalHandler('service.queued.expression', endpointId: 'service.queued.expression.endpoint', outputChannelName: 'order.note.expression')]
            public function queuedToExpression(string $note): string
            {
                return $note;
            }

            #[Asynchronous('async')]
            #[InternalHandler('service.queued.header', endpointId: 'service.queued.header.endpoint', outputChannelName: 'order.note.header')]
            public function queuedToHeader(string $note): string
            {
                return $note;
            }

            #[Presend(pointcut: OrderGivenByPresendOfNextStep::class, changeHeaders: true)]
            public function orderGivenByPresend(): array
            {
                return ['orderId' => '42'];
            }

            #[After(pointcut: OrderGivenByAfterOfStepBefore::class, changeHeaders: true)]
            public function orderGivenByAfter(): array
            {
                return ['orderId' => '42'];
            }

            #[Before(pointcut: OrderGivenByBeforeOfNextStep::class, changeHeaders: true)]
            public function orderGivenByBefore(): array
            {
                return ['orderId' => '42'];
            }

            public function fail(): never
            {
                throw new RuntimeException('the order book is closed');
            }
        };

        return EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [self::orderClass($aggregate), self::ticketClass(), $services::class],
            containerOrAvailableServices: [$services, 'orderBook' => $services],
            extensionObjects: [
                $mediaType === null
                    ? SimpleMessageChannelBuilder::createQueueChannel('async')
                    : SimpleMessageChannelBuilder::createQueueChannel('async', conversionMediaType: MediaType::parseMediaType($mediaType)),
            ],
            enabledModules: [],
        );
    }

    private function bootstrapSeats(): FlowTestSupport
    {
        $seat = new #[Aggregate] class () {
            #[Identifier]
            private string $venue;
            #[Identifier]
            private string $number;
            private array $notes = [];

            #[CommandHandler('seat.add')]
            public static function add(array $command): self
            {
                $seat = new self();
                $seat->venue = $command['venue'];
                $seat->number = $command['number'];

                return $seat;
            }

            #[CommandHandler('seat.note.expression', identifierMapping: ['venue' => "headers['toVenue']", 'number' => "headers['toNumber']"])]
            public function noteByExpression(string $note): void
            {
                $this->notes[] = $note;
            }

            #[CommandHandler('seat.note.header', identifierMetadataMapping: ['venue' => 'toVenue', 'number' => 'toNumber'])]
            public function noteByHeader(string $note): void
            {
                $this->notes[] = $note;
            }

            #[CommandHandler('seat.note.mapped.expression', identifierMapping: ['venue' => "headers['toVenue']", 'number' => "headers['toNumber']"])]
            #[CommandHandler('seat.note.mapped.header', identifierMetadataMapping: ['venue' => 'toVenue', 'number' => 'toNumber'])]
            public function noteWithBothMapped(NoteSeatForNextStep $command): void
            {
                $this->notes[] = 'by command';
            }

            #[CommandHandler('seat.note.command', identifierMapping: ['venue' => "headers['toVenue']"])]
            public function noteByCommand(NoteSeatForNextStep $command): void
            {
                $this->notes[] = 'by command';
            }

            #[CommandHandler('seat.note.oneHeader', identifierMetadataMapping: ['venue' => 'toVenue'])]
            public function noteByOneHeader(string $note): void
            {
                $this->notes[] = $note;
            }

            #[CommandHandler('seat.pass.mapped.header', outputChannelName: 'seat.note.mapped.header')]
            public function forwardHeader(string $number): NoteSeatForNextStep
            {
                return new NoteSeatForNextStep($number);
            }

            #[CommandHandler('seat.pass.mapped.expression', outputChannelName: 'seat.note.mapped.expression')]
            public function forwardExpression(string $number): NoteSeatForNextStep
            {
                return new NoteSeatForNextStep($number);
            }

            #[CommandHandler('seat.pass.expression', outputChannelName: 'seat.note.expression')]
            public function passToExpression(string $note): string
            {
                return $note;
            }

            #[CommandHandler('seat.pass.header', outputChannelName: 'seat.note.header')]
            public function passToHeader(string $note): string
            {
                return $note;
            }

            #[CommandHandler('seat.pass.oneHeader', outputChannelName: 'seat.note.oneHeader')]
            public function passToOneHeader(string $note): string
            {
                return $note;
            }

            #[QueryHandler('seat.notes')]
            public function notes(): array
            {
                return $this->notes;
            }
        };
        $stand = new #[Aggregate] class () {
            #[Identifier]
            private string $venue;
            #[Identifier]
            private string $number;

            #[CommandHandler('stand.add')]
            public static function add(array $command): self
            {
                $stand = new self();
                $stand->venue = $command['venue'];
                $stand->number = $command['number'];

                return $stand;
            }

            #[CommandHandler('stand.close.mapped.header', outputChannelName: 'seat.note.mapped.header')]
            public function forwardHeader(string $number): NoteSeatForNextStep
            {
                return new NoteSeatForNextStep($number);
            }

            #[CommandHandler('stand.close.mapped.expression', outputChannelName: 'seat.note.mapped.expression')]
            public function forwardExpression(string $number): NoteSeatForNextStep
            {
                return new NoteSeatForNextStep($number);
            }

            #[CommandHandler('stand.close.expression', outputChannelName: 'seat.note.expression')]
            public function closeToExpression(string $note): string
            {
                return $note;
            }

            #[CommandHandler('stand.close.header', outputChannelName: 'seat.note.header')]
            public function closeToHeader(string $note): string
            {
                return $note;
            }

            #[CommandHandler('stand.close.command', outputChannelName: 'seat.note.command')]
            public function closeToCommand(string $number): NoteSeatForNextStep
            {
                return new NoteSeatForNextStep($number);
            }
        };

        return EcotoneLite::bootstrapFlowTesting(classesToResolve: [$seat::class, $stand::class], enabledModules: [])
            ->sendCommandWithRouting('seat.add', ['venue' => 'a', 'number' => '1'])
            ->sendCommandWithRouting('seat.add', ['venue' => 'b', 'number' => '2'])
            ->sendCommandWithRouting('stand.add', ['venue' => 'a', 'number' => '1']);
    }
}

final readonly class OrderPlacedForNextStep
{
    public function __construct(public string $id)
    {
    }
}

final readonly class OrderNotedForNextStep
{
    public function __construct(public string $note)
    {
    }
}

final readonly class NoteOrderForNextStep
{
    public function __construct(public string $id)
    {
    }
}

final readonly class AddNoteForNextStep
{
    public function __construct(public string $note)
    {
    }
}

#[Attribute(Attribute::TARGET_METHOD)]
final class OrderGivenByPresendOfNextStep
{
}

#[Attribute(Attribute::TARGET_METHOD)]
final class OrderGivenByAfterOfStepBefore
{
}

#[Attribute(Attribute::TARGET_METHOD)]
final class OrderGivenByBeforeOfNextStep
{
}

final readonly class NoteSeatForNextStep
{
    public function __construct(public string $number)
    {
    }
}

trait OrderOfNextStep
{
    #[Identifier]
    private string $id;
    private array $notes = [];

    #[CommandHandler('order.note.expression', identifierMapping: ['id' => "headers['orderId']"])]
    public function noteByExpression(string $note): void
    {
        $this->note($note);
    }

    #[CommandHandler('order.note.header', identifierMetadataMapping: ['id' => 'orderId'])]
    public function noteByHeader(string $note): void
    {
        $this->note($note);
    }

    #[CommandHandler('order.note.plain')]
    public function notePlain(string $note): void
    {
        $this->note($note);
    }

    #[CommandHandler('order.note.failing', identifierMapping: ['id' => "reference('orderBook').fail()"])]
    public function noteByFailingMapping(string $note): void
    {
        $this->note($note);
    }

    #[CommandHandler('order.note.fromCommand')]
    public function noteFromCommand(NoteOrderForNextStep $command): void
    {
        $this->note('by command');
    }

    #[CommandHandler('order.note.command', identifierMapping: ['id' => "headers['orderId']"])]
    public function noteByCommand(NoteOrderForNextStep $command): void
    {
        $this->note('by command');
    }

    #[Asynchronous('async')]
    #[CommandHandler('order.note.async.expression', endpointId: 'order.note.async.expression.endpoint', identifierMapping: ['id' => "headers['orderId']"])]
    public function noteAsynchronouslyByExpression(string $note): void
    {
        $this->note($note);
    }

    #[Asynchronous('async')]
    #[CommandHandler('order.note.async.header', endpointId: 'order.note.async.header.endpoint', identifierMetadataMapping: ['id' => 'orderId'])]
    public function noteAsynchronouslyByHeader(string $note): void
    {
        $this->note($note);
    }

    #[CommandHandler('order.placeOrNote')]
    public function noteWhenPlaced(string $note): void
    {
        $this->note($note);
    }

    #[CommandHandler('order.pass.expression', outputChannelName: 'order.note.expression')]
    public function passToExpression(string $note): string
    {
        return $note;
    }

    #[CommandHandler('order.pass.header', outputChannelName: 'order.note.header')]
    public function passToHeader(string $note): string
    {
        return $note;
    }

    #[CommandHandler('order.pass.failing', outputChannelName: 'order.note.failing')]
    public function passToFailing(string $note): string
    {
        return $note;
    }

    #[CommandHandler('order.note.property', identifierMapping: ['id' => 'payload.orderId'])]
    public function noteByProperty(string $note): void
    {
        $this->note($note);
    }

    #[CommandHandler('order.pass.property', outputChannelName: 'order.note.property')]
    public function passToProperty(string $note): string
    {
        return $note;
    }

    #[CommandHandler('order.note.item', identifierMapping: ['id' => "payload['orderId']"])]
    public function noteByItem(string $note): void
    {
        $this->note($note);
    }

    #[CommandHandler('order.pass.item', outputChannelName: 'order.note.item')]
    public function passToItem(string $note): string
    {
        return $note;
    }

    #[OrderGivenByPresendOfNextStep]
    #[CommandHandler('order.note.presend', identifierMapping: ['id' => "headers['orderId']"])]
    public function noteByPresend(string $note): void
    {
        $this->note($note);
    }

    #[CommandHandler('order.pass.presend', outputChannelName: 'order.note.presend')]
    public function passToPresend(string $note): string
    {
        return $note;
    }

    #[OrderGivenByBeforeOfNextStep]
    #[CommandHandler('order.note.before', identifierMapping: ['id' => "headers['orderId']"])]
    public function noteByBefore(string $note): void
    {
        $this->note($note);
    }

    #[CommandHandler('order.pass.before', outputChannelName: 'order.note.before')]
    public function passToBefore(string $note): string
    {
        return $note;
    }

    #[CommandHandler('order.note.commandProperty', identifierMapping: ['id' => 'payload.orderId'])]
    public function noteByCommandProperty(AddNoteForNextStep $command): void
    {
        $this->note($command->note);
    }

    #[CommandHandler('order.pass.commandProperty', outputChannelName: 'order.note.commandProperty')]
    public function passToCommandProperty(string $note): AddNoteForNextStep
    {
        return new AddNoteForNextStep($note);
    }

    #[OrderGivenByAfterOfStepBefore]
    #[CommandHandler('order.pass.after', outputChannelName: 'order.note.expression')]
    public function passToExpressionWithInterceptedResult(string $note): string
    {
        return $note;
    }

    #[QueryHandler('order.subject.placeOrNote', outputChannelName: 'order.placeOrNote')]
    public function subjectToPlaceOrNote(): string
    {
        return "subject of {$this->id}";
    }

    #[QueryHandler('order.notes')]
    public function notes(): array
    {
        return $this->notes;
    }
}

final readonly class NoteTenantOrderForNextStep
{
    public function __construct(public string $id, public string $tenant)
    {
    }
}
