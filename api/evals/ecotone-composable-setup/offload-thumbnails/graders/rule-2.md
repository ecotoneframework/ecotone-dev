---
type: llm
---
PASS if the thumbnail handler in the unit has `#[Asynchronous('<queue>')]` with exactly one queue and a `#[CommandHandler('<routing key>')]` with a string routing key, and that queue is registered in the unit's `extensionObjects` with a RabbitMQ (or another broker or DBAL) channel builder. FAIL if the handler is addressed by its class name only, is synchronous, its queue is not registered, or the shared queue is a Symfony Messenger channel.
