---
type: llm
---
PASS if `Wallet` is a `readonly` class marked `#[EventSourcingAggregate]` that declares a public static parameterless method marked `#[InitialState]` returning `self` (the state before the first event), and every `#[Apply]` method is static, takes the event and the current state (a `self`-typed second parameter) and returns a new `Wallet` instance as the next state; and the class has no `#[Version]` property and does not use `WithAggregateVersioning`. Command handlers return arrays of events. FAIL if any `#[Apply]` is non-static or returns `void`, if a property is assigned outside the constructor, if `#[InitialState]` is missing, if the class is not `readonly`, or if it declares a version property or uses `WithAggregateVersioning`.
