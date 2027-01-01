# Event Sourcing API Reference

## Projection Attribute

Source: `Ecotone\Api\Projecting\Projection`

```php
#[Attribute(Attribute::TARGET_CLASS)]
class Projection
{
    public function __construct(
        public readonly string $name,
    )
}
```

## FromStream Attribute

Source: `Ecotone\Api\Projecting\FromStream`

```php
#[Attribute(Attribute::TARGET_CLASS | Attribute::IS_REPEATABLE)]
readonly class FromStream
{
    public function __construct(
        public string $stream,
        public ?string $aggregateType = null,
        public string $eventStoreReferenceName = EventStore::class,
    )
}
```

`$stream` is a stream name, which is also the name of its table. Only needed when the stream is not the
default `ecotone_event_stream`. Passing an event-sourced aggregate class is a configuration error -- use
`#[FromAggregateStream]`, which also supplies the aggregate-type filter that a shared table needs.

## Stream Attribute

Source: `Ecotone\Api\EventSourcing\Stream`

```php
#[Attribute(Attribute::TARGET_CLASS)]
class Stream
{
    public function __construct(
        string $name,
    )
}
```

Placed on an event-sourced aggregate, it chooses the stream table that aggregate's events live in. Placed on any other
class Ecotone scans (or on a handler method), it declares a stream for `EventStore::appendTo()` and
`EventStreamEmitter::linkTo()`. Without it an aggregate uses `ecotone_event_stream`. It is refused at bootstrap on a
`#[Projection]` class: a projection names where it emits with `#[EmitToStream]`.

It carries the name only; a connection or a legacy name on it is refused at bootstrap.

## StreamConfiguration

Source: `Ecotone\Api\EventSourcing\StreamConfiguration`, returned from a `#[ServiceContext]` method. One for each stream
that is not simply on the connection of the default stream:

```php
final class StreamConfiguration
{
    public static function create(string $streamName): self;
    public static function createdByEcotone1(string $streamName): self;
    public static function forDefault(?string $connection = null, string $name = 'ecotone_event_stream'): self;
    public function withConnection(string $connection): self;
}
```

- `create('orders')->withConnection('orders_connection')` stores the stream in the table `orders` of that connection, and
  declares it: no `#[Stream]` is needed for a stream only `EventStore::appendTo()` names
- `createdByEcotone1('App\Order')` addresses the table Ecotone 1.x created (`_<sha1(streamName)>`), so 1.x data is read and
  appended to without migrating it
- `forDefault('events_connection', 'shop_events')` moves the default stream; `name` is its table, the stream stays
  `ecotone_event_stream`. Every stream without a connection of its own follows it
- refused at bootstrap: two configurations of one stream, and the default stream configured by its name
- the database setup creates the table of each stream, and with Dynamic Consistency Boundary its tag tables, on its
  connection

## EmitToStream Attribute

Source: `Ecotone\Api\EventSourcing\EmitToStream`

```php
#[Attribute(Attribute::TARGET_CLASS)]
final class EmitToStream
{
    public function __construct(
        string $stream,
    )
}
```

Placed on a `#[Projection]` class, it names the stream `EventStreamEmitter::emit()` writes to, and declares that stream
(the database setup creates its table, `linkTo()` reaches it, `#[FromStream]` reads it). Open source. Without it `emit()`
writes to `ecotone_event_stream`.

- `#[EmitToStream('order_list_updates')]` -- a new stream, stored in the table of that name
- `#[EmitToStream('projection_order_list')]` with `StreamConfiguration::createdByEcotone1('projection_order_list')` -- the
  stream Ecotone 1.x emitted to (`projection_<projection name>`, table `_<sha1(...)>`)
- the attribute on a class that is not a projection is refused at bootstrap
- the connection of the emitted stream is in its `StreamConfiguration`
- a projection may emit to a stream it reads, but must not handle an event it emits or links itself, whichever stream
  the event goes to: it runs inside itself until the process dies at its memory limit

