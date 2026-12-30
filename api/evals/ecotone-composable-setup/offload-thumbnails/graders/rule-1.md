---
type: llm
---
PASS if the separate process boots with `EcotoneLite::composableUnit()` with a `unitName`, and both it and the Symfony application set the same service name with `ServiceConfiguration::createWithDefaults()->withServiceName('...')`. FAIL if the names differ, either side leaves the default, or the two are built as two services over the Distributed Bus.
