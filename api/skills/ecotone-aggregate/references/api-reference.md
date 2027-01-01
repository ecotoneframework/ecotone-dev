# Aggregate API Reference

## Aggregate Attribute

Source: `Ecotone\Api\Attribute\Aggregate`

```php
#[Attribute(Attribute::TARGET_CLASS)]
class Aggregate {}
```

Class-level attribute. Marks a class as a state-based aggregate.

## EventSourcingAggregate Attribute

Source: `Ecotone\Api\Attribute\EventSourcingAggregate`

```php
#[Attribute(Attribute::TARGET_CLASS)]
class EventSourcingAggregate {}
```

Class-level attribute. Marks a class as an event-sourced aggregate. State is rebuilt from events via `#[Apply]` methods.

## Identifier Attribute

Source: `Ecotone\Api\Attribute\Identifier`

```php
#[Attribute(Attribute::TARGET_PROPERTY | Attribute::TARGET_PARAMETER)]
class Identifier extends Header
{
    public function __construct() {}
}
```

Takes no arguments. Can be applied to properties or (promoted) constructor parameters. Several `#[Identifier]`
properties are for state-stored `#[Aggregate]` and `#[Saga]` classes only: the aggregate is stored under all of them, in
the order the class declares them. `#[EventSourcingAggregate]` and `#[EventSourcingSaga]` have exactly one, made of all the values
when needed (`"w1:p1"`), and so do Eloquent and Tempest models unless your own `#[Repository]` stores them; anything else is refused. To resolve the identifier from a command/event property with a
different name, use `#[TargetIdentifier]` on that property, or `identifierMapping`/`identifierMetadataMapping` on
the handler attribute -- not a parameter on `#[Identifier]` itself.

## Apply Attribute

Source: `Ecotone\Api\Attribute\Apply`

```php
#[Attribute(Attribute::TARGET_METHOD)]
class Apply {}
```

Method-level attribute. Marks a method that applies an event to rebuild aggregate state. These methods must have NO side effects -- only state assignment. Either non-static and `void` (changes the object), or, on a `readonly` class with an `#[InitialState]` method, static with `(Event $event, self $state)` returning the next state as `self`, `static` or the class.

## InitialState Attribute

Source: `Ecotone\Api\Attribute\InitialState`

```php
#[Attribute(Attribute::TARGET_METHOD)]
final class InitialState {}
```

Method-level attribute. Marks the public static, parameterless method returning the state before the first event of a `readonly` event-sourced aggregate or decision model whose `#[Apply]` methods return the next state. Exactly one per class.

## Version Attribute

Source: `Ecotone\Api\Attribute\Version`

```php
#[Attribute(Attribute::TARGET_PROPERTY | Attribute::TARGET_PARAMETER)]
class Version
{
    public function __construct(bool $autoIncrease = true) {}
}
```

Property-level attribute. Marks the version property used for optimistic concurrency control. Typically used via the `WithAggregateVersioning` trait instead.

## WithAggregateVersioning Trait

Source: `Ecotone\Api\Modelling\WithAggregateVersioning`

Provides automatic version tracking for event-sourced aggregates. Adds a version property with `#[Version]`.

```php
#[EventSourcingAggregate]
class MyAggregate
{
    use WithAggregateVersioning;
}
```

## WithEvents Trait

Source: `Ecotone\Api\Modelling\WithEvents`

Allows state-based aggregates to publish domain events.

```php
#[Aggregate]
class MyAggregate
{
    use WithEvents;

    public function doSomething(): void
    {
        $this->recordThat(new SomethingHappened($this->id));
    }
}
```

Methods:
- `recordThat(object $event)` -- records a domain event to be published after handler completes
- Events are auto-cleared after publishing

## TargetIdentifier Attribute

Source: `Ecotone\Api\Attribute\TargetIdentifier`

```php
#[Attribute(Attribute::TARGET_PROPERTY)]
class TargetIdentifier
{
    public function __construct(public string $identifierName = '') {}
}
```

Applied to command/event properties (including promoted constructor parameters) to explicitly mark which
property maps to the aggregate identifier. `identifierName` overrides which aggregate `#[Identifier]` it targets
when the names differ; empty matches the property name.

## WithImmutableEvents Trait

Source: `Ecotone\Api\Modelling\WithImmutableEvents`

Allows `readonly` state-based aggregates and sagas to publish domain events. `recordThat()` returns a new object
holding the event, `recordedEvents()` returns the events recorded on this object.

```php
#[Aggregate]
final readonly class MyAggregate
{
    use WithImmutableEvents;

    public function __construct(#[Identifier] public string $id, public bool $done = false) {}

    #[CommandHandler]
    public function doSomething(DoSomething $command): self
    {
        return (new self($this->id, done: true))->recordThat(new SomethingHappened($this->id));
    }
}
```
