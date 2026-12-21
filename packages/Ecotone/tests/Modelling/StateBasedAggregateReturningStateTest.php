<?php

declare(strict_types=1);

namespace Test\Ecotone\Modelling;

use Ecotone\Api\Attribute\After;
use Ecotone\Api\Attribute\Aggregate;
use Ecotone\Api\Attribute\AggregateEvents;
use Ecotone\Api\Attribute\Around;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\Before;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\EventSourcingAggregate;
use Ecotone\Api\Attribute\Identifier;
use Ecotone\Api\Attribute\IdentifierMethod;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\Attribute\Repository;
use Ecotone\Api\Attribute\Saga;
use Ecotone\Api\Attribute\Splitter;
use Ecotone\Api\Attribute\TargetVersion;
use Ecotone\Api\Attribute\Version;
use Ecotone\Api\Gateway\CommandBus;
use Ecotone\Api\Interceptor\MethodInvocation;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Messaging\ConcurrencyException;
use Ecotone\Api\Modelling\WithEvents;
use Ecotone\Api\Modelling\WithImmutableEvents;
use Ecotone\Messaging\Config\ConfigurationException;
use Ecotone\Messaging\Support\InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhp;
use PHPUnit\Framework\TestCase;

/**
 * licence Apache-2.0
 *
 * @internal
 */
final class StateBasedAggregateReturningStateTest extends TestCase
{
    public function test_the_state_an_action_returns_is_the_state_the_next_command_continues_from(): void
    {
        $ecotone = $this->bootstrap(CounterForReturnedState::class);

        $ecotone->sendCommandWithRouting('counter.open', 'c-1');
        $ecotone->sendCommandWithRouting('counter.increase', metadata: ['aggregate.id' => 'c-1']);
        $ecotone->sendCommandWithRouting('counter.increase', metadata: ['aggregate.id' => 'c-1']);

        $this->assertSame(2, $ecotone->sendQueryWithRouting('counter.value', metadata: ['aggregate.id' => 'c-1']));
    }

    public function test_returning_this_keeps_the_state(): void
    {
        $ecotone = $this->bootstrap(CounterForReturnedState::class);
        $ecotone->sendCommandWithRouting('counter.open', 'c-1');
        $ecotone->sendCommandWithRouting('counter.increase', metadata: ['aggregate.id' => 'c-1']);

        $ecotone->sendCommandWithRouting('counter.keep', metadata: ['aggregate.id' => 'c-1']);
        $ecotone->sendCommandWithRouting('counter.keep', metadata: ['aggregate.id' => 'c-1']);

        $this->assertSame(1, $ecotone->sendQueryWithRouting('counter.value', metadata: ['aggregate.id' => 'c-1']));
    }

    public function test_the_returned_state_is_not_the_reply_of_the_command(): void
    {
        $ecotone = $this->bootstrap(CounterForReturnedState::class);
        $ecotone->sendCommandWithRouting('counter.open', 'c-1');

        $this->assertNull($ecotone->getGateway(CommandBus::class)->sendWithRouting('counter.increase', metadata: ['aggregate.id' => 'c-1']));
    }

    public function test_the_version_moves_with_every_save_without_the_aggregate_passing_it(): void
    {
        $ecotone = $this->bootstrap(OrderForReturnedState::class);

        $ecotone->sendCommand(new PlaceOrderForReturnedState('o-1'));
        $this->assertSame(1, $ecotone->getAggregate(OrderForReturnedState::class, 'o-1')->version);

        $ecotone->sendCommand(new ShipOrderForReturnedState('o-1'));
        $this->assertSame(2, $ecotone->getAggregate(OrderForReturnedState::class, 'o-1')->version);

        $ecotone->sendCommandWithRouting('order.keep', metadata: ['aggregate.id' => 'o-1']);
        $this->assertSame(3, $ecotone->getAggregate(OrderForReturnedState::class, 'o-1')->version);
    }

