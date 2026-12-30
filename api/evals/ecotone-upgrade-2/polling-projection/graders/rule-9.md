---
type: llm
---
PASS if the answer removes the `ProjectionRunningConfiguration::createPolling('ticket_list')` configuration, puts `#[Polling(endpointId: 'ticket_list')]` (or `#[Polling('ticket_list')]`) from `Ecotone\Api\Attribute\Polling` on the `TicketList` projection class so `ecotone:run ticket_list` keeps running it, and does not say that this needs an Ecotone Enterprise licence. FAIL if it says `#[Polling]` on this projection needs a licence or labels it Enterprise, if it moves the projection to `#[Asynchronous]` or makes it synchronous because of the licence, if it asks the user to choose between a licence and another way of running it, or if it invents a licence key.
