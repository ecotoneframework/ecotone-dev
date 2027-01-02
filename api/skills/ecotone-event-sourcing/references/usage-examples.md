# Event Sourcing Usage Examples

## Projection Examples

### Basic Projection with Lifecycle

```php
use Ecotone\Api\Projecting\Projection;
use Ecotone\Api\Projecting\FromAggregateStream;
use Ecotone\Api\Projecting\ProjectionInitialization;
use Ecotone\Api\Projecting\ProjectionDelete;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\QueryHandler;

#[Projection('ticket_list')]
#[FromAggregateStream(Ticket::class)]
class TicketListProjection
{
    private array $tickets = [];

    #[ProjectionInitialization]
    public function init(): void
    {
        $this->tickets = [];
    }

    #[ProjectionDelete]
    public function delete(): void
    {
        $this->tickets = [];
    }

    #[EventHandler]
    public function onRegistered(TicketWasRegistered $event): void
    {
        $this->tickets[$event->ticketId] = [
            'id' => $event->ticketId,
            'type' => $event->type,
            'status' => 'open',
        ];
    }

    #[EventHandler]
    public function onClosed(TicketWasClosed $event): void
    {
        $this->tickets[$event->ticketId]['status'] = 'closed';
    }

    #[QueryHandler('getTickets')]
    public function getAll(): array
    {
        return array_values($this->tickets);
    }

    #[QueryHandler('getTicket')]
    public function getById(string $ticketId): ?array
    {
        return $this->tickets[$ticketId] ?? null;
    }
}
```

### Partitioned Projection with State

```php
use Ecotone\Api\Projecting\Partitioned;
use Ecotone\Api\Projecting\FromAggregateStream;
use Ecotone\Api\Projecting\ProjectionState;

#[Partitioned]
#[Projection('ticket_details')]
#[FromAggregateStream(Ticket::class)]
class TicketDetailsProjection
{
    #[EventHandler]
    public function onRegistered(
        TicketWasRegistered $event,
        #[ProjectionState] array $state = []
    ): array {
        $state['ticketId'] = $event->ticketId;
        $state['type'] = $event->type;
        $state['status'] = 'open';
        return $state;
    }

    #[EventHandler]
    public function onClosed(
        TicketWasClosed $event,
        #[ProjectionState] array $state = []
    ): array {
        $state['status'] = 'closed';
        return $state;
    }
}
```

Partitioned projection rules:
- Each aggregate ID gets independent position tracking
- Cannot use multiple `#[FromStream]` attributes
- Default partition key is `MessageHeaders::EVENT_AGGREGATE_ID`
- Custom key: `#[Partitioned('custom_header')]`

### Polling Projection

```php
use Ecotone\Api\Attribute\Polling;

#[Polling('orderSummaryEndpoint')]
#[Projection('order_summary')]
#[FromAggregateStream(Order::class)]
class OrderSummaryProjection
{
    #[EventHandler]
    public function onOrderPlaced(OrderWasPlaced $event): void
    {
        // Process on-demand when triggered
    }
}
```

Trigger in tests:
```php
$ecotone->triggerProjection('order_summary');
// Or run the endpoint directly:
$ecotone->run('orderSummaryEndpoint', ExecutionPollingMetadata::createWithTestingSetup());
```

### Streaming Projection

```php
use Ecotone\Api\Projecting\Streaming;

#[Streaming('dashboard_channel')]
#[Projection('live_dashboard')]
#[FromAggregateStream(Order::class)]
class LiveDashboardProjection
{
    #[EventHandler]
    public function onOrderPlaced(OrderWasPlaced $event): void
    {
        // Continuously processes events from the streaming channel
    }
}
```

### Multi-Stream Projection

```php
#[Projection('calendar_view')]
#[FromAggregateStream(Calendar::class)]
#[FromAggregateStream(Meeting::class)]
class CalendarViewProjection
{
    #[EventHandler]
    public function onCalendarCreated(CalendarWasCreated $event): void { }

    #[EventHandler]
    public function onMeetingScheduled(MeetingWasScheduled $event): void { }
}
```

Cannot be combined with `#[Partitioned]`.

### FromAggregateStream

```php
use Ecotone\Api\Projecting\FromAggregateStream;

#[Projection('order_list')]
#[FromAggregateStream(Order::class)]
class OrderListProjection
{
    // Automatically resolves stream name from the aggregate class
    // Requires Order to be an #[EventSourcingAggregate]
}
```

### Projection with EventStreamEmitter

```php
use Ecotone\Api\EventSourcing\EmitToStream;
use Ecotone\Api\EventSourcing\EventStreamEmitter;
use Ecotone\Api\EventSourcing\Stream;

#[Projection('order_list')]
#[FromAggregateStream(Order::class)]
#[EmitToStream('order_list_updates')]
class OrderListProjection
{
    #[EventHandler]
    public function onOrderPlaced(OrderWasPlaced $event, EventStreamEmitter $emitter): void
    {
        // To the stream #[EmitToStream] names; without the attribute, to ecotone_event_stream:
        $emitter->emit([new OrderListUpdated($event->orderId)]);

        // To any other declared stream, by name:
        $emitter->linkTo('notification_stream', [
            new NotificationRequested($event->orderId, 'Order placed'),
        ]);
    }
}

#[Stream('notification_stream')]   // declares the stream linkTo() writes to; never on a projection class
final class NotificationStream
{
}
```

