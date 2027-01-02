# Asynchronous Processing API Reference

## #[Scheduled] Attribute

```php
use Ecotone\Api\Attribute\Scheduled;

#[Scheduled(
    requestChannelName: 'channelName',  // Channel to send the return value to
    endpointId: 'myScheduler',          // Unique endpoint identifier
    requiredInterceptorNames: []        // Optional interceptor names
)]
```

The method's return value is sent as a message to `requestChannelName`.

## #[Poller] Attribute

```php
use Ecotone\Api\Attribute\Poller;

#[Poller(
    cron: '',                           // Cron expression (e.g. '*/5 * * * *')
    errorChannelName: '',               // Error channel for failures
    fixedRateInMilliseconds: 1000,      // Poll interval (default 1000ms)
    initialDelayInMilliseconds: 0,      // Delay before first execution
    memoryLimitInMegabytes: 0,          // Memory limit (0 = unlimited)
    handledMessageLimit: 0,             // Message limit (0 = unlimited)
    executionTimeLimitInMilliseconds: 0, // Time limit (0 = unlimited)
    fixedRateExpression: null,          // Runtime expression for fixed rate
    cronExpression: null                // Runtime expression for cron
)]
```

## #[Priority] Attribute

```php
use Ecotone\Api\Attribute\Priority;

#[Priority(10)]
```

- Sets `MessageHeaders::PRIORITY` header on the message
- Higher number = higher priority (processed first when multiple messages are queued)
- Ordered by DBAL, in-memory queue and coroutine channels; on combined channels by the first one. RabbitMQ, SQS, Redis, Kafka, Laravel Queue and Symfony Messenger channels carry the header without ordering by it
- Can target `Attribute::TARGET_CLASS | Attribute::TARGET_METHOD`
- Default priority is `1`

## #[TimeToLive] Attribute

```php
use Ecotone\Api\Attribute\TimeToLive;
use Ecotone\Api\Scheduling\Duration;

// Integer (milliseconds)
#[TimeToLive(60000)]

// Duration object
#[TimeToLive(new Duration(minutes: 5))]

// Expression-based
#[TimeToLive(expression: "reference('config').getTtl()")]
```

- Sets `MessageHeaders::TIME_TO_LIVE` header
- Message discarded if not consumed within TTL
- `->withDefaultTimeToLive(60000)` on a `DbalBackedMessageChannelBuilder`, `AmqpBackedMessageChannelBuilder` or `RedisBackedMessageChannelBuilder` sets it for every message of the channel that brings none of its own
- Bootstrap rejects the attribute on SQS, Kafka, RabbitMQ streams, Laravel Queue and Symfony Messenger.
- On SQS and RabbitMQ streams, bootstrap also rejects a nonzero `withDefaultTimeToLive()`. Remove the default or
  use a channel that supports expiry. To limit retention for the whole queue or stream, configure the SQS queue's retention period
  or the RabbitMQ stream's `max-age`.
- Can target `Attribute::TARGET_CLASS | Attribute::TARGET_METHOD`

## Duration Factory Methods

```php
use Ecotone\Api\Scheduling\Duration;

Duration::milliseconds(500)
Duration::seconds(30)
Duration::minutes(5)
Duration::hours(24)
Duration::days(7)
new Duration(hours: 1, minutes: 30)   // the form an attribute argument takes
```

## PollingMetadata API

```php
use Ecotone\Api\ExtensionObject\PollingMetadata;

PollingMetadata::create('endpointId')
    ->withHandledMessageLimit(100)              // Stop after N messages
    ->withExecutionTimeLimitInMilliseconds(60000) // Stop after N ms
    ->withMemoryLimitInMegaBytes(256)           // Stop at memory limit
    ->withFixedRateInMilliseconds(200)          // Poll interval
    ->withStopOnError(false)                    // Continue on error
    ->withFinishWhenNoMessages(false)           // Wait for messages
    ->withErrorChannelName('custom_error')      // Custom error channel
    ->withCron('*/5 * * * *');                  // Cron schedule
```

