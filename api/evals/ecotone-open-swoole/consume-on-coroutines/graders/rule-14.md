---
type: llm
---
PASS if the answer states that consuming on more than one coroutine (`ecotone:run --coroutines` or `PollingMetadata::withCoroutines()`) requires an Ecotone Enterprise licence key, and any licence key it configures comes from an environment variable or secret. FAIL if the licence requirement is not mentioned, or a licence key is hard-coded into committed source.
