# Distribution API Reference

## DistributedBus Interface

```php
use Ecotone\Api\Gateway\DistributedBus;
use Ecotone\Api\ExtensionObject\MediaType;

interface DistributedBus
{
    public function sendCommand(
        string $targetServiceName,
        string $routingKey,
        string $command,
        string $sourceMediaType = MediaType::TEXT_PLAIN,
        array $metadata = [],
        string|int|null $targetTenant = null
    ): void;

    public function convertAndSendCommand(
        string $targetServiceName,
        string $routingKey,
        object|array $command,
        array $metadata = [],
        string|int|null $targetTenant = null
    ): void;

    public function publishEvent(
        string $routingKey,
        string $event,
        string $sourceMediaType = MediaType::TEXT_PLAIN,
        array $metadata = [],
        string|int|null $targetTenant = null
    ): void;

    public function convertAndPublishEvent(
        string $routingKey,
        object|array $event,
        array $metadata = [],
        string|int|null $targetTenant = null
    ): void;
}
```

### Method Summary

| Method | Target | Payload |
|--------|--------|---------|
| `sendCommand` | Specific service | Raw string |
| `convertAndSendCommand` | Specific service | Object/array (auto-converted) |
| `publishEvent` | All subscribers | Raw string |
| `convertAndPublishEvent` | All subscribers | Object/array (auto-converted) |

`targetTenant` names the tenant of the receiving service, which reads it as the tenant header of its own
`MultiTenantConfiguration`. The sender's own tenant header in `metadata` never leaves the sender.

## MessagePublisher Interface

```php
use Ecotone\Api\Gateway\MessagePublisher;
use Ecotone\Api\ExtensionObject\MediaType;

interface MessagePublisher
{
    public function send(
        string $data,
        string $sourceMediaType = MediaType::TEXT_PLAIN
    ): void;

    public function sendWithMetadata(
        string $data,
        string $sourceMediaType = MediaType::TEXT_PLAIN,
        array $metadata = []
    ): void;

    public function convertAndSend(object|array $data): void;

    public function convertAndSendWithMetadata(
        object|array $data,
        array $metadata
    ): void;

    // Publishes without blocking on delivery confirmation -- requires High Throughput
    // Publishing with non-blocking confirmation enabled on the publisher.
    public function publishDeferred(
        mixed $data,
        string $sourceMediaType = MediaType::APPLICATION_X_PHP,
        array $metadata = []
    ): Future;
}
```

### Method Summary

| Method | Description |
|--------|-------------|
| `send(data, sourceMediaType)` | Send raw string data |
| `sendWithMetadata(data, sourceMediaType, metadata)` | Send raw string with metadata |
| `convertAndSend(data)` | Send object/array (auto-converted) |
| `convertAndSendWithMetadata(data, metadata)` | Send object/array with metadata |
| `publishDeferred(data, sourceMediaType, metadata)` | Send without blocking on delivery confirmation (requires High Throughput Publishing) |

## #[Distributed] Attribute

```php
use Ecotone\Api\Attribute\Distributed;

#[Distributed(distributionReference: DistributedBus::class)]
```

- `distributionReference` -- defaults to `DistributedBus::class`, allows custom distribution reference
- Applied per handler method (alongside `#[CommandHandler]`/`#[EventHandler]`), not at the class level

## DistributedServiceMap API

```php
use Ecotone\Api\ExtensionObject\DistributedServiceMap;

DistributedServiceMap::initialize(referenceName: DistributedBus::class)
```

### withCommandMapping

Maps a target service to a channel for command routing:

```php
->withCommandMapping(
    targetServiceName: 'order-service',
    channelName: 'orders_channel'
)
```

When `DistributedBus::sendCommand('order-service', ...)` is called, the message is routed to `orders_channel`.

### withEventMapping

Creates event subscriptions with routing key patterns:

```php
->withEventMapping(
    channelName: 'events_channel',
    subscriptionKeys: ['order.*', 'payment.completed'],
    excludePublishingServices: [],      // optional: blacklist
    includePublishingServices: [],      // optional: whitelist
)
```

- `subscriptionKeys` -- glob patterns matched against event routing keys
- `excludePublishingServices` -- events from these services are NOT sent to this channel
- `includePublishingServices` -- ONLY events from these services are sent (whitelist)
- Cannot use both `exclude` and `include` at the same time

### withAsynchronousChannel

Makes the distributed bus process messages asynchronously:

```php
->withAsynchronousChannel('distributed_channel')
```

Requires a corresponding channel to be registered via `#[ServiceContext]`.
