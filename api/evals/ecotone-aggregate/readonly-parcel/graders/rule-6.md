---
type: llm
---
PASS if `Parcel` is a `readonly` class marked `#[Aggregate]` (not `#[EventSourcingAggregate]`) that uses the `WithImmutableEvents` trait, whose handler for `ShipParcel` is an instance method with the return type `self` (or `static` or `Parcel`, not nullable) returning a new `Parcel` as the next state with the event recorded through the returned value of `recordThat()`, and returning `$this` when the parcel is already shipped. FAIL if a property is assigned outside the constructor, if the result of `recordThat()` is ignored, if the class uses `WithEvents` or `WithAggregateVersioning`, if the handler returns `void`, `null` or an array of events, or if an `EventBus` is injected into the aggregate.
