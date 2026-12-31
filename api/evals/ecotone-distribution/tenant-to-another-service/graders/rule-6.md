---
type: llm
---
PASS if both hold. (a) The command handler gives the customer explicitly in the `metadata` of the `DistributedBus` call under the header name `organisation`, with the value taken from the running message (for example a `#[Header('tenant')]` parameter or the active tenant of `MultiTenantConnectionFactory`). (b) The controller gives both headers in the `metadata` of the `DistributedBus` call: `tenant` with the customer, which chooses the billing database the message is stored in, and `organisation` with the customer, for the other service. FAIL if the handler sends without `organisation`, the controller lacks either header, the customer is hard-coded, or the answer states or assumes that the tenant of the running handler travels over the Distributed Bus by itself.