    public function test_a_command_carrying_a_stale_version_is_refused_and_the_state_is_kept(): void
    {
        $ecotone = $this->bootstrap(OrderForReturnedState::class);
        $ecotone->sendCommand(new PlaceOrderForReturnedState('o-1'));
        $ecotone->sendCommand(new RenameOrderForReturnedState(orderId: 'o-1', version: 1, status: 'first'));

        try {
            $ecotone->sendCommand(new RenameOrderForReturnedState(orderId: 'o-1', version: 1, status: 'second'));
            $this->fail('Expected the stale version to be refused');
        } catch (ConcurrencyException $exception) {
            $this->assertStringContainsString('was loaded at version 1, but it is at version 2 now', $exception->getMessage());
        }

        $this->assertSame('first', $ecotone->getAggregate(OrderForReturnedState::class, 'o-1')->status);
    }

    public function test_events_recorded_on_the_returned_state_are_published_once_in_order(): void
    {
        $ecotone = $this->bootstrap(OrderForReturnedState::class);

        $ecotone->sendCommand(new PlaceOrderForReturnedState('o-1'));
        $this->assertEquals([new OrderPlacedForReturnedState('o-1')], $ecotone->popRecordedEvents());

        $ecotone->sendCommand(new ShipOrderForReturnedState('o-1'));
        $this->assertEquals([new OrderPackedForReturnedState('o-1'), new OrderShippedForReturnedState('o-1')], $ecotone->popRecordedEvents());

        $ecotone->sendCommandWithRouting('order.keep', metadata: ['aggregate.id' => 'o-1']);
        $this->assertSame([], $ecotone->popRecordedEvents());
        $this->assertSame([], $ecotone->getAggregate(OrderForReturnedState::class, 'o-1')->recordedEvents());
    }

    public function test_an_event_recorded_on_the_unchanged_state_is_published(): void
    {
        $ecotone = $this->bootstrap(OrderForReturnedState::class);
        $ecotone->sendCommand(new PlaceOrderForReturnedState('o-1'));
        $ecotone->popRecordedEvents();

        $ecotone->sendCommandWithRouting('order.remind', metadata: ['aggregate.id' => 'o-1']);

        $this->assertEquals([new OrderPackedForReturnedState('o-1')], $ecotone->popRecordedEvents());
    }

    public function test_recording_an_event_returns_another_object_and_leaves_the_original_without_it(): void
    {
        $placed = OrderForReturnedState::place(new PlaceOrderForReturnedState('o-1'));
        $shipped = $placed->ship(new ShipOrderForReturnedState('o-1'));

        $this->assertEquals([new OrderPlacedForReturnedState('o-1')], $placed->recordedEvents());
        $this->assertSame('placed', $placed->status);
        $this->assertEquals([new OrderPackedForReturnedState('o-1'), new OrderShippedForReturnedState('o-1')], $shipped->recordedEvents());
        $this->assertSame('shipped', $shipped->status);
    }

    public function test_events_of_a_state_given_in_a_test_are_not_published_by_the_next_command(): void
    {
        $ecotone = $this->bootstrap(OrderForReturnedState::class);
        $ecotone->withStateFor((new OrderForReturnedState('o-1', 'placed', version: 1))->recordThat(new OrderPlacedForReturnedState('o-1')));

        $ecotone->sendCommandWithRouting('order.keep', metadata: ['aggregate.id' => 'o-1']);

        $this->assertSame([], $ecotone->popRecordedEvents());
    }

    public function test_a_saga_continues_from_the_state_its_event_handler_returns(): void
    {
        $ecotone = $this->bootstrap(OrderForReturnedState::class, ShippingForReturnedState::class);

        $ecotone->sendCommand(new PlaceOrderForReturnedState('o-1'));
        $this->assertSame('started', $ecotone->getSaga(ShippingForReturnedState::class, 'o-1')->status);

        $ecotone->sendCommand(new ShipOrderForReturnedState('o-1'));
        $this->assertSame('finished', $ecotone->getSaga(ShippingForReturnedState::class, 'o-1')->status);
        $this->assertEquals([new ShippingFinishedForReturnedState('o-1')], $ecotone->popRecordedEventsOfType(ShippingFinishedForReturnedState::class));
    }

