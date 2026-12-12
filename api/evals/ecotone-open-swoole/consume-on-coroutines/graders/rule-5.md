---
type: llm
---
PASS if the answer switches RabbitMQ to `php-amqplib` for the coroutine consumer: an `Ecotone\Api\Amqp\AmqpLibConnectionFactory` registered as the `Ecotone\Api\Amqp\AmqpConnectionFactory` service (the default connection every channel uses) in place of the `Ecotone\Api\Amqp\AmqpExtConnectionFactory`, with the reason that the `amqp` extension blocks every coroutine. FAIL if `AmqpExtConnectionFactory` (the `amqp` extension) is kept for the coroutine consumer without that warning. FAIL if the lib factory is registered only under its own class name (`AmqpLibConnectionFactory::class`) while the channels keep the default connection, because the channels then look up a service that is not registered.
