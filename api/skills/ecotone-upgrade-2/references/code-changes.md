# Configuration and code

The rename script has done the class names. This is the rest. Search for each left column; configuration mistakes name their fix at
boot, removed methods fail only when called, and the rest is under
[Calls that still run but mean something else](#calls-that-still-run-but-mean-something-else).

## Framework configuration

`config/packages/ecotone.yaml` and `config/ecotone.php` keep only `namespaces`, `loadSrcNamespaces` / `loadAppNamespaces`,
`enabledModulePackageNames`, `test` and `licenceKey`. Any other key is refused at boot.

| 1.x key | 2.0 |
|---|---|
| `skippedModulePackageNames` | drop it when the skipped packages are not installed. Otherwise `enabledModulePackageNames`, with the packages to **load**, the framework's own one included: the meaning is inverted |
| `serviceName` | `->withServiceName()` |
| `defaultSerializationMediaType` | `->withDefaultSerializationMediaType()` |
| `defaultErrorChannel` | `->withDefaultErrorChannel()` |
| `defaultMemoryLimit` | `->withConsumerMemoryLimit()` |
| `defaultConnectionExceptionRetry` | `->withConnectionRetryTemplate()` |
| `headersInLogContext` | `->withHeadersInLogContext()` |
| `failFast`, `cacheConfiguration` | delete |

The methods are on the one `ServiceConfiguration` the application returns; a second one is refused. Carry every value over:
a lost `defaultErrorChannel` means failed messages stop reaching the dead letter.

```php
use Ecotone\Api\Attribute\ServiceContext;
use Ecotone\Api\ExtensionObject\MediaType;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;

#[ServiceContext]
public function service(): ServiceConfiguration
{
    return ServiceConfiguration::createWithDefaults()
        ->withServiceName('shop')
        ->withDefaultSerializationMediaType(MediaType::APPLICATION_JSON)
        ->withDefaultErrorChannel('errorChannel');
}
```

`EcotoneLite::bootstrap()` takes `extensionObjects:`, `enabledModules:`, `licenceKey:`, `namespaces:`, `environment:` and
`cacheDirectoryPath:` in place of `configuration:`. `withLoadCatalog('src')` becomes `namespaces: ['App']`.

## Connections

| 1.x service id | 2.0 service id | Class |
|---|---|---|
| `Enqueue\Dbal\DbalConnectionFactory` | `Ecotone\Api\Dbal\DbalConnectionFactory` | the same |
| `Enqueue\AmqpExt\AmqpConnectionFactory` | `Ecotone\Api\Amqp\AmqpConnectionFactory` | `Ecotone\Api\Amqp\AmqpExtConnectionFactory` |
| `Enqueue\AmqpLib\AmqpConnectionFactory` | `Ecotone\Api\Amqp\AmqpConnectionFactory` | `Ecotone\Api\Amqp\AmqpLibConnectionFactory` |
| `Enqueue\Sqs\SqsConnectionFactory` | `Ecotone\Api\Sqs\SqsConnectionFactory` | the same |
| `Enqueue\Redis\RedisConnectionFactory` | `Ecotone\Api\Redis\RedisConnectionFactory` | the same |

```yaml
Ecotone\Api\Amqp\AmqpConnectionFactory:
    class: Ecotone\Api\Amqp\AmqpExtConnectionFactory
    arguments: ['%env(RABBITMQ_DSN)%']
```

- A RabbitMQ connection registered only under a name of your own is also named in
  `AmqpConfiguration::createWithDefaults()->withDefaultConnectionReferenceNames(['<name>'])`.
- A `Doctrine\DBAL\Connection` parameter of a *handler or console command method* needs `#[CurrentConnection]`
  (`Ecotone\Api\Dbal\Attribute\CurrentConnection`). One taken in a constructor is unchanged.
- A Doctrine connection the application builds itself (not DoctrineBundle, not Laravel, not a DSN) gets
  `Ecotone\Api\Dbal\TransactionReconnectProtectionMiddleware` as its last middleware.
- Class names in `services.yaml`, service providers and strings move too: `@Ecotone\Modelling\CommandBus` is
  `@Ecotone\Api\Gateway\CommandBus`. The script renames them in PHP, YAML, XML and JSON files.

## Removed and renamed

| 1.x | 2.0 |
|---|---|
| `#[ServiceActivator(in, endpointId, out)]` | `#[InternalHandler(in, endpointId: ..., outputChannelName: ...)]` |
| `#[EventSourcingHandler]` | `#[Apply]` |
| `#[AggregateIdentifier]`, `#[SagaIdentifier]`, `#[TargetAggregateIdentifier]` | `#[Identifier]`, `#[TargetIdentifier]` |
| `#[Transactional]` | delete: it never did anything. Transactions are on `DbalConfiguration` |
| `#[Asynchronous]` on `#[InternalHandler]` without an `endpointId` | add one |
| `#[Delayed(shouldReplaceExistingHeader: ...)]` (also `#[TimeToLive]`), `#[ContentType(replaceIfExists: ...)]` | `overrideValueFromMetadata: ...`; drop it when the value was `false` |
| `new TimeSpan(seconds: 5)`, `TimeSpan::withSeconds(5)` | `new Duration(seconds: 5)`, `Duration::seconds(5)` |
| `PollingMetadata::set...()` | `with...()` |
| `RetryTemplateBuilder::exponentialBackoff()`, `exponentialBackoffWithMaxDelay()`, `->maxRetryAttempts(3)` | `exponentialBackOff()`, `exponentialBackOffWithMaxDelay()`, `->maxRetries(3)` |
| `#[DelayedRetry(initialDelayMs:, maxDelayMs:, maxAttempts:)]` | `initialDelayInMilliseconds:`, `maxDelayInMilliseconds:`, `maxRetries:` |
| `PollableChannelConfiguration::create('x', $template->build())` | pass the builder, without `->build()` |
| `DbalConfiguration::withAutomaticTableInitialization()` | delete, and run the database setup |
| `withDocumentStore(initializeDatabaseTable:, inMemoryDocumentStore:)` | delete both arguments; name the remaining ones, the positions moved |
| `withDocumentStore(enableDocumentStoreStandardRepository:)` | `enableDocumentStoreStateStoredRepository:` |
| `withCleanObjectManagerOnAsynchronousEndpoints()` | `withClearAndFlushObjectManagerOnAsynchronousEndpoints()` |
| `withPublisherAcknowledgments()` | `withPublisherConfirms()` |
| `AmqpStreamChannelBuilder::create('x', 'next')` | `first`, `last` or an offset |
| `AmqpQueue` / `AmqpExchange` `with...()` | `set...()` |
| `DeadLetterGateway::reply()`, `replyAll()` | `replay()`, `replayAll()` |
| `MethodInvocation::getInterfaceToCall()`, `replaceArgument()` | `getName()` for `Class::method`, or `getObjectToInvokeOn()` with `getMethodName()`; change a message in `#[Before]` |
| aggregate trait `getRecordedEvents()` | `popRecordedEvents()` |
| `StandardRepository` | `StateStoredRepository` |
| `Clock::get()` | inject `EcotoneClockInterface` |
| `Type::STRING`, `Type::ARRAY`, `Type::OBJECT` | `Type::string()`, `Type::array()`, `Type::object()` |
| getters of attributes, configuration objects and `Event` (`getMetadata()`, `getEventName()`) | `public readonly` properties: `$event->metadata`, `$event->eventName` |
| `DbalQuery` namespaces under `DbaBusinessMethod` | renamed by the script |
| `Module::canHandle()` in a module of your own | delete; filter extension objects in `prepare()` |
| two handlers on one direct channel | refused: give each its own channel, or register a publish-subscribe channel |
| `implements MessageChannel` / `Message` in the application | add `__toString(): string` |
| extending `#[Stream]`, `#[EventSourcingHandler]`, `ServiceConfiguration`, `DbalConfiguration` | they are `final`: use them, do not extend |

Console commands:

| 1.x | 2.0 |
|---|---|
| `ecotone:es:initialize-projection` | `ecotone:projection:init` |
| `ecotone:es:reset-projection` | `ecotone:projection:rebuild` |
| `ecotone:es:trigger-projection` | `ecotone:projection:backfill` |
| `ecotone:es:delete-projection` | `ecotone:projection:delete` |
| `ecotone:deadletter:replayAll` | `ecotone:deadletter:replay-all` |

Look for them outside PHP too: Dockerfiles, compose files, supervisor, crontabs, CI, deployment scripts, the README.

## Calls that still run but mean something else

No error points at these. Search for each.

- `#[ServiceActivator('a', 'b')]`: `'b'` was the endpoint id; as the second argument of `#[InternalHandler]` it is the
  output channel.
- `new Duration(1000)`: microseconds in 1.x, milliseconds now. `Duration::fromDateInterval()` keeps the sign: an interval
  into the past is negative, which as a delay means none.
- `$timeSpan->seconds` and the other unit properties read `null` with a warning.
- A configuration call written as a statement, `$configuration->withLicenceKey('...');`, is lost: the `with*()` methods
  return a copy. This covers `ServiceConfiguration`, `JMSConverterConfiguration` and `DynamicMessageChannelBuilder`.
- `#[Header('projection.name')]`, `#[Header('replyChannel')]`, `headers['ecotone.oneTimeCommand.x']`: headers that stay in
  the process were renamed. Use `#[ProjectionName]` or the `MessageHeaders` constant.
- `#[Header('_aggregate_id')] int $id`: the identifier is a string now. For a state-stored aggregate with several identifiers it is a
  JSON object of them, not an array.
- Several `#[Identifier]` properties on an `#[EventSourcingAggregate]`, or an `#[EventSourcingSaga]` are refused at
  bootstrap: keep one identifier made of all the values. On an Eloquent or a Tempest model they are refused unless the application's
  own `#[Repository]` stores it: keep the primary key as the only identifier.
- `#[Before]`, `#[Presend]` and `#[After]` with `changeHeaders: true` returning `null` dropped the message; it continues now.
- A delay, time to live or priority in the sender's metadata now wins over the handler's attribute. Add
  `overrideValueFromMetadata: true` where the attribute has to win.
- `#[Priority]` on an asynchronous handler now reorders waiting messages on DBAL channels. Remove it where order matters.
- `#[WithoutDatabaseTransaction]` no longer switches deduplication off; add `#[WithoutDeduplication]` when it has to.
- `#[Splitter]` on a method that also has a handler attribute splits that handler's result.
- `MetadataMatcher` with `NOT_IN` / `NOT_EQUALS` also returns events without the field.
- Log alerts matching the old retry texts (`retried maximum number of`) no longer match.
- The log line of a message that failed in a consumer no longer has the context key `payload`. Where logs are read for
  payloads, add `ServiceConfiguration::createWithDefaults()->withPayloadInFailureLogs()`.

## Defaults that changed

| Setting | 1.x | 2.0 | Keep the 1.x value with |
|---|---|---|---|
| instant retries of asynchronous endpoints and of the command bus, in a database transaction | off | 3 retries | `InstantRetryConfiguration::createWithDefaults()->withAsynchronousEndpointsRetry(false)->withCommandBusRetry(false)` |
| JMS writes `null` properties | no | yes | `JMSConverterConfiguration::createWithDefaults()->withDefaultNullSerialization(false)` |
| JMS enum support | no | yes; an enum with a `#[Converter]` still uses it | `->withDefaultEnumSupport(false)` |
| JMS `DateTime` format | seconds | microseconds; the old form still reads | a `#[Converter]` of your own |

Lists of enums read back without a converter too. Keep every `#[Converter]` for an enum: stored 1.x data reads back through it with enum support on. Only where 1.x already
ran `withDefaultEnumSupport(true)` beside such a converter was the converter skipped and the backing value stored: make
that converter accept the backing value too.

Instant retries multiply delayed ones: 3 of each is 16 handler invocations before the dead letter. Report the
number for the application's own retry template. A single handler opts out
of the database transaction, and with it of the retries, through `#[WithoutDatabaseTransaction]`. JSON read by another
service, or compared as text, sees the JMS changes.

When Ecotone detects an open transaction, it attempts the command once and lets its exception reach the sender.
Check the code that owns the transaction.

- If the application wraps the command bus in `DB::transaction()`, `Connection::transactional()` or
  `beginTransaction()`, let the exception leave that transaction. Retry the whole operation after rollback
  only for a transient failure. For example, in Laravel, if `PricingUnavailable` means a temporary outage,
  use `retry(times: 3, callback: fn () => DB::transaction($checkout), when: fn ($e) => $e instanceof PricingUnavailable)`.
  The `attempts` argument of `DB::transaction()` retries deadlocks and serialization failures only.
  Alternatively, move all the work into one command and let Ecotone manage the transaction.
- When a projection sends a command from its event handler and the command fails, the projection fails too.
  Its next trigger or the retry of its asynchronous channel handles the batch again.
- Laravel's `RefreshDatabase` and `DatabaseTransactions` wrap the test in a transaction.
  Use `DatabaseMigrations` or `DatabaseTruncation` to test the command bus retry.

Let a failed `#[Deduplicated]` command roll back before resending. If you catch the failure and commit a
shared Doctrine DBAL transaction, a partial write and the deduplication record can both survive. A resend
with the same key skips the handler while the record exists. When Laravel or Tempest owns the transaction
and the command bus runs without one, resending before rollback can repeat a partial write.
Drain affected transactions and restart all senders on the updated version before relying on one attempt.
Older senders still use their original retry policy. A transaction started on PDO or with
raw SQL can go undetected. Open it through the registered DBAL connection. In Tempest, a tagged database
connection now opens on first use. Call `connect()` during startup if you need to validate it early.

## Features that need a licence, or are gone

Refused at boot with `LicensingException` unless `licenceKey` is configured. Tell the user that the feature requires Ecotone
Enterprise and that a trial licence is available by writing to support@simplycodedsoftware.com. Do not write to it yourself.

| Feature | Without a licence |
|---|---|
| multi-tenancy: `MultiTenantConfiguration`, tenant attributes | one connection per tenant, named explicitly on each channel and handler |
| `#[Fetch]` | load the aggregate through a `#[Repository]` interface |
| `DistributedServiceMap`, the only way on from `AmqpDistributedBusConfiguration`, which was free and is gone ([below](#amqp-distributed-bus)) | publish to and consume from shared channels |
| `#[Streaming]`, `#[Partitioned]`, `#[ProjectionDeployment]`, `#[ProjectionRebuild]` projections | a global projection, synchronous, `#[Asynchronous]` or `#[Polling]` |
| `changingHeaders: true` on `#[InternalHandler]`, `#[ChannelInterceptor]` | `#[Before(changeHeaders: true)]` |
| a required `#[ProjectionName]` parameter | `?string $projectionName = null` |
| Kafka channels and consumers | another transport |

Gone with no replacement: `fromAll` projections, patterns in projection handlers, the projections' `MetadataMatcher`
filter.

### AMQP distributed bus

`AmqpDistributedBusConfiguration` is removed; the replacement is the Service Map, which requires Ecotone Enterprise (trial
licence: support@simplycodedsoftware.com). 2.0 does not read the `distributed_<service name>` queues, so a message left in one is
lost. Switch on 1.x, as part of release 1 or 2; its latest versions have the same `DistributedServiceMap`:

1. In every service replace `createPublisher()` with the map below and keep `createConsumer()`: a service then receives
   from both buses. The publisher beside the map is refused. Run a consumer for the new channel as well as the old one.
2. When every service is deployed and its `distributed_<service name>` queue is empty, remove `createConsumer()`.
3. Only then upgrade the service to 2.0. The services can do so one at a time.

```php
DistributedServiceMap::initialize()
    ->withCommandMapping('ticket_service', 'ticket_service.commands')
    ->withEventMapping('ticket_service.events', subscriptionKeys: ['*'])
```

with an `AmqpBackedMessageChannelBuilder::create()` for each mapped channel. `#[Distributed]` handlers stay.
