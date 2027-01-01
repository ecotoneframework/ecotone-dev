# Resiliency Usage Examples

## Dead Letter Channel Setup

### Full Configuration

`ErrorHandlerConfiguration` only fires once an endpoint's failures are actually routed to its `errorChannelName`
(here `'errorChannel'`) -- set that globally with `ServiceConfiguration::withDefaultErrorChannel()`, returned from a
`#[ServiceContext]` method (since 2.0 a `defaultErrorChannel` key in Symfony or Laravel configuration is refused at
boot), or per endpoint with `PollingMetadata::withErrorChannelName()`.

```php
class ResiliencyConfig
{
    #[ServiceContext]
    public function errorHandler(): ErrorHandlerConfiguration
    {
        return ErrorHandlerConfiguration::createWithDeadLetterChannel(
            'errorChannel',
            RetryTemplateBuilder::exponentialBackOffWithMaxDelay(1000, 2, 30000)
                ->maxRetries(5),
            'dead_letter'
        );
    }

    #[ServiceContext]
    public function deadLetterChannel(): DbalBackedMessageChannelBuilder
    {
        return DbalBackedMessageChannelBuilder::create('dead_letter');
    }
}
```

### Consuming Dead Letters

```bash
# Process dead letter messages manually
bin/console ecotone:run dead_letter --handledMessageLimit=10
```

## Retry-Only Configuration (Without Dead Letter)

```php
#[ServiceContext]
public function errorHandler(): ErrorHandlerConfiguration
{
    return ErrorHandlerConfiguration::create(
        'errorChannel',
        RetryTemplateBuilder::exponentialBackOff(1000, 2)
            ->maxRetries(5)
    );
}
```

## Dead Letter Queue with DBAL

Messages that exhaust all retries go to the dead letter channel:

```php
use Ecotone\Api\Dbal\ExtensionObject\DbalBackedMessageChannelBuilder;

class DeadLetterConfig
{
    #[ServiceContext]
    public function deadLetterChannel(): DbalBackedMessageChannelBuilder
    {
        return DbalBackedMessageChannelBuilder::create('dead_letter');
    }
}
```

Consuming dead letters:
```bash
bin/console ecotone:run dead_letter --handledMessageLimit=10
```

### Keep a header out of the dead letter

A message whose send fails is stored with all its headers, also those `withHeaderMapping()` leaves out of what the
channel sends. This holds for the error channel set with `PollableChannelConfiguration` for one channel and for the one
set with `GlobalPollableChannelConfiguration` for all others. A replay sends only the mapped ones again. Remove a header
that must not be stored in front of the dead letter:

```php
use Ecotone\Api\Amqp\AmqpBackedMessageChannelBuilder;
use Ecotone\Api\Attribute\InternalHandler;
use Ecotone\Api\Attribute\RemoveHeader;
use Ecotone\Api\Attribute\ServiceContext;
use Ecotone\Api\Dbal\ExtensionObject\DbalDeadLetterBuilder;
use Ecotone\Api\ExtensionObject\PollableChannelConfiguration;
use Ecotone\Api\Messaging\Message;

final class FailedOrders
{
    #[ServiceContext]
    public function ordersChannel(): array
    {
        return [
            AmqpBackedMessageChannelBuilder::create('orders')->withHeaderMapping('tenant,routingSlip,contentType,__TypeId__,ecotone_retry_number'),
            PollableChannelConfiguration::createWithDefaults('orders')->withErrorChannel('failed_orders'),
        ];
    }

    #[InternalHandler('failed_orders', outputChannelName: DbalDeadLetterBuilder::STORE_CHANNEL)]
    #[RemoveHeader('accessToken')]
    public function withoutAccessToken(Message $message): Message
    {
        return $message;
    }
}
```

With one error channel for all channels, name the same handler's channel there:
`GlobalPollableChannelConfiguration::createWithDefaults()->withErrorChannel('failed_orders')`.

An outbox with a mapping of its own stores only the mapped headers, so let a header through on the outbox and leave it
out on the target channel to have it in the error message.

## Outbox Pattern with DBAL

Events are stored in the same database transaction as business data, ensuring atomicity:

```php
class OutboxConfiguration
{
    #[ServiceContext]
    public function ordersChannel(): DbalBackedMessageChannelBuilder
    {
        return DbalBackedMessageChannelBuilder::create('orders');
    }
}
```

The handler marks its channel as `#[Asynchronous('orders')]`. When the command handler executes:
1. Business data is saved to the database
2. Events are stored in the same transaction (via DBAL channel)
3. A worker process (`ecotone:run orders`) consumes and processes the events

This guarantees no events are lost even if the application crashes after saving business data.

## Per-Endpoint Error Routing

Route errors from a specific endpoint to a custom error handler:

```php
use Ecotone\Api\ExtensionObject\PollingMetadata;

#[ServiceContext]
public function ordersPolling(): PollingMetadata
{
    return PollingMetadata::create('ordersEndpoint')
        ->withErrorChannelName('orders_error');
}
```

## Custom Error Processing with InternalHandler

```php
use Ecotone\Api\Attribute\InternalHandler;
use Ecotone\Api\Messaging\ErrorMessage;

class ErrorProcessor
{
    #[InternalHandler(inputChannelName: 'orders_error')]
    public function handleError(ErrorMessage $errorMessage): void
    {
        $this->logger->error('Order processing failed', [
            'exception' => $errorMessage->getExceptionClass() . ': ' . $errorMessage->getExceptionMessage(),
            'payload' => $errorMessage->getPayload(),
        ]);
    }
}
```

Route errors to custom processing via `PollingMetadata::withErrorChannelName()` or `ErrorHandlerConfiguration`.

## #[InstantRetry] with Specific Exceptions (Enterprise)

```php
use Ecotone\Api\Attribute\InstantRetry;
use Ecotone\Api\Gateway\CommandBus;

#[InstantRetry(retryTimes: 3, exceptions: [ConnectionException::class, TimeoutException::class])]
interface RetryingCommandBus extends CommandBus
{
}

final class CheckoutController
{
    public function __construct(private RetryingCommandBus $commandBus) {}

    public function placeOrder(PlaceOrder $command): void
    {
        // Retried up to 3 times, only for ConnectionException or TimeoutException
        $this->commandBus->send($command);
    }
}
```

`#[InstantRetry]` must be on an interface extending `CommandBus` (or on an Inbound Channel Adapter method such as
`#[Scheduled]`); on any other class or on a handler method bootstrap throws `ConfigurationException`.

## #[ErrorChannel] Usage (Enterprise)

```php
use Ecotone\Api\Attribute\ErrorChannel;
use Ecotone\Api\Gateway\CommandBus;

#[ErrorChannel('orders_error')]
interface OrdersCommandBus extends CommandBus
{
}
```

Commands sent through `OrdersCommandBus` that fail are routed to the `orders_error` channel. `#[ErrorChannel]` on a
`#[CommandHandler]` class or method has no effect; for an asynchronous handler pass it through
`#[Asynchronous('orders', asynchronousExecution: [new ErrorChannel('orders_error')])]`.
