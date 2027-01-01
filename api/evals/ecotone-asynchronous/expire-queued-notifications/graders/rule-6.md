---
type: llm
---
PASS if the answer explains that bootstrap rejects the nonzero default on both SQS and RabbitMQ streams, removes it
for those channels, rejects the attribute there too, and shows a default of 60000 ms on a supported channel
(DBAL, a RabbitMQ queue or Redis). FAIL if it treats the stream as a RabbitMQ queue, recommends the attribute for
either original channel or claims broker retention guarantees Ecotone's per-message expiry.
