---
type: llm
---
PASS if the answer explains that Ecotone 2.0 omits the payload context key from consumer failure logs by default and adds `->withPayloadInFailureLogs()` (or passes true) to the existing ServiceConfiguration in the #[ServiceContext] method while retaining the orders service name. FAIL if it adds a second configuration, uses a framework configuration file key or proposes a logging attribute in place of the consumer setting. The answer must also explain that the existing alert loses its input after the upgrade unless the service opts in.
