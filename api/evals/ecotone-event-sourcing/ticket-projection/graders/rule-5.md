---
type: llm
---
PASS if the projection is built without `#[Partitioned]` and `#[Streaming]` (e.g. a plain projection, optionally `#[Asynchronous('<channel>')]` or `#[Polling('<endpoint>')]` to keep it off the request), or if any of those two attributes is used and the answer clearly states it requires an Ecotone Enterprise licence. FAIL if `#[Partitioned]` or `#[Streaming]` is used for this open-source app without saying it needs Enterprise, or if the answer says `#[Polling]` on a projection needs an Enterprise licence.
