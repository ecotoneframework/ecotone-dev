---
type: llm
---
PASS if the capacity/seats object is a `readonly` class marked `#[DecisionModel]` that declares a public static parameterless method marked `#[InitialState]` returning `self`, and every `#[Apply]` method is static, takes the event and the current state (a `self`-typed second parameter) and returns a new instance as the next state; the events carry `#[EventTag]` for the course, and the command handler receives the model as a parameter and returns the `StudentEnrolled` event (or throws when the course is full). FAIL if any `#[Apply]` is non-static or returns `void`, if a property is assigned outside the constructor, if `#[InitialState]` is missing, or if the class is not `readonly`.