## DynamicMessageChannelBuilder Factory Methods

```php
use Ecotone\Api\ExtensionObject\DynamicMessageChannelBuilder;
```

| Method | Description |
|--------|-------------|
| `createRoundRobin(name, channelNames)` | Distributes messages across channels evenly |
| `createRoundRobinWithDifferentChannels(name, sendChannels, receiveChannels)` | Different channels for send/receive |
| `createWithHeaderBasedStrategy(name, headerName, headerMapping, ?defaultChannel)` | Routes based on message header value |
| `createThrottlingStrategy(name, requestChannelName, channelNames)` | Throttling-based consumption |
| `createNoStrategy(name)` | No-op channel for custom strategy attachment |

### Customization Methods

```php
$channel = DynamicMessageChannelBuilder::createRoundRobin('orders', ['ch1', 'ch2'])
    ->withCustomSendingStrategy('customSendChannel')
    ->withCustomReceivingStrategy('customReceiveChannel')
    ->withHeaderSendingStrategy('routeHeader', ['value1' => 'ch1'], 'defaultCh')
    ->withInternalChannels([...]);
```

## Channel Builder Types

### SimpleMessageChannelBuilder

```php
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;

// Queue channel (pollable, for async processing)
SimpleMessageChannelBuilder::createQueueChannel('channel_name');

// Direct channel (point-to-point, synchronous)
SimpleMessageChannelBuilder::createDirectMessageChannel('channel_name');

// Publish-subscribe channel
SimpleMessageChannelBuilder::createPublishSubscribeChannel('channel_name');
```

### DbalBackedMessageChannelBuilder

```php
use Ecotone\Api\Dbal\ExtensionObject\DbalBackedMessageChannelBuilder;

// Basic DBAL channel
DbalBackedMessageChannelBuilder::create('orders');

// With custom connection reference
DbalBackedMessageChannelBuilder::create('orders', 'custom_connection');
```

### AmqpBackedMessageChannelBuilder

```php
use Ecotone\Api\Amqp\AmqpBackedMessageChannelBuilder;

AmqpBackedMessageChannelBuilder::create('orders');
```

### SqsBackedMessageChannelBuilder

```php
use Ecotone\Api\Sqs\SqsBackedMessageChannelBuilder;

SqsBackedMessageChannelBuilder::create('orders');
```

### RedisBackedMessageChannelBuilder

```php
use Ecotone\Api\Redis\RedisBackedMessageChannelBuilder;

RedisBackedMessageChannelBuilder::create('orders');
```

### Header mapping

`withHeaderMapping()` on a channel builder names the headers the channel sends, separated by commas, `*` as a wildcard.
The default is `*`, every header.

```php
AmqpBackedMessageChannelBuilder::create('orders')->withHeaderMapping('tenant,order_*,routingSlip,contentType,__TypeId__,ecotone_retry_number');
```

The consumer of a channel with asynchronous handlers needs `routingSlip`, `contentType`, `__TypeId__` and
`ecotone_retry_number`, so keep these four headers in every mapping of such a channel.

The mapping applies to what is sent, not to a failure: when the send fails, the message goes to the channel's error
channel (`withErrorChannel()` on `PollableChannelConfiguration` or `GlobalPollableChannelConfiguration`) with the left-out headers as well, `correlationId` and `parentId` included, so they are stored in the dead letter. See
*Keep a header out of the dead letter* in the `ecotone-resiliency` usage examples. On a Kafka error channel with a
mapping, a partition key header has to be let through to be the partition key of an error message.

## Common Cron Expressions

| Expression | Meaning |
|-----------|---------|
| `*/5 * * * *` | Every 5 minutes |
| `0 * * * *` | Every hour |
| `0 8 * * *` | Daily at 8 AM |
| `0 0 * * 1` | Every Monday at midnight |
| `0 0 1 * *` | First day of month at midnight |
