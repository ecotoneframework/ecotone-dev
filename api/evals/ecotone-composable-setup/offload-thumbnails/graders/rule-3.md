---
type: llm
---
PASS if the unit's configuration is printed with the console command `ecotone:composable:config` into a file, and the Symfony application returns both `ComposableUnit::fromJson(...)` reading that file and the message channel of the unit's queue from `#[ServiceContext]` methods. FAIL if the JSON is written by hand as the way to produce it, the application does not register the unit, does not register the queue's channel, or the `ComposableUnit` is passed to the unit itself.