`#[EmitToStream]` is open source. An application upgraded from Ecotone 1.x keeps the stream 1.x emitted to with
`#[EmitToStream('projection_order_list')]` and `StreamConfiguration::createdByEcotone1('projection_order_list')`.

**Emit suppression during rebuild:** When a projection is rebuilt with the `ecotone:projection:rebuild` console command, emitted events via `EventStreamEmitter` are automatically suppressed. The projection state is replayed from events, but `linkTo()` and `emit()` calls do not publish to downstream streams. This prevents duplicate events in linked streams during rebuild.

**Backfill does emit:** In contrast, `triggerProjection()` and the `ecotone:projection:backfill` console command do NOT suppress emissions -- events are emitted normally during backfill. Use rebuild when you want to replay without side effects.

**Blue/green deployment:** Use `#[ProjectionDeployment(live: false)]` to suppress emissions during normal running (not just rebuild). This is for blue/green scenarios where a new projection version is catching up in the background.

### Configuration Attributes

```php
use Ecotone\Api\Projecting\ProjectionExecution;
use Ecotone\Api\Projecting\ProjectionBackfill;
use Ecotone\Api\Projecting\ProjectionDeployment;

// Batch size for event loading
#[Projection('big_projection')]
#[ProjectionExecution(eventLoadingBatchSize: 500)]
#[FromAggregateStream(Ticket::class)]
class BigProjection { }

// Backfill configuration
#[Projection('my_proj')]
#[Partitioned]
#[ProjectionBackfill(backfillPartitionBatchSize: 100, asyncChannelName: 'backfill_channel')]
#[FromAggregateStream(Ticket::class)]
class BackfillableProjection { }

// Blue/green deployment: non-live suppresses EventStreamEmitter events
#[Projection('projection_v2')]
#[ProjectionDeployment(live: false)]
#[FromAggregateStream(Ticket::class)]
class ProjectionV2Deploy { }

// Manual kickoff: requires explicit initialization
#[Projection('projection_v1')]
#[ProjectionDeployment(manualKickOff: true)]
#[FromAggregateStream(Ticket::class)]
class ProjectionV1Deploy { }
```

## Event Versioning Examples

### Revision and NamedEvent

```php
use Ecotone\Api\Attribute\Revision;
use Ecotone\Api\Attribute\NamedEvent;

// Version 1 (default when no attribute)
class PersonWasRegistered
{
    public function __construct(
        public readonly string $personId,
        public readonly string $name,
    ) {}
}

// Version 2 -- added 'type' field
#[Revision(2)]
class PersonWasRegistered
{
    public function __construct(
        public readonly string $personId,
        public readonly string $name,
        public readonly string $type,  // new in v2
    ) {}
}

// Named event decouples class name from stored type
#[NamedEvent('ticket.was_registered')]
class TicketWasRegistered
{
    public function __construct(
        public readonly string $ticketId,
        public readonly string $type,
    ) {}
}
```

### Handling Old Revisions

There is no separate "upcaster" class the framework invokes -- `#[Revision]` only stamps
`MessageHeaders::REVISION` on the event when it is produced. To branch on which revision produced a stored event,
inject the header into the `#[Apply]` that applies it:

```php
use Ecotone\Api\Attribute\Header;
use Ecotone\Api\Attribute\Apply;
use Ecotone\Api\Messaging\MessageHeaders;

#[Apply]
public function applyRegistered(
    PersonWasRegistered $event,
    #[Header(MessageHeaders::REVISION)] int $revision
): void {
    $this->personId = $event->personId;
    $this->type = $revision >= 2 ? $event->type : 'default';
}
```

### Event Schema Evolution Strategies

**Adding Fields (Backward Compatible):**
```php
// v1: { personId, name }
// v2: { personId, name, type }
// The #[Apply] method supplies type='default' when $revision < 2
```

**Removing Fields:** a v1 event's extra property is simply never read by the current handler -- nothing to do.

**Splitting or renaming events:** there is no built-in replacement for splitting one stored event into two; keep
handling the old event class (registered on the aggregate) alongside the new one, or replay-and-rewrite the stream
via `EventStore::load()` + `create()` outside of live traffic.

### Versioning Best Practices

1. **Always increment revision** when changing event schema
2. **Never modify stored events** -- branch on the injected `MessageHeaders::REVISION` in the handler that applies them
3. **Use `#[NamedEvent]`** to decouple storage from class names
4. **Keep events immutable** -- all properties `readonly`
5. **Version from the start** -- use `#[Revision(1)]` explicitly
7. **Test upcasters** -- verify old events can be loaded with new code
