---
type: llm
---
PASS if the shop still sends the command with its ordinary `CommandBus`, now by the routing key (`sendWithRouting`), and the answer removes the original `ThumbnailRenderer` handler from the shop. FAIL if the handler stays in both, the shop is moved to another framework or runtime, or it publishes to RabbitMQ with its own code instead of the command bus.
