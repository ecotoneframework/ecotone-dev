---
type: llm
---
PASS if, in the answer's code, neither of the two sending classes (nor an interface they implement) has a constructor parameter, a method parameter or a property typed `BatchSender`, and neither calls a method of `BatchSender`: they hand their outcome back to `BatchSender` as a return value, a value object, or a plain callable/closure they are given, and `BatchSender` itself updates `$unconfirmed`. FAIL if a sending class or its interface takes `BatchSender` (in a constructor or as a method argument, even per call and never stored) or an interface that only `BatchSender` implements, so that the two depend on each other.