    public function test_an_action_sharing_its_message_with_a_factory_returns_the_next_state(): void
    {
        $ecotone = $this->bootstrap(CounterForReturnedState::class);

        $ecotone->sendCommandWithRouting('counter.openOrIncrease', 'c-1', metadata: ['aggregate.id' => 'c-1']);
        $ecotone->sendCommandWithRouting('counter.openOrIncrease', 'c-1', metadata: ['aggregate.id' => 'c-1']);

        $this->assertSame(1, $ecotone->sendQueryWithRouting('counter.value', metadata: ['aggregate.id' => 'c-1']));
    }

    public function test_a_command_consumed_asynchronously_saves_the_returned_state(): void
    {
        $ecotone = $this->bootstrap(CounterForReturnedState::class);
        $ecotone->sendCommandWithRouting('counter.open', 'c-1');

        $ecotone->sendCommandWithRouting('counter.increaseLater', metadata: ['aggregate.id' => 'c-1']);
        $this->assertSame(0, $ecotone->sendQueryWithRouting('counter.value', metadata: ['aggregate.id' => 'c-1']));

        $ecotone->run('counters');
        $this->assertSame(1, $ecotone->sendQueryWithRouting('counter.value', metadata: ['aggregate.id' => 'c-1']));
    }

    public function test_a_business_repository_publishes_the_recorded_events_and_keeps_the_state_without_them(): void
    {
        $ecotone = $this->bootstrap(OrderForReturnedState::class, OrderRepositoryForReturnedState::class);
        $repository = $ecotone->getGateway(OrderRepositoryForReturnedState::class);

        $repository->save(OrderForReturnedState::place(new PlaceOrderForReturnedState('o-1')));

        $this->assertEquals([new OrderPlacedForReturnedState('o-1')], $ecotone->popRecordedEvents());
        $this->assertSame([], $repository->get('o-1')->recordedEvents());
    }