## FromAggregateStream Attribute

Source: `Ecotone\Api\Projecting\FromAggregateStream`

```php
#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD | Attribute::IS_REPEATABLE)]
readonly class FromAggregateStream
{
    public function __construct(
        public string $aggregateClass,
        public string $eventStoreReferenceName = EventStore::class,
    )
}
```

Requires the referenced class to be an `#[EventSourcingAggregate]`.

## FromTaggedStream Attribute (Enterprise)

Source: `Ecotone\Api\Projecting\FromTaggedStream`

```php
#[Attribute(Attribute::TARGET_CLASS | Attribute::IS_REPEATABLE)]
final readonly class FromTaggedStream
{
    public function __construct(
        public string $tag,
        public string $eventStoreReferenceName = EventStore::class,
        public ?string $connection = null,
    )
}
```

Requires `#[Partitioned]` (no header name): the partition key is the event's value of `$tag`. Reads through
`EventStore::loadByCriteria(EventCriteria::tag($tag, $value)->afterTagSequence($position)->limit($batchSize))`.
`connection` names the connection whose tags are read, for criteria with `EventCriteria::onConnection()`; left out, it is the
one of the default stream. A connection no stream is on is refused.
Repeating it, or combining it with `#[FromStream]`/`#[FromAggregateStream]`, is refused.

## PartitionTagValue Parameter Attribute (Enterprise)

Source: `Ecotone\Api\Projecting\PartitionTagValue` -- extends `Header`, reads `PartitionTagValue::HEADER_NAME`
(`ecotone_projection_partition_tag_value`). The tag value of the partition a `#[FromTaggedStream]` projection's event
handler, or the `#[ProjectionReset]` of a per-partition rebuild, runs for.

## Partitioned Attribute

Source: `Ecotone\Api\Projecting\Partitioned`

```php
#[Attribute(Attribute::TARGET_CLASS)]
class Partitioned
{
    public function __construct(
        public readonly ?string $partitionHeaderName = null,
    )
}
```

- Default partition key: `MessageHeaders::EVENT_AGGREGATE_ID`; with `#[FromTaggedStream]`, the tag's value
- Custom key: `#[Partitioned('custom_header')]`

## Polling Attribute

Source: `Ecotone\Api\Attribute\Polling`

```php
#[Attribute(Attribute::TARGET_CLASS)]
class Polling
{
    public function __construct(
        public readonly string $endpointId,
    )
}
```

## Streaming Attribute

Source: `Ecotone\Api\Projecting\Streaming`

```php
#[Attribute(Attribute::TARGET_CLASS)]
class Streaming
{
    public function __construct(
        public readonly string $channelName,
    )
}
```

## Lifecycle Attributes

| Attribute | Source | When Called |
|-----------|--------|-----------|
| `#[ProjectionInitialization]` | `Ecotone\Api\Projecting\ProjectionInitialization` | On first run / initialization |
| `#[ProjectionDelete]` | `Ecotone\Api\Projecting\ProjectionDelete` | When projection is deleted |
| `#[ProjectionReset]` | `Ecotone\Api\Projecting\ProjectionReset` | When projection is reset |
| `#[ProjectionFlush]` | `Ecotone\Api\Projecting\ProjectionFlush` | After each batch of events |

All are `#[Attribute(Attribute::TARGET_METHOD)]` with no constructor parameters.

## Configuration Attributes

### ProjectionExecution

Source: `Ecotone\Api\Projecting\ProjectionExecution`

```php
#[Attribute(Attribute::TARGET_CLASS)]
class ProjectionExecution
{
    public function __construct(
        public readonly int $eventLoadingBatchSize,
    )
}
```

`eventLoadingBatchSize` has no default -- it is required.

### ProjectionBackfill

Source: `Ecotone\Api\Projecting\ProjectionBackfill`

