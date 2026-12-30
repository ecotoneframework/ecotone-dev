---
type: llm
---
PASS if the shop has an `#[Orchestrator]` returning the unit's handler `image.render` followed by a handler of the shop, that shop handler is `#[Asynchronous]` on exactly one queue channel, and the unit registers a channel for that same queue. FAIL if the unit names the shop's handler as its `outputChannelName`, the shop waits for a return value from the unit, the shop's follow-up handler is synchronous without being exposed through a channel, or the unit does not register the channel the result returns on.