    public function test_a_factory_with_an_output_channel_still_passes_the_identifier_on(): void
    {
        $listener = new class () {
            public array $opened = [];

            #[CommandHandler('counter.opened')]
            public function opened(string $counterId): void
            {
                $this->opened[] = $counterId;
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting([CounterForReturnedState::class, $listener::class], [$listener]);

        $ecotone->sendCommandWithRouting('counter.openAndTell', 'c-1');

        $this->assertSame(['c-1'], $listener->opened);
    }

    #[DataProvider('aggregatesChangingTheirIdentifier')]
    public function test_a_returned_state_with_another_identifier_is_refused_and_nothing_is_saved(string $aggregateClass): void
    {
        $ecotone = $this->bootstrap($aggregateClass);
        $ecotone->sendCommandWithRouting('renumbered.open', 'r-1');

        try {
            $ecotone->sendCommandWithRouting('renumbered.renumber', metadata: ['aggregate.id' => 'r-1']);
            $this->fail('Expected the changed identifier to be refused');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString(
                $aggregateClass . '::renumber was called on identifiers {"id":"r-1"}, but returned a state with identifiers {"id":"r-2"}. A returned state replaces the one that was loaded, so its identifiers cannot change. Pass the identifiers on unchanged, or, to create another aggregate, record an event or send a command handled by a static factory method.',
                $exception->getMessage(),
            );
        }

        $this->assertSame('r-1', $ecotone->getAggregate($aggregateClass, 'r-1')->id);
    }

    public static function aggregatesChangingTheirIdentifier(): iterable
    {
        yield 'identifier property' => [RenumberedForReturnedState::class];
        yield 'identifier method' => [RenumberedByMethodForReturnedState::class];
    }

    public function test_returning_the_own_class_without_declaring_it_is_refused(): void
    {
        $aggregate = new #[Aggregate] class () {
            #[Identifier]
            public string $id = '';

            #[CommandHandler('undeclared.open')]
            public static function open(string $id): self
            {
                $aggregate = new self();
                $aggregate->id = $id;

                return $aggregate;
            }

            #[CommandHandler('undeclared.change')]
            public function change(): object
            {
                return clone $this;
            }
        };
        $ecotone = $this->bootstrap($aggregate::class);
        $ecotone->sendCommandWithRouting('undeclared.open', 'u-1');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($aggregate::class . '::change returned an object of its own class without declaring it. Declare the return type self on a readonly class to have the returned object saved as the next state, or return void on a class that is not readonly and change $this instead. To create another ' . $aggregate::class . ', record an event or send a command handled by a static factory method.');

        $ecotone->sendCommandWithRouting('undeclared.change', metadata: ['aggregate.id' => 'u-1']);
    }

    public function test_an_interceptor_replacing_the_returned_state_with_something_else_is_refused(): void
    {
        $interceptor = new class () {
            #[Around(pointcut: CounterForReturnedState::class . '::increase')]
            public function replace(MethodInvocation $invocation): string
            {
                $invocation->proceed();

                return 'replaced';
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting([CounterForReturnedState::class, $interceptor::class], [$interceptor]);
        $ecotone->sendCommandWithRouting('counter.open', 'c-1');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(CounterForReturnedState::class . '::increase has to return the next state of ' . CounterForReturnedState::class . ', but the result is string. Return an object of the same class from the handler, and the result of proceed() from every #[Around] interceptor.');

        $ecotone->sendCommandWithRouting('counter.increase', metadata: ['aggregate.id' => 'c-1']);
    }

    public function test_an_interceptor_not_calling_the_handler_keeps_the_state(): void
    {
        $interceptor = new class () {
            #[Around(pointcut: CounterForReturnedState::class . '::increase')]
            public function skip(MethodInvocation $invocation): void
            {
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting([CounterForReturnedState::class, $interceptor::class], [$interceptor]);
        $ecotone->sendCommandWithRouting('counter.open', 'c-1');

        $ecotone->sendCommandWithRouting('counter.increase', metadata: ['aggregate.id' => 'c-1']);

        $this->assertSame(0, $ecotone->sendQueryWithRouting('counter.value', metadata: ['aggregate.id' => 'c-1']));
    }

    public function test_an_interceptor_dropping_the_returned_state_is_refused_and_nothing_is_saved(): void
    {
        $interceptor = new class () {
            #[Around(pointcut: OrderForReturnedState::class . '::ship')]
            public function drop(MethodInvocation $invocation): void
            {
                $invocation->proceed();
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting([OrderForReturnedState::class, $interceptor::class], [$interceptor]);
        $ecotone->sendCommand(new PlaceOrderForReturnedState('o-1'));
        $ecotone->popRecordedEvents();

        try {
            $ecotone->sendCommand(new ShipOrderForReturnedState('o-1'));
            $this->fail('Expected the dropped state to be refused');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString(
                OrderForReturnedState::class . '::ship returned a result that has to be saved, but an #[Around] interceptor calling proceed() did not return it. Return the result of proceed() from every #[Around] interceptor of this handler.',
                $exception->getMessage(),
            );
        }

        $this->assertSame([], $ecotone->popRecordedEvents());
        $this->assertSame('placed', $ecotone->getAggregate(OrderForReturnedState::class, 'o-1')->status);
        $this->assertSame(1, $ecotone->getAggregate(OrderForReturnedState::class, 'o-1')->version);
    }

    public function test_before_and_after_interceptors_run_around_a_handler_returning_its_next_state(): void
    {
        $interceptor = new class () {
            public array $payloads = [];

            #[Before(pointcut: OrderForReturnedState::class . '::ship')]
            public function before(ShipOrderForReturnedState $command): void
            {
                $this->payloads[] = ['before', $command];
            }

            #[After(pointcut: OrderForReturnedState::class . '::ship')]
            public function after(ShipOrderForReturnedState $command): void
            {
                $this->payloads[] = ['after', $command];
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting([OrderForReturnedState::class, $interceptor::class], [$interceptor]);
        $ecotone->sendCommand(new PlaceOrderForReturnedState('o-1'));

        $ecotone->sendCommand(new ShipOrderForReturnedState('o-1'));

        $this->assertEquals([['before', new ShipOrderForReturnedState('o-1')], ['after', new ShipOrderForReturnedState('o-1')]], $interceptor->payloads);
        $this->assertSame('shipped', $ecotone->getAggregate(OrderForReturnedState::class, 'o-1')->status);
    }

    public function test_an_action_returning_another_aggregate_through_their_parent_class_creates_it(): void
    {
        $ecotone = $this->bootstrap(BasicAccountForReturnedState::class, PremiumAccountForReturnedState::class);
        $ecotone->sendCommandWithRouting('basic_account.open', 'a-1');

        $ecotone->sendCommandWithRouting('basic_account.upgrade', 'a-2', metadata: ['aggregate.id' => 'a-1']);

        $this->assertSame('a-1', $ecotone->getAggregate(BasicAccountForReturnedState::class, 'a-1')->accountId);
        $this->assertSame('a-2', $ecotone->getAggregate(PremiumAccountForReturnedState::class, 'a-2')->accountId);
    }

    public function test_a_handler_inherited_from_a_parent_class_returns_the_next_state(): void
    {
        $ecotone = $this->bootstrap(InheritingCounterForReturnedState::class);
        $ecotone->sendCommandWithRouting('inherited_counter.open', 'c-1');

        $ecotone->sendCommandWithRouting('inherited_counter.increase', metadata: ['aggregate.id' => 'c-1']);
        $ecotone->sendCommandWithRouting('inherited_counter.increase', metadata: ['aggregate.id' => 'c-1']);

        $this->assertSame(2, $ecotone->getAggregate(InheritingCounterForReturnedState::class, 'c-1')->value);
    }

    #[RequiresPhp('>= 8.5.0')]
    public function test_ignoring_the_object_carrying_the_recorded_event_is_warned_about(): void
    {
        $order = new OrderForReturnedState('o-1', 'placed');
        $warnings = [];
        set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
            $warnings[] = $message;

            return true;
        });

        try {
            $order->recordThat(new OrderPackedForReturnedState('o-1'));
        } finally {
            restore_error_handler();
        }

        $this->assertCount(1, $warnings);
        $this->assertStringContainsString('it returns a new object carrying the event, and $this stays without it. Call recordThat() on the state the handler returns: return (new self(...))->recordThat($event)', $warnings[0]);
    }

    public function test_an_aggregate_returning_its_next_state_has_to_be_readonly(): void
    {
        $aggregate = new #[Aggregate] class () {
            #[Identifier]
            public string $id = '';

            #[CommandHandler('mutable.change')]
            public function change(): self
            {
                return $this;
            }
        };

        $this->assertRefused(
            $aggregate::class,
            '::change returns the next state of the aggregate, so its class must be declared readonly: otherwise the loaded object could be changed too, and it would be unclear which of the two is saved. Add the readonly modifier to the class, or return void on a class that is not readonly and change $this instead.',
        );
    }

    public function test_a_saga_returning_its_next_state_has_to_be_readonly(): void
    {
        $saga = new #[Saga] class () {
            #[Identifier]
            public string $orderId = '';

            #[EventHandler]
            public function whenPlaced(OrderPlacedForReturnedState $event): static
            {
                return $this;
            }
        };

        $this->assertRefused($saga::class, '::whenPlaced returns the next state of the saga, so its class must be declared readonly');
    }

    #[DataProvider('aggregatesReturningTheirStateOrSomethingElse')]
    public function test_a_next_state_that_is_only_one_of_the_possible_results_is_refused(string $aggregateClass): void
    {
        $this->assertRefused(
            $aggregateClass,
            '::change may return the next state of the aggregate or something else, so it is unclear what to save. Return self on every path (return $this keeps the state), or return void on a class that is not readonly and change $this instead.',
        );
    }

    public static function aggregatesReturningTheirStateOrSomethingElse(): iterable
    {
        yield 'nullable' => [NullableNextStateForReturnedState::class];
        yield 'union' => [UnionNextStateForReturnedState::class];
    }

    public function test_an_output_channel_beside_a_returned_state_is_refused(): void
    {
        $this->assertRefused(
            OutputChannelForReturnedState::class,
            '::change returns the next state of the aggregate and has the output channel `next.step`, so it is unclear what to send there. Remove outputChannelName and record an event the next step handles (use the ' . WithImmutableEvents::class . ' trait), or move the message for `next.step` to a handler that does not return self.',
        );
    }

    public function test_an_output_channel_beside_the_state_a_saga_returns_is_refused(): void
    {
        $this->assertRefused(
            SagaWithOutputChannelForReturnedState::class,
            '::whenPlaced returns the next state of the saga and has the output channel `next.step`, so it is unclear what to send there.',
        );
    }

    public function test_a_splitter_beside_a_returned_state_is_refused(): void
    {
        $this->assertRefused(
            SplitterForReturnedState::class,
            '::change returns the next state of the aggregate and is marked #[Splitter], so there is nothing to split. Remove #[Splitter], or move the split to a handler that does not return self.',
        );
    }

    public function test_an_output_channel_of_the_factory_sharing_a_message_with_an_action_returning_state_is_refused(): void
    {
        $this->assertRefused(
            SharedRouteWithOutputChannelForReturnedState::class,
            '::change returns the next state of the aggregate and shares its message with the factory ' . SharedRouteWithOutputChannelForReturnedState::class . '::open, whose output channel `next.step` is used for both, so it is unclear what to send there. Remove outputChannelName from the factory and record an event the next step handles (use the ' . WithImmutableEvents::class . ' trait), or give the action its own message.',
        );
    }

    public function test_immutable_events_on_a_class_that_is_not_readonly_are_refused(): void
    {
        $aggregate = new #[Aggregate] class () {
            use WithImmutableEvents;

            #[Identifier]
            public string $id = '';
        };

        $this->assertRefused(
            $aggregate::class,
            ' uses ' . WithImmutableEvents::class . ', whose recordThat() returns a new object, so its class must be declared readonly. Add the readonly modifier to the class, or use ' . WithEvents::class . ', which records the events on $this.',
        );
    }

    public function test_immutable_events_on_an_event_sourced_aggregate_are_refused(): void
    {
        $this->assertRefused(
            EventSourcedWithImmutableEventsForReturnedState::class,
            ' is event sourced and uses ' . WithImmutableEvents::class . ', which only state-based aggregates and sagas read. Remove the trait and return the events from the handler as an array.',
        );
    }

    public function test_an_own_events_method_on_an_aggregate_returning_its_next_state_is_refused(): void
    {
        $this->assertRefused(
            OwnEventsMethodForReturnedState::class,
            '::events is an #[AggregateEvents] method of an aggregate returning its next state. A readonly object cannot forget the events it returned, so they would be stored with the state and published again. Remove the method and use the ' . WithImmutableEvents::class . ' trait, whose events Ecotone publishes and leaves out of the stored state.',
        );
    }

    public function test_an_own_events_method_beside_immutable_events_is_refused(): void
    {
        $this->assertRefused(
            OwnEventsMethodBesideImmutableEventsForReturnedState::class,
            '::events is a second #[AggregateEvents] method beside recordedEvents() of ' . WithImmutableEvents::class . ', and the events of only one of them would be published. Remove the method and record its events with recordThat(), or remove the trait.',
        );
    }

    private function assertRefused(string $aggregateClass, string $message): void
    {
        try {
            $this->bootstrap($aggregateClass);
            $this->fail('Expected ' . $aggregateClass . ' to be refused at bootstrap');
        } catch (ConfigurationException $exception) {
            $this->assertStringContainsString($message, $exception->getMessage());
        }
    }

    private function bootstrap(string ...$classes): FlowTestSupport
    {
        return EcotoneLite::bootstrapFlowTesting(classesToResolve: $classes, enabledModules: []);
    }
}

#[Aggregate]
final readonly class CounterForReturnedState
{
    private function __construct(#[Identifier] private string $counterId, private int $value)
    {
    }

    #[CommandHandler('counter.open')]
    public static function open(string $counterId): self
    {
        return new self($counterId, 0);
    }

    #[CommandHandler('counter.openAndTell', outputChannelName: 'counter.opened')]
    public static function openAndTell(string $counterId): self
    {
        return new self($counterId, 0);
    }

    #[CommandHandler('counter.openOrIncrease')]
    public static function openWhenMissing(string $counterId): self
    {
        return new self($counterId, 0);
    }

    #[CommandHandler('counter.openOrIncrease')]
    public function increaseWhenOpened(): self
    {
        return $this->increase();
    }

    #[CommandHandler('counter.increase')]
    public function increase(): self
    {
        return new self($this->counterId, $this->value + 1);
    }

    #[Asynchronous('counters')]
    #[CommandHandler('counter.increaseLater', endpointId: 'counter.increasing.later')]
    public function increaseLater(): static
    {
        return $this->increase();
    }

    #[CommandHandler('counter.keep')]
    public function keep(): CounterForReturnedState
    {
        return $this;
    }

    #[QueryHandler('counter.value')]
    public function value(): int
    {
        return $this->value;
    }
}

#[Aggregate]
final readonly class OrderForReturnedState
{
    use WithImmutableEvents;

    public function __construct(
        #[Identifier] public string $orderId,
        public string $status,
        #[Version] public int $version = 0,
    ) {
    }

    #[CommandHandler]
    public static function place(PlaceOrderForReturnedState $command): self
    {
        return (new self($command->orderId, 'placed'))->recordThat(new OrderPlacedForReturnedState($command->orderId));
    }

    #[CommandHandler]
    public function ship(ShipOrderForReturnedState $command): self
    {
        return (new self($this->orderId, 'shipped'))
            ->recordThat(new OrderPackedForReturnedState($this->orderId))
            ->recordThat(new OrderShippedForReturnedState($this->orderId));
    }

    #[CommandHandler]
    public function rename(RenameOrderForReturnedState $command): self
    {
        return new self($this->orderId, $command->status);
    }

    #[CommandHandler('order.keep')]
    public function keep(): self
    {
        return $this;
    }

    #[CommandHandler('order.remind')]
    public function remind(): self
    {
        return $this->recordThat(new OrderPackedForReturnedState($this->orderId));
    }
}

interface OrderRepositoryForReturnedState
{
    #[Repository]
    public function save(OrderForReturnedState $order): void;

    #[Repository]
    public function get(string $orderId): OrderForReturnedState;
}

#[Saga]
final readonly class ShippingForReturnedState
{
    use WithImmutableEvents;

    public function __construct(#[Identifier] public string $orderId, public string $status)
    {
    }

    #[EventHandler]
    public static function start(OrderPlacedForReturnedState $event): self
    {
        return new self($event->orderId, 'started');
    }

    #[EventHandler]
    public function finish(OrderShippedForReturnedState $event): self
    {
        return (new self($this->orderId, 'finished'))->recordThat(new ShippingFinishedForReturnedState($this->orderId));
    }
}

#[Aggregate]
final readonly class RenumberedForReturnedState
{
    public function __construct(#[Identifier] public string $id)
    {
    }

    #[CommandHandler('renumbered.open')]
    public static function open(string $id): self
    {
        return new self($id);
    }

    #[CommandHandler('renumbered.renumber')]
    public function renumber(): self
    {
        return new self('r-2');
    }
}

#[Aggregate]
final readonly class RenumberedByMethodForReturnedState
{
    public function __construct(public string $id)
    {
    }

    #[IdentifierMethod('id')]
    public function identifier(): string
    {
        return $this->id;
    }

    #[CommandHandler('renumbered.open')]
    public static function open(string $id): self
    {
        return new self($id);
    }

    #[CommandHandler('renumbered.renumber')]
    public function renumber(): self
    {
        return new self('r-2');
    }
}

#[Aggregate]
final readonly class NullableNextStateForReturnedState
{
    public function __construct(#[Identifier] public string $id)
    {
    }

    #[CommandHandler('nullable.change')]
    public function change(): ?self
    {
        return null;
    }
}

#[Aggregate]
final readonly class UnionNextStateForReturnedState
{
    public function __construct(#[Identifier] public string $id)
    {
    }

    #[CommandHandler('union.change')]
    public function change(): self|string
    {
        return $this;
    }
}

#[Aggregate]
final readonly class OutputChannelForReturnedState
{
    public function __construct(#[Identifier] public string $id)
    {
    }

    #[CommandHandler('output.change', outputChannelName: 'next.step')]
    public function change(): self
    {
        return $this;
    }
}

#[Aggregate]
final readonly class SplitterForReturnedState
{
    public function __construct(#[Identifier] public string $id)
    {
    }

    #[Splitter]
    #[CommandHandler('split.change', outputChannelName: 'next.step')]
    public function change(): self
    {
        return $this;
    }
}

#[Aggregate]
final readonly class SharedRouteWithOutputChannelForReturnedState
{
    public function __construct(#[Identifier] public string $id)
    {
    }

    #[CommandHandler('shared.change', outputChannelName: 'next.step')]
    public static function open(string $id): self
    {
        return new self($id);
    }

    #[CommandHandler('shared.change')]
    public function change(): self
    {
        return $this;
    }
}

#[EventSourcingAggregate]
final readonly class EventSourcedWithImmutableEventsForReturnedState
{
    use WithImmutableEvents;

    public function __construct(#[Identifier] public string $id)
    {
    }
}

#[Aggregate]
final readonly class OwnEventsMethodForReturnedState
{
    public function __construct(#[Identifier] public string $id, private array $events = [])
    {
    }

    #[CommandHandler('own_events.change')]
    public function change(): self
    {
        return $this;
    }

    #[AggregateEvents]
    public function events(): array
    {
        return $this->events;
    }
}

#[Aggregate]
final readonly class OwnEventsMethodBesideImmutableEventsForReturnedState
{
    use WithImmutableEvents;

    public function __construct(#[Identifier] public string $id)
    {
    }

    #[CommandHandler('own_events_beside_trait.open')]
    public static function open(string $id): self
    {
        return new self($id);
    }

    #[AggregateEvents]
    public function events(): array
    {
        return [];
    }
}

#[Saga]
final readonly class SagaWithOutputChannelForReturnedState
{
    public function __construct(#[Identifier] public string $orderId)
    {
    }

    #[EventHandler(outputChannelName: 'next.step')]
    public function whenPlaced(OrderPlacedForReturnedState $event): self
    {
        return $this;
    }
}

abstract readonly class AccountForReturnedState
{
    public function __construct(#[Identifier] public string $accountId)
    {
    }
}

#[Aggregate]
final readonly class BasicAccountForReturnedState extends AccountForReturnedState
{
    #[CommandHandler('basic_account.open')]
    public static function open(string $accountId): self
    {
        return new self($accountId);
    }

    #[CommandHandler('basic_account.upgrade')]
    public function upgrade(string $premiumAccountId): AccountForReturnedState
    {
        return new PremiumAccountForReturnedState($premiumAccountId);
    }
}

#[Aggregate]
final readonly class PremiumAccountForReturnedState extends AccountForReturnedState
{
}

abstract readonly class IncreasableForReturnedState
{
    final public function __construct(#[Identifier] public string $counterId, public int $value = 0)
    {
    }

    #[CommandHandler('inherited_counter.increase')]
    public function increase(): self
    {
        return new static($this->counterId, $this->value + 1);
    }
}

#[Aggregate]
final readonly class InheritingCounterForReturnedState extends IncreasableForReturnedState
{
    #[CommandHandler('inherited_counter.open')]
    public static function open(string $counterId): self
    {
        return new self($counterId);
    }
}

final readonly class PlaceOrderForReturnedState
{
    public function __construct(public string $orderId)
    {
    }
}

final readonly class ShipOrderForReturnedState
{
    public function __construct(public string $orderId)
    {
    }
}

final readonly class RenameOrderForReturnedState
{
    public function __construct(public string $orderId, #[TargetVersion] public int $version, public string $status)
    {
    }
}

final readonly class OrderPlacedForReturnedState
{
    public function __construct(public string $orderId)
    {
    }
}

final readonly class OrderPackedForReturnedState
{
    public function __construct(public string $orderId)
    {
    }
}

final readonly class OrderShippedForReturnedState
{
    public function __construct(public string $orderId)
    {
    }
}

final readonly class ShippingFinishedForReturnedState
{
    public function __construct(public string $orderId)
    {
    }
}