```php
#[Attribute(Attribute::TARGET_CLASS)]
class ProjectionBackfill
{
    public function __construct(
        public readonly int $backfillPartitionBatchSize = 100,
        public readonly ?string $asyncChannelName = null,
    )
}
```

### ProjectionDeployment

Source: `Ecotone\Api\Projecting\ProjectionDeployment`

```php
#[Attribute(Attribute::TARGET_CLASS)]
class ProjectionDeployment
{
    public function __construct(
        public readonly bool $manualKickOff = false,
        public readonly bool $live = true,
    )
}
```

## ProjectionState Parameter Attribute

Source: `Ecotone\Api\Projecting\ProjectionState`

```php
#[Attribute(Attribute::TARGET_PARAMETER)]
class ProjectionState
{
}
```

Used on event handler parameters to receive and return projection state:

```php
#[EventHandler]
public function onEvent(SomeEvent $event, #[ProjectionState] array $state = []): array
{
    $state['count'] = ($state['count'] ?? 0) + 1;
    return $state;  // Return to persist
}
```

## Revision Attribute

Source: `Ecotone\Api\Attribute\Revision`

```php
#[Attribute(Attribute::TARGET_CLASS)]
class Revision
{
    public function __construct(
        public readonly int $revision,
    )
}
```

- Default revision is 1 when no attribute present
- Stored in metadata as `MessageHeaders::REVISION`

## NamedEvent Attribute

Source: `Ecotone\Api\Attribute\NamedEvent`

```php
#[Attribute(Attribute::TARGET_CLASS)]
class NamedEvent
{
    public function __construct(
        public readonly string $name,
    )
}
```

## EventStore Interface

Source: `Ecotone\Api\EventSourcing\EventStore`

```php
interface EventStore
{
    public function create(string $streamName, array $streamEvents = [], array $streamMetadata = []): void;
    public function appendTo(string $streamName, array $streamEvents, ?AppendCondition $appendCondition = null): void;
    public function delete(string $streamName): void;
    public function hasStream(string $streamName): bool;
    public function load(string $streamName, int $fromNumber = 1, ?int $count = null, ?MetadataMatcher $metadataMatcher = null, bool $deserialize = true): iterable;
    public function loadAggregateEvents(string $streamName, ?string $aggregateType, string $aggregateId, int $fromVersion = 1, ?int $count = null, array $eventNames = [], bool $deserialize = true): iterable;
    public function loadByCriteria(EventCriteria $criteria): LoadedEvents;
}
```

`AggregateEventStore` and `TaggedEventStore` no longer exist -- `loadAggregateEvents()` and `loadByCriteria()`
(Enterprise) are part of this one interface.

## EventStreamEmitter

Source: `Ecotone\Api\EventSourcing\EventStreamEmitter`

Available in projection event handler methods:

```php
#[EventHandler]
public function onEvent(SomeEvent $event, EventStreamEmitter $emitter): void
{
    $emitter->linkTo('stream_name', [new SomeOtherEvent(...)]);
    $emitter->emit([new AnotherEvent(...)]);  // to the stream of the projection's #[EmitToStream], else ecotone_event_stream
}
```

`emit()` is refused outside a projection handler or `#[ProjectionFlush]` method; `linkTo()` works from any handler and
needs a stream declared with `#[Stream]` or `#[EmitToStream]`.

## Validation Rules

1. `#[Partitioned]` + multiple `#[FromStream]` -> ConfigurationException
2. `#[FromAggregateStream]` requires `#[EventSourcingAggregate]` class
3. `#[Polling]` + `#[Streaming]` -> not allowed
4. `#[Polling]` + `#[Partitioned]` -> not allowed
5. `#[Partitioned]` + `#[Streaming]` -> not allowed
6. Projection names must be unique
7. Backfill batch size must be >= 1
8. `#[FromTaggedStream]` without `#[Partitioned]`, with `#[Partitioned('header')]`, repeated, beside another source, over a tag no `#[EventTag]` declares, or over a filter-only tag -> ConfigurationException; without a licence -> LicensingException
