# Upgrading to Ecotone 2.0

This guide lists every behaviour change between Ecotone 1.x and 2.0. Each entry describes how it worked before,
how it works now, and what to change in your application. Entries are grouped the way the work is grouped in
the release; within a group the most impactful changes come first.

Minimum requirements: PHP 8.2 (8.5 for the Tempest integration), Symfony 6.4+, Laravel 11+, Doctrine DBAL 4 and,
where used, Doctrine ORM 3 with DoctrineBundle 2.12+ and, with `ecotone/open-telemetry`, `open-telemetry/context` 1.1+.
Laravel 9/10, DBAL 3 and ORM 2 are no longer supported.

**Status of this guide.** Every section describes behaviour that is in the codebase, except section 10, which
records behaviour that was considered for change and deliberately kept as it is, and section 16, which lists work
planned after 2.0.

---

## 1. Asynchronous processing is part of Core

**Before:** The `asynchronous` module package was optional. `ServiceConfiguration::withSkippedModulePackageNames()`
could disable it, and `EcotoneLite::bootstrapFlowTesting()` disabled it by default, so handlers marked
`#[Asynchronous('orders')]` were executed **synchronously** inside tests unless `enableAsynchronousProcessing: true`
(or a list of channel builders) was passed.

**Now:** Asynchronous handling, pollable-channel serialization and send-retries are always loaded. An
`#[Asynchronous]` handler is never executed inline — not in production, not in tests. In the application
(`EcotoneLite::bootstrap()`, Symfony, Laravel, Tempest) the channel named in the attribute must be configured, otherwise
bootstrap fails with `ConfigurationException`. In `EcotoneLite::bootstrapFlowTesting()` every `#[Asynchronous]` channel
the test does not configure gets an in-memory, delayable queue channel, so the test only has to consume it with `run()`.

**How to adapt:**

```php
// 1.x test
$ecotone = EcotoneLite::bootstrapFlowTesting([OrderHandler::class]);
$ecotone->sendCommand(new PlaceOrder('1'));
self::assertCount(1, $ecotone->sendQueryWithRouting('orders.all')); // handler ran inline

// 2.0 test
$ecotone = EcotoneLite::bootstrapFlowTesting([OrderHandler::class], [new OrderHandler()]);
$ecotone->sendCommand(new PlaceOrder('1'));
$ecotone->run('orders');                                            // consume the channel explicitly
self::assertCount(1, $ecotone->sendQueryWithRouting('orders.all'));
```

- Remove `enableAsynchronousProcessing` arguments. Flow tests get an in-memory delayable queue for each `#[Asynchronous]`
  channel; register a channel yourself (extension object or `#[ServiceContext]`) only when the test needs a different one
  — for example `SimpleMessageChannelBuilder::createQueueChannel('orders', delayable: false)` or a DBAL/AMQP channel. A
  configured channel replaces the provided one.
- `ModulePackageList::ASYNCHRONOUS_PACKAGE` and `ModulePackageList::allPackagesExcept()` are **deleted**, not only
  unnecessary: naming either fails with PHP's undefined-constant or undefined-method error. Remove
  `ASYNCHRONOUS_PACKAGE` from every list, the load lists of `enabledModules:` included — there is no package by
  that name to load. 1.x's `withSkippedModulePackageNames(ModulePackageList::allPackagesExcept([ModulePackageList::DBAL_PACKAGE]))`
  skipped everything but the packages it listed, which is what `enabledModules: [ModulePackageList::DBAL_PACKAGE]`
  now says directly: pass the same list as `enabledModules:` and drop `allPackagesExcept()`. Delete calls to
  `ServiceConfiguration::createWithAsynchronicityOnly()`.
- `ServiceConfiguration::withSkippedModulePackageNames([...])` is removed. The packages to **load** are listed with the
  `enabledModules:` argument of `EcotoneLite::bootstrap()` and `EcotoneLite::bootstrapFlowTesting()`, or with the
  framework key `enabledModulePackageNames` (§12); Core and Asynchronous are always loaded. Example:
  `EcotoneLite::bootstrap(..., enabledModules: [ModulePackageList::DBAL_PACKAGE, ModulePackageList::AMQP_PACKAGE])`.
  `ServiceConfiguration::getSkippedModulesPackages()` and `areSkippedPackagesDefined()` are removed with it.
- Symfony `ecotone.yaml`, Laravel `config/ecotone.php` and Tempest `EcotoneConfig`: the `skippedModulePackageNames` key is
  replaced by `enabledModulePackageNames`, which lists the packages to **load** — the meaning is inverted, so the 1.x list
  cannot be moved over unchanged. Leaving the key out (or `null`, as Laravel's shipped `config/ecotone.php` now sets it)
  loads every installed package; an explicit empty list (`enabledModulePackageNames: []`) loads Core and Asynchronous
  only — without the framework's own package (`ModulePackageList::SYMFONY_PACKAGE`, `LARAVEL_PACKAGE`,
  `TEMPEST_PACKAGE`), so list it alongside the others when the application relies on what it provides. Early 2.0
  builds called the key `modulePackages`.
- **An unrecognised framework configuration key is refused at bootstrap.** **Before:** Laravel read ten `ecotone.*`
  keys and ignored any other, so a 1.x `config/ecotone.php` keeping `skippedModulePackageNames` silently loaded every
  installed package. Symfony refused an unknown option with its generic `Unrecognized option "…" under "ecotone"`, and
  Tempest with PHP's `Unknown named parameter`, neither naming the replacement. **Now:** all three throw a
  `ConfigurationException` naming the unknown key and the keys Ecotone reads there; for `skippedModulePackageNames` and
  `modulePackages` it names `enabledModulePackageNames` and says whether the list's meaning inverted:
  `ConfigurationException: Ecotone does not recognise the \`skippedModulePackageNames\` key in config/ecotone.php. Since
  Ecotone 2.0 it is \`enabledModulePackageNames\`, and its meaning is inverted: …` **How to adapt:** rename or remove
  the key the message names; for `skippedModulePackageNames`, list the packages to load instead of the ones to skip.
- A handler referencing an unregistered channel fails at bootstrap with
  `ConfigurationException: Registered asynchronous endpoint \`orderHandler\`, however channel configuration for \`orders\` was not
  provided. Register it with SimpleMessageChannelBuilder::createQueueChannel('orders') as a ServiceConfiguration extension object
  or from a #[ServiceContext] method.`
  Flow tests (`bootstrapFlowTesting()`) do not throw this; they provide the in-memory channel instead.
- Default queue channels are delayable (see §9); nothing to change unless you relied on delays being ignored.
- **A message sent through a bus keeps its routing key on the asynchronous channel.** **Before:** the bus removed the
  routing key when it put the message on an asynchronous channel, so the handler, the outbox and the dead letter could
  not tell which name the message was sent with. **Now:** every message sent by `CommandBus`/`EventBus` to an
  `#[Asynchronous]` handler carries the header `ecotone_modelling_bus_routing_key`: the key given to `sendWithRouting()`
  or `publishWithRouting()` (for an event, the published name, not the handler's pattern), or the class-based name for a
  class-routed message. Read it with `#[Header]`. It is informational: routing on consume is unchanged, it is not passed
  on to messages the handler sends or publishes, and it stays on the stored message (outbox, dead letter) and when that
  message is replayed to another channel. A message sent to the handler by a `#[BusinessMethod]` or `#[MessageGateway]`
  routing key carries that routing key. **How to adapt:**
  nothing is required; tests asserting the exact header set of an asynchronous message see one more header.

## 2. Multi-tenancy requires Ecotone Enterprise

**Before:** `MultiTenantConfiguration`, `#[MultiTenantConnection]` (now `#[CurrentConnection]`, §2b), `#[MultiTenantObjectManager]`,
`#[OnTenantActivation]`, `#[OnTenantDeactivation]` and the Laravel/Symfony/Tempest tenant connection switching worked
without a licence. Only `#[WithTenantResolver]` and multi-tenant projections were gated.

**Now:** Any multi-tenant configuration or attribute requires a valid Enterprise licence key. Without it bootstrap
throws `LicensingException` ("Multi-tenancy requires Ecotone Enterprise licence … See https://docs.ecotone.tech/enterprise") naming
the offending `MultiTenantConfiguration` or attribute placement. Laravel's tenant database switching is registered only when a
Laravel-backed `MultiTenantConfiguration` exists and is licensed; Symfony and Tempest rely on the same core gate.

**How to adapt:** Provide the licence key (`ecotone.licenceKey` in Symfony,
`licenceKey` in `config/ecotone.php` in Laravel, `licenceKey` of `EcotoneConfig` in Tempest, `licenceKey:` argument of `EcotoneLite`). The shipped Laravel
config sets `'licenceKey' => null` and reads no environment variable; to keep the key in `.env`, write
`'licenceKey' => env('ECOTONE_LICENCE_KEY')` into your published `config/ecotone.php`. If you are not
licensed, write to support@simplycodedsoftware.com for a trial licence, or replace multi-tenant connection switching with
explicit per-tenant connection references and route messages yourself.

An application registers one `MultiTenantConfiguration`: a second one is refused at bootstrap with a
`ConfigurationException`, because a message is handled on the connection of one active tenant. Map every tenant in the
one configuration; a database that is not split by tenant is a connection of its own, taken with
`#[CurrentConnection('its_reference_name')]`.

### 2a. A console command run with a tenant header activates that tenant

**Before:** a console command run with `--header tenant:<name>` resolved header-driven connections (a
`#[MultiTenantConnection]` parameter, the DBAL connection factory) to that tenant, but never activated it:
`#[OnTenantActivation]` and `#[OnTenantDeactivation]` hooks did not run, so Laravel's tenant database switching and
anything else driven by those hooks stayed on the default connection. A Laravel projection reading `DB::connection()`
was initialized by `ecotone:projection:init --header tenant:b` in the wrong tenant's database.

**Now:** a `#[ConsoleCommand]` run with the tenant header runs between that tenant's activation and deactivation, as a
command, query, event or asynchronous message already did. Without the header nothing is activated.

**How to adapt:** nothing, unless an activation hook must not run for console commands.

### A round-robin dynamic channel is polled for every tenant on every channel

**Before:** with a `MultiTenantConfiguration`, each poll moved both to the next tenant and to the next channel of a
dynamic channel. With tenants `a`, `b` and `DynamicMessageChannelBuilder::createRoundRobin('orders', ['one', 'two'])`
only `a` on `one` and `b` on `two` were ever polled: messages of `a` on `two` and of `b` on `one` were never handled.
The same happened whenever the number of tenants and the number of channels had a common divisor, and equally with
`createRoundRobinWithDifferentChannels()`, `createThrottlingStrategy()` and `createWithHeaderBasedStrategy()`.

**Now:** the channels are taken in turn for each tenant separately: `a` on `one`, `b` on `one`, `a` on `two`, `b` on
`two`, and again from the start. Without tenants the order is unchanged.

**How to adapt:** nothing in the configuration. Expect messages that were left on such channels to be handled once the
upgraded consumer runs: look at what waits there before you deploy, and remove what must not be handled any more. A
test asserting the order in which channels are polled with tenants mapped sees the new order.

### 2b. `#[MultiTenantConnection]` is replaced by `#[CurrentConnection]`

**Before:** a handler took the active tenant's connection with
`#[MultiTenantConnection] Connection $connection` (`Ecotone\Dbal\Attribute\MultiTenantConnection`). A
single-tenant application had no attribute for the connection Ecotone uses.

**Now:** `#[CurrentConnection] Connection $connection` (`Ecotone\Api\Dbal\Attribute\CurrentConnection`) injects the
connection the handled message runs on, for single-tenant and multi-tenant applications alike: with a
`MultiTenantConfiguration` it is the active tenant's connection. `#[MultiTenantConnection]` no longer exists.
`#[CurrentConnection]` alone does not require an Enterprise licence; `MultiTenantConfiguration` still does.

**How to adapt:** replace `#[MultiTenantConnection]` with `#[CurrentConnection]`. Without an argument it is the
connection messages are handled on: the active tenant's when the application has a `MultiTenantConfiguration`, whatever
reference name that configuration is registered under, and otherwise the connection `DbalConfiguration` opens
transactions on (`Ecotone\Api\Dbal\DbalConnectionFactory` unless `withDefaultConnectionReferenceNames()` names
another). Any other connection is taken by its reference name, `#[CurrentConnection('reporting')]`. Two cases are
refused at bootstrap for an attribute without a name: tenants registered under a reference name `DbalConfiguration`
does not open transactions on, and a `DbalConfiguration` naming several connections without tenants. The argument is named `connectionReferenceName`, where `#[MultiTenantConnection]`
named it `referenceName`.

### 2c. `#[MultiTenantObjectManager]` is replaced by `#[CurrentConnectionObjectManager]`

**Before:** `#[MultiTenantObjectManager]` (`Ecotone\Dbal\Attribute\MultiTenantObjectManager`) injected the Doctrine
ObjectManager of the active tenant's connection. Without an argument it resolved the application's one
`MultiTenantConfiguration`, whatever reference name that configuration was registered under. Its argument was named
`referenceName`.

**Now:** `#[CurrentConnectionObjectManager]` (`Ecotone\Api\Dbal\Attribute\CurrentConnectionObjectManager`) injects the
ObjectManager of the connection the message is handled on: the active tenant's with `MultiTenantConfiguration`, and
also the connection of an application without tenants, when that connection is registered with Doctrine ORM
(`SymfonyConnectionReference::defaultManagerRegistry()`). It still requires an Enterprise licence. Without an argument
it follows the same rule as `#[CurrentConnection]` (§2b): the active tenant's ObjectManager when the application has a
`MultiTenantConfiguration`, otherwise the one of the connection `DbalConfiguration` opens transactions on. Its argument is named `connectionReferenceName`.

With Symfony's ManagerRegistry the ObjectManager is one for the process, so messages handled at once on coroutines
would share its unit of work: handle one message at a time with it. A connection registered as a service created
with `Ecotone\Api\Dbal\ManagerRegistryProvider::fromDsnAndConfig($dsn, $pathsToMapping)` gives every coroutine an
ObjectManager of its own, built from `$pathsToMapping` rather than from the `doctrine.orm` configuration of a Symfony
application. A connection that no entity manager of the registry uses is refused when the handler is
called.

**How to adapt:** replace the attribute name, and `referenceName:` with `connectionReferenceName:`.

## 3. Projections: v1 (Prooph-based) removed, `ProjectionV2` renamed to `Projection`

**Before:** Two projection systems coexisted: the Prooph-based v1 (`Ecotone\EventSourcing\Attribute\Projection`
with `fromStreams`/`fromCategories`/`fromAll`, `ProjectionManager`, `ProjectionRunningConfiguration`, the
`ecotone:es:*` console commands), and the new v2 (`Ecotone\Projecting\Attribute\ProjectionV2`). The
`FlowTestSupport` projection helpers — `initializeProjection()`, `resetProjection()`, `stopProjection()`,
`deleteProjection()`, `triggerProjection()` — served both: each drove a v2 projection when one had the name, and the v1
`ProjectionManager` otherwise.

**Now:** Only the new system exists and it is called `#[Projection]` (`Ecotone\Api\Projecting\Projection`). v1's
Prooph-based projection runtime, its lifecycle configuration classes and its `ecotone:es:*` console commands are
gone entirely. Projection state lives in the v2 state table (`ecotone_projection_state`), not the Prooph
`projections` table. The event *store* is a separate change — see §4, where Prooph goes away entirely.

**How to adapt:**

```php
// 1.x
#[Projection('order_list', fromStreams: Order::class)]
final class OrderListProjection { #[EventHandler] public function when(OrderPlaced $e): void {} }

// 2.0
#[Projection('order_list')]
#[FromAggregateStream(Order::class)]
final class OrderListProjection { #[EventHandler] public function when(OrderPlaced $e): void {} }
```

- Rename `#[ProjectionV2]` → `#[Projection]` (namespace `Ecotone\Api`, no `\Attribute\` segment — see §13).
- `fromStreams: Aggregate::class` → `#[FromAggregateStream(Aggregate::class)]`; `fromStreams: 'some_stream'` → one
  `#[FromStream('some_stream')]` per stream (repeatable). `#[FromStream]` pointing at an event-sourced aggregate class
  is rejected — see §4. `fromCategories: $x` → `#[FromAggregateStream($aggregateClass)]`
  when the category was actually one aggregate type's stream prefix (the common case); there is no direct
  replacement for reading unpartitioned, across all instances of an aggregate-per-stream aggregate — that needs
  `#[Partitioned]` and per-partition state instead. `fromAll` has **no replacement** — every projection must
  declare an explicit `#[FromStream]`/`#[FromAggregateStream]`, so a forgotten filter cannot silently scan the
  whole log.
- A name with a wildcard inside a projection (`#[EventHandler('order.*')]`) is refused at bootstrap, whatever its other
  handlers are. Type the handler on a union of the events, on an interface or a parent class they share, or on `object`;
  `#[EventHandler('*')]` alone still receives every event. Several handlers of one projection may take the same event
  when they fit it in different ways, such as `OrderPlaced` and `object`; two handlers for the event itself, or of the
  same type, are refused (§14).
- v1 capabilities with **no 2.0 replacement**: Prooph's `MetadataMatcher` filtering and configurable `GapDetection` retry schedule on
  projections — gap handling is built in; its two limits are set with `EventSourcingConfiguration::withGapTracking()`.
- Code that injected the v1 `ProjectionManager` gateway (`Ecotone\EventSourcing\ProjectionManager`) has no injectable
  replacement. The 2.0 projection manager and its registry are internal: they carry the projection's positions and
  gap list, which are the event store's bookkeeping, not an application concern. Use the sanctioned paths instead:
  - **reading a projection's state** — declare a gateway method with `#[ProjectionStateGateway]`
    (`Ecotone\Api\Projecting\ProjectionStateGateway`). It returns the state the projection's handlers keep through
    `#[ProjectionState]`, and nothing about positions:
    ```php
    interface OrderListStateGateway
    {
        #[ProjectionStateGateway('order_list')]
        public function fetchState(): OrderListState;
    }
    ```
    A partitioned projection takes the partition key as the method's argument.
    `#[ProjectionStateGateway]`'s second parameter was spelled `projectioManagerReference` in 1.x, and its getter
    `getProjectioManagerReference()`. Both are corrected, to `projectionManagerReference` and
    `getProjectionManagerReference()`, without an alias, so a 1.x attribute that passes the old spelling by name
    fails with PHP's `Unknown named parameter $projectioManagerReference`. The 1.x value named the v1
    `ProjectionManager`, which is gone; drop the argument.
  - **lifecycle** — the console commands: `ecotone:projection:init <name>` (or `--all`), `ecotone:projection:backfill
    <name>`, `ecotone:projection:rebuild <name>` and `ecotone:projection:delete <name>`, in place of v1's `init`,
    `reset`/`rebuild` and `delete` operations.
  - **running** — there is nothing to call. A projection runs whenever an event it handles is published:
    synchronously in the publishing process, or through its channel's consumer (`ecotone:run <channel>`) when the
    projection is `#[Asynchronous]`, or through `ecotone:run <endpointId>` when it is `#[Polling]` (open source on a
    global projection). To catch a
    projection up without a new event, backfill it. In a flow test, `FlowTestSupport::triggerProjection()` runs it.
- Replace `ProjectionRunningConfiguration` / `ProjectionSetupConfiguration` / `ProjectionLifeCycleConfiguration`
  with `#[Polling(endpointId:)]`, `#[Streaming]`, `#[Partitioned]`, `#[Asynchronous]` on the projection class.
  `ProjectionRunningConfiguration::createPolling('x')` becomes `#[Polling(endpointId: 'x')]` on a global projection,
  its direct replacement, and runs without a licence. One thing differs from 1.x: with the DBAL module, whose
  asynchronous endpoints run in a database transaction by default, a handler that fails is retried instantly up to 3
  times within the same `ecotone:run` (the instant retry default of [section 9](#9-changed-defaults)). A handler that fails
  once no longer fails the run, and a side effect it has outside the database can run up to 4 times for that event.
  When the retries run out the run fails, nothing of its batch is stored, and the next run projects those events once.
  `InstantRetryConfiguration::createWithDefaults()->withAsynchronousEndpointsRetry(false)` brings back the 1.x
  behaviour, where the first failure fails the run.
  `#[ProjectionInitialization]`/`#[ProjectionReset]`/`#[ProjectionDelete]` keep their names and move to
  `Ecotone\Api`.
- **Which of these need an Enterprise licence.** `#[Streaming]`, `#[Partitioned]`,
  `#[ProjectionDeployment]`, `#[ProjectionRebuild]` and an asynchronous `#[ProjectionBackfill]` are Enterprise, and a
  projection using any of them is refused at bootstrap without a licence (`LicensingException`). A global projection,
  synchronous, `#[Asynchronous]` or `#[Polling]`, is open core, and so are all four `ecotone:projection:init|backfill|rebuild|delete`
  commands — `ecotone:projection:rebuild` runs without a licence; `#[ProjectionRebuild]` only configures how a rebuild
  is batched and which channel runs it.
- Console: the `ecotone:es:*` commands are removed with no direct replacement for `reset-projection`,
  `trigger-projection` or `stop-projection`. The nearest v2 surface is `ecotone:projection:init|backfill|rebuild|delete`:
  `backfill` replays the stream into a projection from its current position, which is what `trigger-projection`
  did, and `rebuild` resets and replays it, which is what `reset-projection` did.
- `#[ProjectionState]` parameters must declare a default value (e.g. `array $state = []`, or
  `MyState $state = new MyState()`) — the framework passes `null` before a partition has any state, and a
  required, non-nullable parameter with no default cannot accept that.
- `EventStreamEmitter::emit()` and `linkTo()` are both open source, and behave the same with and without an
  Enterprise licence. **`emit()` writes to the stream the projection names with `#[EmitToStream]`**
  (`Ecotone\Api\EventSourcing\EmitToStream`), and to the default stream, `ecotone_event_stream`, when the projection has
  no such attribute:
  ```php
  #[Projection('order_list')]
  #[FromAggregateStream(Order::class)]
  #[EmitToStream('order_list_updates')]                              // a new stream
  final class OrderList { /* ... $eventStreamEmitter->emit([new OrderListUpdated($orderId)]); */ }

  #[EmitToStream('projection_order_list')]                          // the stream Ecotone 1.x emitted to, with
  // StreamConfiguration::createdByEcotone1('projection_order_list') returned from a #[ServiceContext] method
  ```
  Ecotone 1.x emitted to the stream `projection_<projection name>`, stored in the table
  `_<sha1('projection_<projection name>')>`. `StreamConfiguration::createdByEcotone1('projection_order_list')` keeps
  appending to that table under the same stream name, so the events 1.x emitted stay where they are and a projection
  reading the stream with `#[FromStream('projection_order_list')]` continues from its stored position. Take the name
  from the `real_stream_name` column of the `event_streams` table, not from the code. `#[EmitToStream]` also declares
  the stream: the database setup creates its table and `linkTo()` reaches it, with no `#[Stream]` beside it. The
  attribute names a stream or a legacy stream, never both and never neither, and belongs on a `#[Projection]` class
  only; every other usage is refused at bootstrap with the way out in the message.
- Tests: `FlowTestSupport::triggerProjection()`/`resetProjection()`/`initializeProjection()`/`deleteProjection()`
  now drive the projection directly and synchronously — there is no more queued/asynchronous delay
  before they take effect, so a test that relied on "nothing happens until the next `->run()`" needs to drop
  that intermediate `->run()` call. `initializeProjection()` drops its unused `$metadata` parameter.
  `stopProjection()` is removed with no replacement: stop a `#[Polling]` projection in a test by not calling
  `->run($endpointId)` again; a purely synchronous or async-channel projection has no "stop" concept to begin
  with. `deleteProjection()` no longer cascades into deleting a projection's `EventStreamEmitter`-emitted events,
  and `initializeProjection()` after a delete only recreates empty state — it does not replay history (use
  `resetProjection()` for that).
- **`FlowTestSupport::resetProjection()` replays, also for a projection that was `#[ProjectionV2]` in 1.x.**
  **Before:** for a v2 projection, `resetProjection()` deleted the projection and initialised it again, and stopped
  there: the projection was left empty until the next event or `triggerProjection()`. **Now:** it deletes, initialises
  and replays every event the projection reads, so the projection's handlers run again for each of them before the call
  returns. **How to adapt:** a test that reset a 1.x `#[ProjectionV2]` and asserted the read model was empty asserts
  the rebuilt read model instead; to see an empty projection, call `deleteProjection()` and `initializeProjection()`.
  A test that reset and then called `triggerProjection()` to rebuild can drop that second call.
- `EventSourcingConfiguration`'s projection-table-name and projection-manager-reference configuration are
  removed; only event-store-meaningful configuration remains.

### Projections partitioned by a tag's value: `#[FromTaggedStream]` (Enterprise)

**Before:** `#[Partitioned]` partitioned a projection only by aggregate: a projection over events a
`#[DecisionModel]` handler appends — events that belong to no aggregate — was refused with `Aggregate type must be
provided for projection X as partition header name is provided`, so it could only be global.

**Now:** `#[FromTaggedStream('concert')]` (`Ecotone\Api\Projecting\FromTaggedStream`) with `#[Partitioned]` keeps one
partition per value of the `concert` tag. A partition reads every event carrying that value, from whichever stream
appended it, in the tag's sequence order, and resumes from the last tag sequence it projected. A published event
reaches the partition named by its own `#[EventTag('concert')]` value; an array-valued tag reaches each of its values
once. `#[PartitionTagValue]` (`Ecotone\Api\Projecting\PartitionTagValue`) gives a handler, and the
`#[ProjectionReset]` a rebuild calls per partition, the value it runs for. Rebuild, backfill, `#[ProjectionState]` per
partition, `#[ProjectionStateGateway]` (its argument is the tag value) and Pulse's projection operations work as for
aggregate partitions, on the in-memory store and on DBAL (PostgreSQL, MySQL, MariaDB, SQLite), where the partitions
are the tag's distinct values in the tag index.

```php
#[Projection('concert_seats')]
#[FromTaggedStream('concert')]
#[Partitioned]
final class ConcertSeats
{
    #[EventHandler]
    public function whenReserved(SeatReserved $event, #[ProjectionState] array $state = []): array
    {
        $state['reserved'][] = $event->seatId;

        return $state;
    }

    #[ProjectionReset]
    public function reset(#[PartitionTagValue] string $concertId): void
    {
        // forget only this concert's rows: a rebuild resets and replays one concert at a time
    }
}
```

Refused at bootstrap, each naming the way out: `#[FromTaggedStream]` without `#[Partitioned]` (use `#[FromStream]`
for a global projection), with `#[Partitioned('header')]`, twice on one projection or beside `#[FromStream]`/
`#[FromAggregateStream]`, over a tag no event declares with `#[EventTag]`, over a filter-only tag
(`DynamicConsistencyBoundaryConfiguration::withFilterOnlyTags()` — its sequence is always 0, so it cannot position a
partition), with `#[Streaming]`, `#[Polling]` or `#[ProjectionDeployment(manualKickOff: true)]`, and without an
Enterprise licence (`LicensingException`).

The partitions read through `EventStore::loadByCriteria()`, which gained `EventCriteria::limit(int $count)`: a limited
criterion loads its first events in tag-sequence order and `afterTagSequence()` is its cursor. Events appended
together share their tag's sequence, so a page never splits them — it completes the last sequence it reaches and may
hold more than `$count` events. `limit()` is refused on an `or()` combination.

**How to adapt:** nothing changes for existing projections. A projection over decision-model events that worked around
the refusal with a global `#[FromStream]` and a per-concert read model can become `#[FromTaggedStream('concert')]`
`#[Partitioned]` and drop the bookkeeping.

## 4. Event Store: Ecotone owns the store, one event stream table by default

**Before:** `ecotone/pdo-event-sourcing` wrapped `prooph/pdo-event-store`. Every stream name was hashed into its own
physical table (`_<sha1(streamName)>`), and an `event_streams` catalogue table mapped stream name → table. Four
persistence strategies existed (`simple`, `single`, `aggregate`, `partition`), selected on `EventSourcingConfiguration`.
Tables were created at runtime, during the first message that touched a stream.

**Now:** Ecotone ships its own DBAL-backed event store. There is one layout, and **a stream name is the name of its
table**. Aggregates that do not say otherwise all write to a single table, `ecotone_event_stream`, ordered by a global
`no` sequence. There is no `event_streams` catalogue and no sha1 hashing. `Prooph\*` classes are no longer available and
`prooph/pdo-event-store` (with `prooph/event-store` and `prooph/common`) is no longer a dependency.

Tags, `AppendCondition` and Dynamic Consistency Boundary querying are built on top of this layout — see the DCB
subsection below.

**How to adapt:**

- `composer require ramsey/uuid` if your application uses it. It came in through `prooph/common`, and
  `ecotone/pdo-event-sourcing` no longer installs it: the event store generates its ids with `symfony/uid`.
- Delete `withSingleStreamPersistenceStrategy()`, `withPartitionStreamPersistenceStrategy()`,
  `withStreamPerAggregatePersistenceStrategy()`, `withSimpleStreamPersistenceStrategy()`, `withPersistenceStrategyFor()`
  and `withCustomPersistenceStrategy()`. They are gone; the single-table layout is the only one.
- `#[Stream]` (`Ecotone\Api\EventSourcing\Stream`) carries the name of the stream, as on 1.x. Where the stream is stored
  is configured once, with `StreamConfiguration` (`Ecotone\Api\EventSourcing\StreamConfiguration`):

  ```php
  #[EventSourcingAggregate]
  #[Stream('orders_stream')]
  final class Order { /* ... */ }

  #[ServiceContext]
  public function ordersStream(): StreamConfiguration
  {
      return StreamConfiguration::create('orders_stream')->withConnection('orders_connection');
  }
  ```

  The name of the stream is also the name of its table. A stream without a configuration is on the connection of the
  default stream, and needs none. Aggregates with no `#[Stream]` use the default stream, `ecotone_event_stream`, which
  `StreamConfiguration::forDefault(connection, tableName)` moves to another connection or table.
- **Keeping your 1.x data where it is.** A 1.x stream lives in `_<sha1(streamName)>`, where the stream name was your
  `#[Stream]` value or, if you had none, the aggregate class name. Keep that name and say that 1.x created the stream, and
  nothing has to move:

  ```php
  #[EventSourcingAggregate]
  #[Stream('App\Domain\Order')]
  final class Order { /* ... */ }

  #[ServiceContext]
  public function orderStream(): StreamConfiguration
  {
      return StreamConfiguration::createdByEcotone1('App\Domain\Order');   // reads and appends to _<sha1('App\Domain\Order')>
  }
  ```

  The legacy table keeps its 1.x schema — Ecotone writes the same five columns (`event_id`, `event_name`, `payload`,
  `metadata`, `created_at`) — so there is no migration, no downtime and no new command to run, except for the `simple`
  layout on MySQL and MariaDB (below). Once every stream is
  addressed, the orphaned `event_streams` catalogue table can be dropped by hand; nothing reads it any more.
  Use `createdByEcotone1()` rather than naming the table (`#[Stream('_a94a8fe5ccb19ba61c4c0873d391e987982fbbd3')]`):
  a projection's stored position is kept under the stream name, so a global 1.x `#[ProjectionV2]` continues where it
  stopped only when the stream keeps its 1.x name. Under any other name it finds no position and replays the whole
  stream into the read model it already filled.
- **If you were on the `aggregate` (stream-per-aggregate) layout,** there is one table per aggregate *instance*
  (`_sha1('Order-123')`). No attribute can address those. Copy their rows into one table — the column layout is
  unchanged, so `INSERT INTO ecotone_event_stream (event_id, event_name, payload, metadata, created_at) SELECT
  event_id, event_name, payload, metadata, created_at FROM "_sha1(...)" ORDER BY no` per table, ordered by original
  `created_at` across tables — and then leave the aggregate on the default stream.
- **If you were on `simple`,** events without aggregate metadata are still accepted: in the new schema
  `aggregate_id`/`aggregate_type`/`aggregate_version` are nullable, so one table serves both aggregate events and
  `EventStreamEmitter` events. `aggregate_id` widened from `CHAR(36)` to `VARCHAR(150)`, so non-UUID aggregate
  identifiers are no longer a hazard on MySQL/MariaDB.
  **On MySQL and MariaDB a 1.x `simple` table needs columns before an aggregate can be loaded from it**: 2.0 selects by
  the generated `aggregate_*` columns, which that layout did not have, and fails with `Unknown column 'aggregate_type'`.
  `ecotone:migration:database:setup --missing --sql` gives the statement for every stream an aggregate is stored in. It only adds,
  so run it while still on 1.x:

  ```sql
  ALTER TABLE `_<sha1>`
      ADD COLUMN aggregate_version INT(11) UNSIGNED GENERATED ALWAYS AS (JSON_EXTRACT(metadata, '$._aggregate_version')) STORED,
      ADD COLUMN aggregate_id VARCHAR(150) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin GENERATED ALWAYS AS (JSON_UNQUOTE(JSON_EXTRACT(metadata, '$._aggregate_id'))) STORED,
      ADD COLUMN aggregate_type VARCHAR(150) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin GENERATED ALWAYS AS (JSON_UNQUOTE(JSON_EXTRACT(metadata, '$._aggregate_type'))) STORED,
      ADD UNIQUE KEY ix_unique_event (aggregate_type, aggregate_id, aggregate_version),
      ADD KEY ix_aggregate_no (aggregate_type, aggregate_id, no);
  ```

  It rebuilds the table and blocks writes meanwhile; for a large table use `gh-ost` or `pt-online-schema-change`.
  `simple` never refused two events of one aggregate with the same version, so look for them first: the statement fails
  on such a pair and changes nothing. A table created by your own persistence strategy (`withCustomPersistenceStrategy()`) needs the five columns
  above, and on MySQL and MariaDB these three as well.
- **Projections.** `#[FromStream]` is only needed when the stream is not the default one. Pointing it at an
  event-sourced aggregate class is now a configuration error:

  ```php
  #[Projection('order_list')]
  #[FromStream(Order::class)]         // 1.x / early 2.0 — now throws
  #[FromAggregateStream(Order::class)] // 2.0 — resolves the aggregate's stream and filters by aggregate type
  ```

  This matters because several aggregates now share one table: without the aggregate-type filter a projection would
  see everybody's events. `#[FromAggregateStream]` supplies it; `#[FromStream('name', aggregateType: ...)]` is the
  explicit form.
- **Appending an aggregate-less event that a `#[Partitioned]`/aggregate-scoped projection subscribes to is now a
  configuration error.** Such a projection reads its stream filtered by aggregate type, so it would silently never
  see an event recorded without aggregate metadata (e.g. via `EventStore::appendTo()` directly, or a DCB decision
  model). `appendTo()` now throws `ConfigurationException` naming the projection and event; fix it by giving the
  event an aggregate, by appending it to a stream of its own, by typing the handlers on concrete events that do not
  include it, or by having a global projection with `#[FromStream]` and no `aggregateType` handle it instead.
- **`EventStreamEmitter`.** `emit()` writes to the stream the projection names with `#[EmitToStream]`, defaulting to
  `ecotone_event_stream`, with and without an Enterprise licence; it no longer invents a `projection_<name>` stream.
  A projection that emitted on 1.x keeps its stream with `#[EmitToStream('projection_<name>')]` and
  `StreamConfiguration::createdByEcotone1('projection_<name>')` (§3). `linkTo($streamName, ...)` still takes an explicit
  target, but the stream must be declared by a `#[Stream]`, an `#[EmitToStream]` or a `StreamConfiguration` somewhere — an unknown name is a configuration error instead of a table created
  behind your back. `emit()` is for projections only: called from any other handler it throws
  `ConfigurationException` naming `linkTo()` as the way to write events from there.
- **Tables are declared, not discovered.** Every stream table — including one that `StreamConfiguration` puts on
  another connection — is registered with `ecotone:migration:database:setup` under the `event_stream` feature,
  grouped by the connection it lives on; see §8 for the `--connection` option and how the missing-table error names the
  right connection and command. Nothing creates a missing stream table on first write any more, on any engine (§8);
  an `EcotoneLite` flow test's bootstrap sets the tables up on whichever connection each stream is declared for.
- `EventStreamingChannelAdapter::create(fromStream: ...)` takes a stream name, not an aggregate class; pass
  `aggregateType:` to filter.
- **`EventStore` gains two methods and a parameter.**
  **Before:** `EventStore::appendTo(string $streamName, array $streamEvents): void` took no condition, and `load()`
  read a stream: 1.x's `EventStore` had no method that loads one aggregate's events or loads and appends by tag. (Pre-release 2.0
  builds had both, behind two separate interfaces — `Ecotone\EventSourcing\EventStore\AggregateEventStore` and, Enterprise
  only, `Ecotone\Api\EventSourcing\TaggedEventStore`; 1.x had neither.) **Now:** both are methods of `EventStore`
  itself:

  ```php
  interface EventStore
  {
      public function appendTo(string $streamName, array $streamEvents, ?AppendCondition $appendCondition = null): void;
      public function delete(string $streamName): void;
      public function hasStream(string $streamName): bool;
      public function load(string $streamName, int $fromNumber = 1, ?int $count = null, ?MetadataMatcher $metadataMatcher = null, bool $deserialize = true): iterable;
      public function loadAggregateEvents(string $streamName, ?string $aggregateType, string $aggregateId, int $fromVersion = 1, ?int $count = null, array $eventNames = [], bool $deserialize = true): iterable;
      public function loadByCriteria(EventCriteria $criteria): LoadedEvents;
  }
  ```

  `appendTo()` gains a third, optional `?AppendCondition $appendCondition = null` parameter — every existing call
  site without a third argument is unaffected. `loadByCriteria()` takes a single `EventCriteria` rather than a
  variadic list — an OR of several criteria is now expressed on `EventCriteria` itself via `->or()` (see below), so
  the method stays reachable through the `EventStore` *gateway*, which has no support for variadic parameters.
  **How to adapt a custom `EventStore` implementation:** add `loadAggregateEvents()` and `loadByCriteria()` (delegate
  to your existing aggregate-loading and tag-index code, or throw if you don't support tags), and widen
  `appendTo()`'s signature with the new optional parameter. Code written against a pre-release 2.0 build replaces
  `Ecotone\EventSourcing\EventStore\AggregateEventStore` type-hints with plain `EventStore` — the method moved, the
  type did not gain a second interface to intersect. Replace `Ecotone\Api\EventSourcing\TaggedEventStore` the same
  way: `$taggedEventStore->load($criteria)` becomes `$eventStore->loadByCriteria($criteria)`,
  `$taggedEventStore->appendTo(...)` becomes `$eventStore->appendTo(...)` unchanged. `TaggedEventStore` and
  `AggregateEventStore` are deleted, along with their `Dbal`/`InMemory` adapter classes — there is one store, one
  interface.
- **`AppendCondition` now expresses an aggregate's optimistic-lock expectation too, not only tags — and the
  append path is licence-split.** **Before:** an aggregate save's concurrency check was purely the
  `(aggregate_type, aggregate_id, aggregate_version)` unique index; `AppendCondition` only ever carried tag
  expectations (Enterprise). **Now:** `AppendCondition::forAggregate(string $aggregateType, string $aggregateId, int
  $expectedVersion)` builds a condition from the version an aggregate was loaded at (`0` for a new one); a condition
  can carry an aggregate part, a tag part, both (via `mergeWith()`), or neither. `EventSourcingRepository::save()`
  (Pdo) and `InMemoryEventSourcedRepository::save()` now build this condition themselves and pass it to
  `appendTo()` — the unique index is still what actually enforces it on PostgreSQL/MySQL/MariaDB/SQLite, and
  `InMemoryEventStore` gained an explicit version comparison it did not have before (previously an in-memory
  aggregate save never raised `ConcurrencyException` at all). Internally, appending now goes through an **append
  strategy**, chosen once at bootstrap: the open-core strategy (`licence Apache-2.0`, what runs whenever
  `DynamicConsistencyBoundaryConfiguration` is not registered) handles the aggregate part only and rejects a
  hand-built condition carrying a tag part with the "Dynamic Consistency Boundary is disabled" `ConfigurationException`;
  the Enterprise strategy (chosen when the extension object is registered) handles the tag part (the counters-first
  protocol) and delegates the aggregate-only case to the open-core strategy. **How to adapt:** nothing, unless you called `AppendCondition`'s constructor-adjacent
  factories directly — `empty()` and `fromCapturedVersions()` are unchanged, `forAggregate()` is additive. Without
  the extension object, the DBAL append path stays byte-for-byte today's single `INSERT` — the aggregate
  condition costs nothing beyond the unique index that was already there.
- **The write-lock option is gone.** `EventSourcingConfiguration::withWriteLockStrategy(bool)` and
  `isWriteLockStrategyEnabled()` are removed. **Before:** an opt-in advisory lock (Postgres) / `GET_LOCK` (MySQL) held
  around the insert, meant to shrink the window for gaps in `no`. **Now:** it is gone outright — concurrency was
  always the `(aggregate_type, aggregate_id, aggregate_version)` unique index, not the lock, and `GapAwarePosition`
  already tolerates the gaps the lock used to shrink. It defaulted to off, so most applications see no behaviour
  change; delete any call to `withWriteLockStrategy()`.
- **`EventSourcingConfiguration::withEventStreamTableName()` is gone.** **Before:** it named Prooph's stream catalogue,
  default `event_streams` — the registry of which streams exist, not where any event was stored. **Now:** there is no
  catalogue. **How to adapt:** delete the call; the catalogue is no longer read and can be dropped by hand. The table of
  the default stream — every aggregate with no `#[Stream]`, `FlowTestSupport::withEvents()`, projections of the default
  stream — is `ecotone_event_stream`. Only to store its events in another table, return
  `StreamConfiguration::forDefault(tableName: '<table>')` from a `#[ServiceContext]` method. Do not pass the name of the
  catalogue there: every aggregate's events would go into the catalogue's table.
- **`EventStore::create()` is removed.** **Before:** `create(string $streamName, array $streamEvents = [], array $streamMetadata = [])`
  opened a stream, created its table if it was missing, and appended any events given. **Now:** the method is gone from
  the interface and from every implementation. Stream tables are created by `ecotone:migration:database:setup`
  (or the flow-test bootstrap, §8), not on the message path, so there was nothing left for
  `create()` to do that `appendTo()` does not: `appendTo()` opens the stream it writes to. The `streamMetadata`
  argument went with it — nothing read stream-level metadata back. **How to adapt:** delete a bare
  `$eventStore->create($streamName)` outright, and replace `create($streamName, $events)` with
  `appendTo($streamName, $events)`. If you relied on `create()` to make the table, run
  `ecotone:migration:database:setup --initialize` (or the equivalent for your integration, §8). An *empty* stream
  comes from setup alone: `hasStream()` answers whether the stream's table exists, so a declared stream the setup
  created exists, empty, before its first event, and a stream nothing declares never exists (§8).
- **SQLite is now a supported event store engine**, alongside PostgreSQL, MySQL and MariaDB — nothing to adapt, it is
  additive. **`ecotone:event-store:backfill-tags` on SQLite needs `RETURNING`, added in SQLite 3.35 (2021-03).** The
  backfill's counter bump reads the new version back via `... RETURNING version` on every engine that supports it; an
  older bundled `libsqlite3` (PHP's own SQLite extension, not a system package) raises a plain SQL syntax error rather
  than a named exception — check `SQLite3::libversion()` / `PDO::sqliteVersion` against 3.35 before running the
  backfill on SQLite. Appends and decision models do not use `RETURNING`.
- Internal, nothing to adapt: the "licence BSD-3-Clause / code comes from prooph/pdo-event-store" headers are gone
  from the schema and store classes — the DDL is Ecotone's own now. `EventSourcingRepository::findBy()` and the
  partitioned-projection aggregate stream source no longer build a `MetadataMatcher` internally; they call
  `EventStore::loadAggregateEvents()` instead (see above — folded in from the now-deleted `AggregateEventStore`).
  `MetadataMatcher`, `FieldType` and `Operator` are unchanged and still public, now under `Ecotone\Api\EventSourcing`
  (§13d) — `EventStore::load()`'s signature did not change. `EventSourcingRepository::save()` builds the aggregate's `AppendCondition` from
  `versionBeforeHandling`, merges in any decision model's condition found on the save metadata, and passes the
  result to the event store's `appendTo()`, the same seam `InMemoryEventSourcedRepository` already used — this is
  what makes a `#[DecisionModel]` injected into an `#[EventSourcingAggregate]` command handler (§4's DCB subsection)
  actually enforce its condition against PostgreSQL/MySQL/MariaDB/SQLite, not only against `InMemoryEventStore`.
  `InMemoryEventStore` and `DbalEventStore` no longer default their `AppendStrategy`/tag-collaborator/
  `ProjectionInvariantGuard` constructor arguments to `null`, and `InMemoryEventSourcedRepository` no longer takes an
  optional `EventStore` — a repository backed by one is `EventStoreEventSourcedRepository` instead; only code that
  constructed these directly (bootstrap wiring does it for you) needs to pass the collaborator explicitly.

**Schema of `ecotone_event_stream`** (PostgreSQL; MySQL/MariaDB use generated columns for the three aggregate fields;
SQLite uses expression indexes over `json_extract(metadata, '$._aggregate_type')` and friends, with no
`AUTOINCREMENT` on `no`):

```sql
CREATE TABLE ecotone_event_stream (
    no BIGSERIAL,
    event_id UUID NOT NULL,
    event_name VARCHAR(255) NOT NULL,
    payload JSON NOT NULL,
    metadata JSONB NOT NULL,
    created_at TIMESTAMP(6) NOT NULL,
    PRIMARY KEY (no),
    UNIQUE (event_id)
);
CREATE UNIQUE INDEX ... ON ecotone_event_stream
    ((metadata->>'_aggregate_type'), (metadata->>'_aggregate_id'), (metadata->>'_aggregate_version'));
CREATE INDEX ... ON ecotone_event_stream
    ((metadata->>'_aggregate_type'), (metadata->>'_aggregate_id'), no);
```

The unique index is what enforces optimistic concurrency; rows without aggregate metadata do not collide because NULLs
are distinct on all three engines.

### Dynamic Consistency Boundary (DCB) — decision models, Enterprise

**Before:** No cross-aggregate consistency mechanism existed; enforcing an invariant that spans more than one
aggregate instance (a coupon redemption limit, a unique username) meant either a saga with compensating actions or a
pessimistic lock outside Ecotone's control.

**Enabling.** DCB is off until you register its extension object. Without it Ecotone behaves exactly as a
1.x application with `#[EventTag]` unknown to it:

```php
use Ecotone\Api\Attribute\ServiceContext;
use Ecotone\Api\EventSourcing\DynamicConsistencyBoundaryConfiguration;

#[ServiceContext]
public function dynamicConsistencyBoundary(): DynamicConsistencyBoundaryConfiguration
{
    return DynamicConsistencyBoundaryConfiguration::createWithDefaults();
}
```

- **Registered:** everything below. Registering it without an Enterprise licence is a `LicensingException` at
  bootstrap, before any message is handled. It is also where DCB is configured: every option is a `with*` method on
  this one object (today: `withFilterOnlyTags()`, below).
- **Not registered:** a `#[DecisionModel]` class, a `#[DecisionBoundary]` method, or a handler injecting a decision
  model is a `ConfigurationException` at bootstrap ("Dynamic Consistency Boundary is disabled. Register
  DynamicConsistencyBoundaryConfiguration::createWithDefaults() as an extension object (#[ServiceContext]) to enable
  decision models, event tags and append conditions."). `EventStore::loadByCriteria()`, `appendTo()` with a
  tag-bearing `AppendCondition`, `ecotone:event-store:backfill-tags` and `ecotone:event-store:verify-schema` throw the
  same exception at runtime. Events carrying `#[EventTag]` are stored as plain rows — a single `INSERT`, no tag
  tables, no counters — and load by stream or aggregate as usual; the `event_tags` setup feature is not listed and
  no tag table is created or verified.

**What an append does to each counter.** An append changes a tag's counter only when other readers' boundaries
could see the difference — when one of its events carries that tag — and checks everything else it was given:

- a tag in the append condition that an appended event carries is **bumped guarded**: `UPDATE ... SET version =
  version + 1 WHERE version = :captured`, failing the append if the tag moved since it was read;
- an entry of the append condition that no appended event carries — an aggregate fetched read-only with `#[Fetch]`,
  a decision model's or boundary's tag the decision's events do not carry — is **checked, never bumped**: the append
  fails if it moved. The check is a guarded no-op write, `UPDATE ... SET version = version WHERE version =
  :captured`, and zero rows affected fails the append. MySQL and MariaDB count changed rows rather than matched ones
  unless the client sets `MYSQL_ATTR_FOUND_ROWS`, which belongs to your connection, so there the check is a guarded
  `version + 1` followed by a guarded `version - 1` in the same transaction: the committed version never moves, and
  no other connection sees the intermediate value. No pessimistic lock statement is used. A save of a fetched aggregate that committed first fails the decision; one that
  holds the row makes the decision wait and then fail; one that arrives later waits for the decision to commit and
  then succeeds. Two decisions checking the same counter wait for each other's commit and both succeed;
- a tag an appended event carries that is **not** in the append condition is **incremented** unconditionally
  (`version = version + 1`, no captured version): two appends with disjoint boundaries whose events share a tag
  value both commit, and a decision scoped by that tag that read before them still conflicts.

The counter of an aggregate an append saves, and of an instance a `#[DecisionModel(aggregate:)]` decides over, is
bumped guarded like a captured tag. The third rule applies only to an append whose condition carries tag entries — a
decision-model handler's append, or `appendTo()` with a condition from `loadByCriteria()`. **The exception: an append
without a tag condition — an `#[EventSourcingAggregate]` save, or `appendTo()` with no condition — keeps guarding the
tags its events carry,** as below.

**Aggregate saves are guarded on their tags.** With DCB enabled, an append without a tag condition — an
`#[EventSourcingAggregate]` save with no decision model injected, or `appendTo()` with no condition — captures each
tag its events carry with a consistent `SELECT` inside the transaction and bumps it with the guarded `UPDATE ... WHERE
version = :captured`. On `REPEATABLE READ` (InnoDB) the captured version is the one the transaction's snapshot saw when the
aggregate was loaded, so a competing commit made after the load fails the save with
`DecisionModelConcurrencyException` (a retry then sees it); on `READ COMMITTED` (the PostgreSQL default) the capture
is current. An explicit `AppendCondition`/decision-model version always wins over the captured one for the same tag.
Outside the third rule above, a counter is never bumped blindly, except by `backfill-tags`.

**Aggregates are inside the boundary.** With DCB enabled, every aggregate class — `#[EventSourcingAggregate]` and
state-based `#[Aggregate]` alike; `#[Saga]` and `#[EventSourcingSaga]` are process managers and are exempt — keeps
one counter per instance in `ecotone_tag_versions`: tag name `aggregate_<AggregateType>`, tag value the aggregate's
identifier. For an event-sourced aggregate that is the string the stream's `aggregate_id` column stores. For a
state-based aggregate with several identifiers it is a JSON object of all of them in the order the class declares them;
an event-sourced aggregate has exactly one (§14, *An aggregate with several identifiers is stored under all of them*). Every save of the aggregate bumps it with the same guarded `UPDATE` a tag uses. The counter is never indexed:
`loadByCriteria()` on it returns no events, only its captured version, and the aggregate is still loaded from its
own stream or repository, snapshots included.

- **`#[AggregateType]` is required on every aggregate** once DCB is registered — a bootstrap
  `ConfigurationException` names the class otherwise. For an event-sourced aggregate with existing history, declare
  the type its stream already stores (the fully qualified class name unless you declared one), or its history no
  longer loads. `aggregate_<AggregateType>` must fit the 100-character `tag_name` column (a longer type is a
  bootstrap error pointing at a shorter `#[AggregateType]`), and no `#[EventTag]` may be named like an aggregate's
  counter tag. Not registered: nothing changes — no requirement, no counters, a single `INSERT`.
- **Event-sourced saves** bump the counter in the same sorted pass as the events' tags; the stream's unique index on
  `(aggregate_type, aggregate_id, aggregate_version)` stays the aggregate's own guard for its own events. Two
  concurrent saves of the *same* aggregate therefore usually fail on that index, as a plain `ConcurrencyException`
  with the database's message; on `REPEATABLE READ` (InnoDB) the counter catches it first and the message names the
  aggregate.
- **State-based aggregates get an optimistic lock — new behaviour.** The counter is captured before the repository's
  `findBy()` and bumped guarded before the repository's `save()`. Two concurrent commands on one instance, which
  used to end in a silent last-write-wins, now let one succeed and fail the other with
  `DecisionModelConcurrencyException` — configure retry (below). The aggregate's own `#[Version]` property is not
  used for this counter; on a document-store aggregate it is a separate check of its own (see "`DocumentStore` writes
  name the version they replace" in §14). The repository must write on the event store's connection so the counter
  and the aggregate commit together: a Dbal document-store or Doctrine ORM repository on another connection is a
  bootstrap `ConfigurationException`; for a repository Ecotone cannot inspect (your own, Eloquent, Tempest) this is
  your responsibility.
- **Opting a state-based aggregate out of the new lock.** If callers of a particular state-based aggregate rely on
  last write wins, name it and it keeps no counter at all — nothing captured at `findBy()`, nothing bumped at
  `save()`, exactly the 1.x behaviour:

  ```php
  return DynamicConsistencyBoundaryConfiguration::createWithDefaults()
      ->withoutCounterTagFor([ImportedContact::class, LegacyBasket::class]);
  ```

  It still declares `#[AggregateType]`, because that is the name its counter tag would carry and the exclusion can be
  lifted later. Fetching an excluded aggregate into a decision-model handler is a bootstrap `ConfigurationException`:
  the decision would rest on state nothing guards. A `#[DecisionBoundary]` whose criteria name only excluded
  aggregates is refused the same way, when it is evaluated rather than at bootstrap, because the criteria are built
  at runtime; mixing in a counted tag or an aggregate outside the opt-out is allowed and guards on those.
  Early 2.0 builds called this `withoutOptimisticLockFor()`; the name promised more than it did, so it is now
  `withoutCounterTagFor()` and the old name is gone — rename the call, the arguments are the same. The bootstrap
  refusals below name `withoutCounterTagFor()` too.
  **`withoutCounterTagFor()` switches off the counter tag only.** A document-store aggregate that also declares
  `#[Version]` is still version-checked by its repository: when both are present, `#[Version]` wins and a stale save
  fails with a `ConcurrencyException`. Remove `#[Version]` from the aggregate to get last write wins.
  Naming an `#[EventSourcingAggregate]` is a bootstrap error too —
  its stream's own version check is its lock and cannot be switched off — and so is naming a saga or a class that is
  no aggregate at all.
- **Transactions are mandatory for every aggregate save**, not only for tagged ones — see "Transactions are
  required" below. `#[WithoutDatabaseTransaction]` on an aggregate's command or event handler is a bootstrap
  `ConfigurationException`.
- **`#[Fetch]` in a decision-model handler.** A handler that injects a decision model or declares a
  `#[DecisionBoundary]` captures the counter of every aggregate it fetches with `#[Fetch]`, before invocation and in
  the same read as its models, and appends its events only if none of those aggregates was saved meanwhile. The
  append **checks** a fetched aggregate's counter and never bumps it ("What an append does to each counter" above).
  So decisions that only fetch the same aggregate (twelve `HoldSeat` decisions on
  different seats of one `Concert`) never fail each other — each waits for the one before it to commit, then
  commits — while a save of the fetched
  aggregate still conflicts: before the decision's append it fails the decision ("Concert c-1 changed since it was
  loaded ... another transaction saved it"), after it the save waits for the decision to commit. Early 2.0 builds
  bumped every fetched counter, so such decisions serialized on the aggregate and failed with a conflict blaming a
  save that never happened. A fetched aggregate that does not exist yet is captured at version 0, so deciding on its
  absence is safe and a concurrent creation conflicts; a `#[Fetch]` expression that resolves to no identifier
  contributes nothing. A `#[Fetch]` handler that is not a
  decision-model handler behaves exactly as before. A boundary made only of an aggregate is written with
  `EventCriteria::aggregate(Wallet::class, $command->walletId)` — a leaf that captures the counter and matches no
  events. Fetching a saga into a decision-model handler is a bootstrap `ConfigurationException`.
- **A decision model can be backed by an event-sourced aggregate.** `#[DecisionModel(aggregate: Wallet::class)]`
  scopes the model by one instance of `Wallet`: its events, of the types the model handles, are read from `Wallet`'s
  own stream by the stream's own `(aggregate_type, aggregate_id, no)` index, in `aggregate_version` order, with the
  event-name filter pushed into SQL. The boundary is the aggregate's counter tag, which already exists and is already
  bumped by every save, captured in the same read as the handler's other models and guarded on the append — and,
  unlike a `#[Fetch]`ed aggregate's counter, bumped by the decision's append too, so two decisions over one instance
  conflict just as two saves of it do. The
  aggregate's events need **no `#[EventTag]`**, and nothing is indexed, backfilled, migrated or configured:

  ```php
  #[DecisionModel(aggregate: Wallet::class)]
  final class WalletBalance
  {
      private int $balance = 0;

      #[Apply] public function credited(WalletCredited $e): void { $this->balance += $e->amount; }
      #[Apply] public function debited(WalletDebited $e): void   { $this->balance -= $e->amount; }

      public function canCover(int $amount): bool { return $this->balance >= $amount; }
  }

  #[CommandHandler]
  public function payOut(RequestPayout $command, WalletBalance $wallet, PayoutsToday $today): array { /* ... */ }
  ```

  The aggregate id comes from the message by the same convention tag values use — a property named like the
  aggregate's `#[Identifier]` (`walletId`, `walletIdId` or `walletId_id` for `#[Identifier] private string $walletId`)
  — or from `#[Fetch]`, which is what you need to inject the same model class twice
  (`#[Fetch('payload.fromWalletId')]`) or to name the identifier explicitly
  (`#[Fetch("{'walletId': payload.sourceWalletId}")]`). A nullable parameter whose identifier does not resolve
  receives `null`, contributes nothing to the boundary, and the handler still appends. An aggregate with no events
  folds from nothing and is captured at 0, so deciding on its absence is safe and a concurrent creation conflicts.
  Two models backed by the same instance share one read of its stream.

  Checked at bootstrap: `aggregate:` and `tags:` are exclusive; the named class must be an `#[EventSourcingAggregate]`
  (a state-based `#[Aggregate]` records no events — fetch it with `#[Fetch]` instead; a saga is outside the
  boundary); every event the model handles must be recorded by that aggregate; the identifier must resolve from a
  concrete message class; and the aggregate's stream must be on the handler's connection.

  A save of the aggregate recording an event type the model ignores still bumps the counter and still invalidates the
  decision — conservative, and at most a retry. And a model cannot span an aggregate's events *and* tagged events:
  if you need one aggregate's event inside a model shared with other events, put `#[EventTag]` on that event and
  scope the model by tag names as usual.
- **Fetched aggregates are read-only.** In a decision-model handler, an event-sourced aggregate fetched with
  `#[Fetch]` that has recorded events when the handler returns throws ("fetched aggregates are read-only") and nothing
  is appended — those events were silently dropped before. Send a command to the aggregate instead. Outside
  decision-model handlers `#[Fetch]` is unchanged.
- **Conflicts name the aggregate and what moved it**: "Wallet w-1 changed since it was loaded (...): another
  transaction saved it or appended a #[DecisionModel(aggregate:)] decision over it, ...", still a
  `DecisionModelConcurrencyException`. A tag conflict says "another transaction appended an event carrying it".
- **A tag conflict names what was being decided.** The batch loader knows which decision model, or which
  `#[DecisionBoundary]` method, each captured tag belongs to, so the message says so:
  `Concurrent append conflict on tag username:ada (expected version 0, moved since it was read) while deciding
  App\Registration\UsernameAvailability. The tag moved after it was read: ... Otherwise retry the command: ...`. Several models sharing the
  conflicting tag are listed comma-separated; a handler with only a boundary is named as
  `while deciding App\Registration\Usernames::boundary`. An aggregate counter conflict keeps its own wording
  ("Wallet w-1 changed since it was loaded at change 3") and names no model. Neither names the version it moved to: a
  guarded write that misses does not report the row it found, and on InnoDB `REPEATABLE READ` a plain read returns
  the transaction's snapshot, so the number would be wrong on MySQL/MariaDB — every engine and the in-memory store
  print the same message. The exception also exposes the conflict as data —
  `conflictingTagName()`, `conflictingTagValue()`, `expectedVersion()`, `decidedBy()` — so you
  can turn it into a business answer without parsing the message.
- **A `#[Fetch]` expression that fails names where it is written.** A syntax error, an unknown `reference()`, a
  mapper that throws, or a result that does not fit the model throws `ExpressionEvaluationException` naming the
  attribute, the parameter, the handler method, the expression and what it returned — see §14, "Expression failures
  name their place". Bootstrap guards keep throwing `ConfigurationException`.
- **No backfill.** A missing counter row is version 0, and the guarded path for 0 is an insert that conflicts when
  someone else inserted first, so an aggregate with years of history is guarded from its first save after the
  upgrade. The one operator rule: during a rolling deploy, nodes still on the previous release save aggregates without
  bumping — deploy to every node before relying on the boundary. `ecotone:migration:database:setup` now lists the
  `event_tags` feature whenever DCB is registered and the application has an aggregate, even without any
  `#[EventTag]`.
- **Flow testing:** an event-sourced aggregate declaring `#[AggregateType]` is now reloaded correctly by
  `EcotoneLite::bootstrapFlowTesting()` (it used to be looked up by class name and not found).

**Now:** Events tagged with `#[EventTag]` are indexed by tag, and small reusable **decision model** classes — folded
on demand from the events matching a tag, like an aggregate but keyed by tag instead of identity — can be injected
into `#[CommandHandler]`/`#[EventHandler]`/`#[QueryHandler]` methods, on service classes and
`#[EventSourcingAggregate]`s alike. All of a handler's injected models load in one batched
`EventCriteria::or()`-combined read — a handler with three models costs the same read-side statements as one, not
three separate round trips. The framework captures every injected model's tag version before folding it, and
appends the handler's returned events only if none of those versions moved since — a
`DecisionModelConcurrencyException` (extends `ConcurrencyException`) otherwise. This is entirely additive: an
application that does not register `DynamicConsistencyBoundaryConfiguration` sees no behaviour change, no new
tables, and the append path stays today's single `INSERT`.

**Retry — read this before using decision models.** A `DecisionModelConcurrencyException` always means *the command
should run again*. The command bus retries it by default when `DbalConfiguration` runs the command bus in a database
transaction (its default, see [§9](#9-changed-defaults)); without one, configure retry explicitly:

```php
#[ServiceContext]
public function retry(): InstantRetryConfiguration
{
    return InstantRetryConfiguration::createWithDefaults()
        ->withCommandBusRetry(true, 3, [DecisionModelConcurrencyException::class]);
}
```

or, Enterprise, on a custom command bus interface:

```php
#[InstantRetry(retryTimes: 3, exceptions: [DecisionModelConcurrencyException::class])]
interface MyCommandBus extends CommandBus {}
```

Without retry, a conflict surfaces to the caller as a technical exception naming the tag (or the aggregate)
and the version it was read at — not a business answer. Asynchronous endpoints in a database transaction retry 3 times by default too. Retry never
fires inside an already-open database transaction; that transaction is already unsafe to continue. A conflict is not
always another writer: a handler that sends a command from inside itself, whose handler appends to the same tag in
the same transaction, moves the tag under its own feet and fails on every retry — decide both in one handler.

**Transactions are required.** Tagged appends (events carrying an `#[EventTag]`, or any append with an
`AppendCondition`), every aggregate save, decision-model handlers and `ecotone:event-store:backfill-tags` write the tag
versions, the events or the aggregate, and the tag index as one unit, so they need an active database transaction. The event store never opens one itself:
without it the append throws `Ecotone\Messaging\Config\ConfigurationException` naming the connection and the setting to change.
Transactions are on by default in `DbalConfiguration::createWithDefaults()`; if you disabled them, enable the one that
covers the entry point:

```php
#[ServiceContext]
public function dbal(): DbalConfiguration
{
    return DbalConfiguration::createWithDefaults()
        ->withTransactionOnCommandBus(true)               // command handlers
        ->withTransactionOnAsynchronousEndpoints(true)    // asynchronous handlers
        ->withTransactionOnConsoleCommands(true);         // ecotone:event-store:backfill-tags
}
```

Ecotone opens these transactions on the default connection only. With the default stream on another connection
(`StreamConfiguration::forDefault('second_connection')`), name that connection too, and choose the one that keeps the
dead letters and the deduplication:

```php
#[ServiceContext]
public function dbal(): DbalConfiguration
{
    return DbalConfiguration::createWithDefaults()
        ->withDefaultConnectionReferenceNames([DbalConnectionFactory::class, 'second_connection'])
        ->withDeadLetter(true, DbalConnectionFactory::class)
        ->withDeduplication(true, DbalConnectionFactory::class);
}
```

With several connections listed, a `#[CurrentConnection]` without a name is refused at bootstrap: name the connection
in it, `#[CurrentConnection('second_connection')]`.

A handler marked `#[WithoutDatabaseTransaction]` opts out of the bus transaction, so a tagged append from it fails
the same way, and the message names the attribute. Calling `EventStore::appendTo()` with tagged events outside a handler (a script) needs a transaction opened
around the call (`$connection->transactional(fn () => $eventStore->appendTo(...))`). Untagged appends stay a single `INSERT` and need
no transaction.

An `EcotoneLite::bootstrapFlowTesting()` application does not enforce this for tagged appends and aggregate saves, so
`withEvents()`, `withEventStream()`, `withEventsFor()` and a direct `EventStore::appendTo()` seed tagged events on a
DBAL connection as they do in memory. The other side of that: a flow test does not tell you that a handler appends
tagged events without a transaction (transactions switched off in `DbalConfiguration`, or `#[WithoutDatabaseTransaction]`);
that handler passes in the flow test and throws in the application. Flow tests given a DBAL connection run with
transactions on, as an application does, unless they pass their own `DbalConfiguration`.

**How to adapt:**

- Tag an event: promoted constructor parameter, property, method (for a computed/hashed value), or class-level with
  a literal `value:` (for a decision with no natural entity):

  ```php
  final readonly class StudentSubscribedToCourse
  {
      public function __construct(
          #[EventTag('course')]  public string $courseId,
          #[EventTag('student')] public string $studentId,
      ) {}
  }
  ```

  The same key may repeat across properties (a transfer's two accounts) and a property may be an array of scalars
  (each value indexed separately). Values are scalar, `Stringable`, or arrays of those; `null` means no tag. A value
  must be valid UTF-8, non-empty, at most 255 characters (characters, not bytes), without a NUL byte or trailing
  whitespace; a tag name must be non-empty and at most 100 characters (checked at bootstrap). A subclass of a tagged
  event carries the tags of its nearest tagged ancestor, so it is indexed and guarded like its parent; a decision
  model, though, folds only the exact classes its `#[Apply]`s name — a handler for the parent does not
  receive the subclass. Tags are known from Ecotone's class scan: an event class outside the scanned namespaces is
  appended **without** tags (not indexed, not guarded) even if it declares `#[EventTag]` — keep tagged events in a
  scanned namespace. A decision model handling such an event fails at bootstrap, naming the scan as the cause.
- Declare a decision model with `#[DecisionModel]` and fold it with `#[Apply]`, exactly like an
  aggregate, with a public no-argument constructor:

  ```php
  #[DecisionModel]                        // tag names default to the intersection of handled events' own tags
  final class CourseCapacity
  {
      private int $capacity = 0;
      private int $seatsTaken = 0;

      #[Apply]
      public function defined(CourseDefined $event): void { $this->capacity = $event->capacity; }

      #[Apply]
      public function seatTaken(StudentSubscribedToCourse $event): void { $this->seatsTaken++; }

      public function hasFreeSeat(): bool { return $this->seatsTaken < $this->capacity; }
  }
  ```

  Give `tags: [...]` explicitly when the default intersection isn't the question being asked (e.g.
  `#[DecisionModel(tags: ['student'])]` to scope by student alone). Every event the model handles must carry every
  one of the model's tag names — a bootstrap `ConfigurationException` otherwise. A model left with no tag name at
  all — no `tags:` and its handled events share no `#[EventTag]` name, including a handled event carrying none — is
  rejected at bootstrap too: it would fold no event and guard nothing, so either tag the event or give the model
  `tags:`. Models are injected, they never
  own handlers: `#[CommandHandler]`/`#[EventHandler]`/`#[QueryHandler]` declared directly on a `#[DecisionModel]`
  class is a bootstrap `ConfigurationException`, the same way it would be on an aggregate mixing the two roles; so is
  a `#[DecisionModel]` class also declared `#[Aggregate]`, `#[EventSourcingAggregate]` or `#[Saga]`.
- Inject the model into a handler by type-hint — no attribute needed, the same way an aggregate is loaded:

  ```php
  #[CommandHandler]
  public function subscribe(SubscribeStudentToCourse $command, CourseCapacity $course): array
  {
      if (! $course->hasFreeSeat()) { throw new CourseIsFull($command->courseId); }
      return [new StudentSubscribedToCourse($command->courseId, $command->studentId)];
  }
  ```

  Tag values come from the message by name: a property carrying `#[EventTag('course')]`, else a property named
  exactly `course`/`courseId`/`course_id` (a `courseCode` property needs `#[EventTag('course')]` or `#[Fetch]`). When
  the handler's message is a concrete class without such a property, that is a bootstrap `ConfigurationException`
  naming the handler, the model and the tag — for a nullable model parameter too, which would otherwise receive
  `null` on every message. A nullable parameter (`?CourseCapacity`) receives `null`, contributing nothing to the
  boundary, when the property holds `null`; a non-nullable one throws, naming the model and the tag.
  A value resolved from the message — by name or through `#[Fetch]` — is normalised and validated exactly like an
  `#[EventTag]` value on an event: an `int` id matches the same `int` tagged on events, and an empty, over-long or
  trailing-whitespace value throws, naming the model and the tag. A model is scoped by one value per tag: a message
  property or `#[Fetch]` result holding several values throws too — inject the model once per value with `#[Fetch]`,
  or use `#[DecisionBoundary]`.
  Use `#[Fetch('payload.fromAccountId')]` for explicit mapping — needed to inject the same model class twice (a
  transfer's two accounts) or when the property-name convention doesn't apply; a multi-tag model's `#[Fetch]`
  expression returns a map (`"{'customer': payload.customerId, 'coupon': payload.couponCode}"`).
  **A class-level `#[EventTag]` literal needs no value from the message.** A decision that has no natural entity — a
  gapless invoice sequence — is scoped by a tag every one of its events fixes on the class:

  ```php
  #[EventTag('invoiceSequence', value: 'default')]
  final readonly class InvoiceIssued
  {
      public function __construct(public int $number) {}
  }

  #[DecisionModel(tags: ['invoiceSequence'])]
  final class InvoiceNumbering { /* ... */ }

  #[CommandHandler]
  public function issue(IssueInvoice $command, InvoiceNumbering $numbering): array
  {
      return [new InvoiceIssued($numbering->nextNumber())];
  }
  ```

  When every event the model handles declares the same class-level literal for a scope tag, that literal *is* the
  model's value for it: nothing is read from the command and nothing from a `#[Fetch]` expression, so `IssueInvoice`
  needs no `invoiceSequence` property. Handled events declaring *different* literals for one scope tag are a bootstrap
  `ConfigurationException` — one model folds one value per tag. A scope mixing a literal tag with a message-resolved
  one (`invoiceSequence` + `region`) resolves the latter from the message as usual.
  `#[DecisionBoundary]` on a static method of the same class, taking the same command, is the escape hatch for a
  boundary no model expresses. It is matched to the handler whose first parameter has the same type — a boundary
  that is not static, does not take that command as its first parameter, does not declare `EventCriteria` as its
  return type, matches no handler of its class, or shares its parameter type with another boundary is a bootstrap
  `ConfigurationException`; a boundary matched only by a `#[QueryHandler]` is rejected saying a query appends no
  events, so the boundary would guard nothing. Its criteria are evaluated with the handler's command **before
  invocation**, in the same single read as the handler's models and fetched aggregates, so a write committed to them
  while the handler runs fails the append.

  After the command, a boundary may take **any number of further parameters**, resolved by exactly the rules a
  handler's parameters follow — `#[Header]`, `#[Headers]`, `#[Reference]`, `#[ConfigurationVariable]`, and a service
  by type hint. A tenant-scoped boundary, the most common one a model cannot express, is then one method:

  ```php
  #[DecisionBoundary]
  public static function boundary(
      RateCourse $command,
      #[Header('tenant')] string $tenant,
      TenantCourseMapper $mapper,
  ): EventCriteria {
      return EventCriteria::tag('tenant', $tenant)
          ->andTag('course', $mapper->courseOf($command->rating));
  }
  ```

  The method stays `public static`: it is called before any instance exists, and its services arrive as arguments
  rather than through a constructor, which keeps it stateless. A parameter no rule resolves — a scalar with no
  attribute — is a bootstrap `ConfigurationException` naming the method and the parameter. So is a parameter that
  would need the very read the boundary scopes: a decision model, or one marked `#[Fetch]`. Inject those into the
  handler instead. Because the boundary runs inside the handler's single read, a service it calls runs inside the
  database transaction — keep that mapping local and fast.
- Only a `#[CommandHandler]`/`#[EventHandler]` that injects a model appends and publishes its returned events;
  `#[QueryHandler]` replies as always, appending nothing. `return []` is a no-op. `outputChannelName` keeps working
  on a model-injecting handler: events are appended and published, then forwarded as today.
- Injected into an `#[EventSourcingAggregate]` command handler, a model adds a *second* guard on the same save —
  both the aggregate's own version check and the tag condition must pass:

  ```php
  #[EventSourcingAggregate]
  final class Order
  {
      #[CommandHandler]
      public static function place(PlaceOrder $command, ?CouponRedemptions $coupon): array
      {
          if ($coupon?->isExhausted()) { throw new CouponExhausted(); }
          return [new OrderPlaced($command->orderId, $command->couponCode)];
      }
  }
  ```

  This is the adoption path for an existing application: an aggregate stays exactly as it is and gains a
  cross-aggregate invariant by injecting one model.
- The default stream is `ecotone_event_stream`; `#[Stream]` now also works on the handler *method*, and wins over a
  class-level `#[Stream]`. A method-level `#[Stream]` only chooses where that handler's events are appended; it does
  not declare the stream. `ecotone:migration:database:setup` creates tables for the default stream and for class-level
  `#[Stream]` attributes only, and the database event store refuses an append to a stream nothing declares — so also
  declare the same `#[Stream('<name>')]` on a class (an aggregate, or any class the application scans).
- A tag that would queue most writers (a low-cardinality key like `tenant` or `region`) should be declared
  filter-only — indexed for reads, never counted, so it can't become a bottleneck:

  ```php
  #[ServiceContext]
  public function dynamicConsistencyBoundary(): DynamicConsistencyBoundaryConfiguration
  {
      return DynamicConsistencyBoundaryConfiguration::createWithDefaults()->withFilterOnlyTags(['tenant']);
  }
  ```

  A decision model scoped *only* by filter-only tag names is a bootstrap `ConfigurationException` — its append would
  be guarded by nothing. A scope mixing a filter-only and a counted tag (`tenant` + `username`: unique per tenant) is
  allowed: it folds exactly that tenant's events and is guarded on the counted tag alone, so two usernames claimed in
  one tenant never wait for each other. A unique username per tenant is the worked example, end to end
  in `UniqueUsernamePerTenantTest` (in memory) and `UniqueUsernamePerTenantDbalTest` (four engines). Naming a tag in
  `withFilterOnlyTags()` that no `#[EventTag]` declares is a bootstrap `ConfigurationException` too — a typo would
  otherwise leave the hot tag counted.

  The same rule now covers `#[DecisionBoundary]`. A boundary builds its criteria at runtime from the command, so its
  tag *names* are not knowable at bootstrap; the check therefore runs each time the boundary is evaluated, and a
  boundary returning criteria whose tags are all filter-only raises a `ConfigurationException` naming the method and
  the tags on the first message that reaches it. One counted tag anywhere in the criteria is enough, so
  `EventCriteria::tag('tenant', $t)->andTag('course', $c)` and `EventCriteria::tag('course', $c)->or(...)` are both
  accepted.
- **Licence.** The tag-carrying half of DCB — `#[EventTag]`, `#[DecisionModel]`, `#[DecisionBoundary]`,
  `EventCriteria`, and a tag-bearing `AppendCondition` — is Enterprise, and it is switched on by
  `DynamicConsistencyBoundaryConfiguration` (see "Enabling" above): the extension object decides *whether* DCB
  runs, the licence decides *may*. Registering it without an Enterprise licence is a `LicensingException` at
  bootstrap, before any message is handled; without the extension object nothing DCB-related runs and the
  disabled `ConfigurationException` is what a decision model, `loadByCriteria()` or a tag-bearing
  `AppendCondition` raises (§4, "AppendCondition now expresses an aggregate's optimistic-lock expectation too"). `EventStore` and `AppendCondition` themselves stay Apache-2.0 — an aggregate's
  own optimistic-lock condition (`AppendCondition::forAggregate()`) is open-core and works without any licence.
- Without any class, the same machinery is a gateway on the store itself:
  `$eventStore->loadByCriteria(EventCriteria::tag('course', $courseId)->ofTypes(...))` returns the matching events
  and a ready-made `AppendCondition` for `$eventStore->appendTo($stream, $events, $condition)`. Appending no events
  is a no-op on every store: the condition is not checked, even when stale. A tag of the condition that no appended
  event carries is checked, not bumped, and a carried tag outside the condition is incremented — see "What an append
  does to each counter" above. Several criteria
  combine with `->or(...)`; narrow each one with `andTag()`/`ofTypes()` before combining — calling either on an
  `or()` combination throws `InvalidArgumentException`.
- **Fully shipped, including the DBAL-backed store.** `#[EventTag]`, `#[DecisionModel]`, `#[DecisionBoundary]`,
  `EventCriteria`, the licence gate, and the full injection/append/retry mechanism are implemented and tested
  against `InMemoryEventStore` (`EcotoneLite::bootstrapFlowTesting()` exercises real conditional-append semantics
  with no database) **and** against PostgreSQL, MySQL, MariaDB and SQLite through `DbalEventStore` — including
  real two-connection contention proofs (a conflicting writer waits and either loses with
  `DecisionModelConcurrencyException` or succeeds once the blocker rolls back, opposite-order multi-tag appends
  don't deadlock, and an aggregate save whose tag moved after the aggregate was loaded fails on InnoDB
  `REPEATABLE READ`). An application with
  no `#[EventTag]` sees byte-for-byte today's single `INSERT` — no counter statements, no tag tables touched.

**Observability.** Every conflict is reported as one `notice`-level log line through the PSR logger you registered,
with the message `Dynamic Consistency Boundary conflict` and the context keys `ecotone.dcb.conflict.tag`,
`ecotone.dcb.conflict.expected_version` and `ecotone.dcb.conflict.model`, so
conflicts can be counted without any tracing set-up.

With `ecotone/open-telemetry` installed and the tracing package enabled, each boundary handler also produces two spans:

| Span | When | Attributes |
|---|---|---|
| `Decision Models: <Class::method>` | around the pre-invocation decision load | `ecotone.dcb.models` (the model classes folded), `ecotone.dcb.tags` (the captured `name:value` tags), `ecotone.dcb.captured_versions` (`name:value=version`), `ecotone.dcb.aggregates` (the `aggregate_<Type>:<id>` counters among them), `ecotone.dcb.events_folded` (how many events were folded) |
| `Conditional Append: <stream>` | around an append carrying a tag condition — a decision-model handler's result and an event-sourced aggregate save alike | `ecotone.dcb.tags`, `ecotone.dcb.events_appended` |

A conflict records the exception on the append span, sets its status to error, and adds a span event named
`dcb.conflict` whose attributes are the three `ecotone.dcb.conflict.*` fields above. List-valued attributes are
comma-separated strings.

Nothing is registered when the OpenTelemetry module is absent, and the DCB code itself has no dependency on it: the
module decorates the decision-model batch loader and the raw event store in a compiler pass. With DCB switched off no
boundary span is produced at all.

#### DCB tag tables — schema, setup, backfill, verify-schema

Two tables carry the tag index and the per-tag conflict counters, alongside whichever `ecotone_event_stream` /
`#[Stream]` tables already exist. **No column is ever added to a stream table for DCB** — this is what keeps the
schema upgradable while an application is still on 1.x (below).

```sql
-- PostgreSQL; MySQL/MariaDB use ENGINE=InnoDB ROW_FORMAT=DYNAMIC COLLATE utf8mb4_bin (the server default collation
-- would merge 'coupon:ABC' with 'coupon:abc'); SQLite uses TEXT/INTEGER.
CREATE TABLE ecotone_tagged_events (
    tag_name     VARCHAR(100) NOT NULL,
    tag_value    VARCHAR(255) NOT NULL,
    stream_name  VARCHAR(128) NOT NULL,
    event_no     BIGINT       NOT NULL,
    tag_sequence BIGINT       NOT NULL,
    PRIMARY KEY (tag_name, tag_value, stream_name, event_no)
);

CREATE TABLE ecotone_tag_versions (
    tag_name VARCHAR(100) NOT NULL,
    tag_value VARCHAR(255) NOT NULL,
    version   BIGINT       NOT NULL,
    PRIMARY KEY (tag_name, tag_value)
) WITH (fillfactor = 70);   -- PostgreSQL only: in-place UPDATEs are HOT updates on a table that never grows with event volume
```

`ecotone_tagged_events` is the read side — one row per tag per tagged event, `tag_sequence` a gapless commit-ordered
sequence per tag so a model fed from more than one stream table still folds in exact commit order
(`ORDER BY tag_sequence, event_no`). `ecotone_tag_versions` is the write side — one row per distinct tag *value*,
`UPDATE ... SET version = version + 1 WHERE ... AND version = :captured` is the entire locking mechanism (no
advisory lock, no `SELECT ... FOR UPDATE`, no raised isolation level). Both tables register with
`ecotone:migration:database:setup` under their own feature, **`event_tags`** — distinct from `event_stream` — whose
table manager reports `isUsed()` only when the application declares an `#[EventTag]`; an open-core application never
sees these tables in its setup output or its database (§8's feature list now includes `event_stream`, `event_tags`
alongside `deduplication`, `dead_letter`, `document_store`, ...). Counters are keyed by tag alone, not by stream, so
a decision model can read events from several streams on the same connection without any extra configuration.
**Cross-connection injection fails loudly at bootstrap, not silently at runtime.** Every event class a model handles
is traced — via the `#[Apply]`s of the aggregates that record it — to that aggregate's `#[Stream]`
connection; if it differs from the connection the injecting handler's own write stream lives on, bootstrap raises a
`ConfigurationException` naming the model, the event, and both connections, instead of silently loading a model that
can never see events committed on the other connection (cross-database consistency is a saga's job, not a
consistency boundary's). Events recorded only by a service handler — not an aggregate — cannot be traced this way
and are not checked; keep such a handler's stream and its injected models' aggregates on the same connection by
convention. An aggregate a decision reads with `#[Fetch]` is checked the same way (error code 41052).

**A missing stream table stops a decision instead of answering it.** An aggregate-backed `#[DecisionModel]` reads
its events through the same `EventStore::loadAggregateEvents()` an aggregate `#[CommandHandler]` uses, and that read
raises the `ConfigurationException` §8 describes when the stream table does not exist, naming the `event_stream`
feature, the table and both setup commands — so the handler is refused instead of deciding on zero events. `ecotone:event-store:backfill-tags` reports the same error rather than a
report saying nothing was scanned, which is what a mistyped `--stream=` actually means.

**Upgrading while still on 1.x — expand first, deploy code second:**

| # | When | Step | Why 1.x keeps working |
|---|---|---|---|
| 1 | on 1.x | Create `ecotone_tagged_events` and `ecotone_tag_versions` (the DDL above, or `ecotone:migration:database:setup --sql --feature=event_tags` once on 2.0 to get it, applied by hand while still on 1.x) | 1.x never references them |
| 2 | on 1.x, optional | Create `ecotone_event_stream` if not already present | 1.x never references it |
| 3 | on 1.x, **only for a table a decision model will *write* into** | Relax the table's aggregate `NOT NULL` — see below | Only permits *more*, not less |
| 4 | | Deploy 2.0 to **every** node | |
| 5 | on 2.0 | Release adding `#[EventTag]` to events; deploy to every node | |
| 6 | on 2.0 | Run `ecotone:event-store:backfill-tags` and **wait for it to finish** before the next step | |
| 7 | on 2.0 | Release adding `#[DecisionModel]` | |

Step 3 is rarely needed: because a boundary can span streams (above), a model can *read* events from existing 1.x
tables and *write* its own to `ecotone_event_stream` without touching them at all. When a decision model's own
events do land in a 1.x-shaped table, that table's three `NOT NULL` constraints on the aggregate columns reject an
aggregate-less event outright — the exact failure `ecotone:event-store:verify-schema` is built to catch before it
happens in production:

| 1.x layout | PostgreSQL | MySQL | MariaDB |
|---|---|---|---|
| `single` / `partition` (1.x default) | `SET lock_timeout = '2s'; ALTER TABLE "..." DROP CONSTRAINT IF EXISTS aggregate_version_not_null, DROP CONSTRAINT IF EXISTS aggregate_type_not_null, DROP CONSTRAINT IF EXISTS aggregate_id_not_null;` — metadata-only once the lock is granted; the timeout keeps a busy table from queuing every writer behind it, retry on timeout | `ALTER TABLE ... MODIFY` each generated column without `NOT NULL`, restating its expression — **rebuilds the table under a write lock**, use `gh-ost` / `pt-online-schema-change` | Nothing — 1.x MariaDB columns are already nullable |
| `simple` | No such constraints — nothing to do | | |

**Mixed writers are unsupported on tagged events, by operator discipline, not by a runtime guard.** A node still
running code from before an event's `#[EventTag]` was added appends without bumping counters or writing index rows,
and a decision model would then approve what it should reject — this is exactly why the release order above puts
*every node on 2.0* before *tags* before *backfill* before *decision models*. There is no coverage table and no
runtime check for it (a deliberate maintainer decision, to keep the append path free of bookkeeping); rolling code
back to 1.x after decision models have run means re-running the backfill before rolling forward again.

**`ecotone:event-store:backfill-tags [--stream=] [--event=] [--batchSize=500] [--fromNo=] [--dryRun]
[--skipUndeserializable]`** indexes events recorded before their class declared its current tags — every 1.x event,
and any event tagged later. Per batch, in one transaction: walk the stream by `no`, deserialize, bump the tags a
batch touches once each (the same unit an ordinary append uses — one `appendTo()` call, however many events, bumps
a shared tag once) and insert the index rows — one per tag the event carries, filter-only tags included, so events that predate
the tags stay filterable by them; the insert is idempotent on the primary key, so re-running a
completed range is a no-op and `--fromNo` resumes an interrupted one. **`--batchSize` trades backfill throughput
against cross-stream ordering precision:** every event sharing a tag within one batch gets that batch's single bump
as its `tag_sequence`, so two co-tagged events recorded on *different* streams within the same batch cannot be told
apart by commit order — only same-stream order survives, via `no`. Size it down when backfilled history needs
precise cross-stream ordering for a tag. `--dryRun` reports counts without writing. A
payload that no longer deserializes is reported with its `no` and aborts the run unless `--skipUndeserializable` is
given, in which case it is skipped and still reported. There is no decision-model usage until the backfill has
finished — start using `#[DecisionModel]` only after step 6 above completes. On a multi-tenant setup, the `tenant`
header selects which tenant's connection and tag tables get backfilled — `ecotone:event-store:backfill-tags --header
"tenant:a"` indexes tenant `a` only, and the command must be run once per tenant.

**`ecotone:event-store:verify-schema [--legacyStream=]`** is the CI/deploy gate for all of the above: it checks
that `ecotone_tagged_events` / `ecotone_tag_versions` exist (a missing one is reported with the setup command that
creates it), their primary keys and, on MySQL/MariaDB, that their tag columns kept
`utf8mb4_bin` collation (a hand-applied migration with the server default would silently let `'ABC'` and `'abc'`
collide as one tag value); for every `--legacyStream=` table named, it checks the three aggregate `NOT NULL`
constraints from the table above are relaxed. On any failure it prints the exact `ALTER`/`DROP CONSTRAINT`
statement to run — the same text as the table above, generated instead of hand-typed. Like the backfill command, it
is tenant-selected via the `tenant` header on a multi-tenant setup, and refuses to run against a default connection
when the header is missing.

**Before:** in earlier 2.0 betas a `--legacyStream=` table that does not exist was reported as consistent. On PostgreSQL a table
given as `schema.table` was never found, so it was reported as consistent too, and a name without a schema was answered by
a table of that name in any schema.
**Now:** a table that does not exist is one of the reported problems. On PostgreSQL the name leads to the table an append
would use: `schema.table`, or the first table of that name in the search path.
**How to adapt:** correct the names a deploy gate passes with `--legacyStream=`, and write `schema.table` for a table outside
the search path. Run the command again for tables of another schema that it reported as consistent.

#### Decision-model snapshots

A decision model folds its whole scope on every read. For a long-lived scope — a wallet, a subscription, an account
— that fold grows forever. Snapshots bound it, and they are configured the way aggregate snapshots already are:

```php
use Ecotone\Api\EventSourcing\DynamicConsistencyBoundaryConfiguration;
use Ecotone\Api\Gateway\DocumentStore;

#[ServiceContext]
public function dynamicConsistencyBoundary(): DynamicConsistencyBoundaryConfiguration
{
    return DynamicConsistencyBoundaryConfiguration::createWithDefaults()
        ->withSnapshotsFor(WalletBalance::class, thresholdTrigger: 100, documentStore: DocumentStore::class);
}
```

The folded model is kept in the document store, in its own collection `decision_model_snapshots_<Model>`, separate
from `aggregate_snapshots_<Class>`. A read loads it and folds only the events after the position it covers; a write
happens inline after the handler's append, once a read has folded `thresholdTrigger` positions beyond the covered
one. **Nothing is added to the schema** — no table, no column, no index — and the feature is entirely opt-in.

- **The model needs a converter.** The stored state goes through the same `application/x-php` ↔ `application/json`
  conversion aggregate snapshots use, so a snapshotted model needs a `#[MediaTypeConverter]` or a serializer
  package. Without one the first snapshot raises a `ConfigurationException` naming the model. A model class that
  carries no `#[DecisionModel]` is rejected at bootstrap, and a `documentStore` reference that does not resolve is a
  `ConfigurationException` naming the reference.
- **No `#[Version]` property.** The covered position and the fold shape are written by Ecotone around your state,
  never inside it. Your converter only has to round-trip the model's own fields.
- **A changed model re-folds itself.** The stored document records which class, handled events and tag names it was
  folded with. Deploy a model with one more `#[Apply]` and its old snapshots stop matching: the next
  read folds the whole scope and the next write stores a snapshot under the new shape. The same happens to a
  snapshot that cannot be read, holds another class, or covers a position its scope has not reached — it is logged
  as a warning and ignored, never trusted and never deleted mid-read.
- **Storage is per scope value, not per model.** One document per tag value per model class. A tag with a million
  values and two models scoped on it is two million documents. Snapshot long-lived scopes; a tag whose value lives
  three events costs more to snapshot than to fold.
- **Reads stay reads.** A read never writes a snapshot, so a `#[QueryHandler]` folding a snapshotted model never
  advances it. Only a handler that appends does.

## 5. Connections: Ecotone classes replace the Enqueue ones (DBAL, AMQP, SQS, Redis)

**Before:** Every transport's connection was referenced by the underlying `php-enqueue/*` package's own class name —
`Enqueue\Dbal\DbalConnectionFactory::class`, `Enqueue\AmqpExt\AmqpConnectionFactory::class` /
`Enqueue\AmqpLib\AmqpConnectionFactory::class`, `Enqueue\Sqs\SqsConnectionFactory::class`,
`Enqueue\Redis\RedisConnectionFactory::class`. Application code constructed and registered those Enqueue classes
directly, and every channel builder / attribute defaulted its `$connectionReferenceName` (or `$connectionReference`)
parameter to one of those Enqueue class names.

**Now:** Every transport has an Ecotone-owned connection factory (internalised from the matching `php-enqueue/*`
package, MIT-licensed, with a `code comes from https://github.com/php-enqueue/...` attribution comment) plus an
Ecotone-owned `<Package>ConnectionReference` in that package's `Api/` namespace — `DbalConnectionReference`,
`AmqpConnectionReference`, `SqsConnectionReference` and `RedisConnectionReference`, all four new in 2.0.
The reference name a user ever needs to type is one of these Ecotone classes; every default parameter across the
framework now points at `<Package>ConnectionReference::DEFAULT` instead of an Enqueue class name. Internally, the
factories still implement `Interop\Queue\ConnectionFactory` (`Interop\Amqp\AmqpConnectionFactory` for AMQP) — that
seam is unchanged and is what lets the underlying transport be replaced later without a user-facing change.

| Package | Before (Enqueue class you typed) | Now (Ecotone class you type) | Default reference name |
|---|---|---|---|
| DBAL | `Enqueue\Dbal\DbalConnectionFactory` | `Ecotone\Api\Dbal\DbalConnectionFactory` | `Ecotone\Api\Dbal\ExtensionObject\DbalConnectionReference::DEFAULT` |
| AMQP (`ext-amqp`) | `Enqueue\AmqpExt\AmqpConnectionFactory` | `Ecotone\Api\Amqp\AmqpExtConnectionFactory` | `Ecotone\Api\Amqp\AmqpConnectionReference::DEFAULT` |
| AMQP (`php-amqplib`, required for RabbitMQ Streams) | `Enqueue\AmqpLib\AmqpConnectionFactory` | `Ecotone\Api\Amqp\AmqpLibConnectionFactory` | `Ecotone\Api\Amqp\AmqpConnectionReference::DEFAULT` |
| SQS | `Enqueue\Sqs\SqsConnectionFactory` | `Ecotone\Api\Sqs\SqsConnectionFactory` | `Ecotone\Api\Sqs\SqsConnectionReference::DEFAULT` |
| Redis | `Enqueue\Redis\RedisConnectionFactory` | `Ecotone\Api\Redis\RedisConnectionFactory` | `Ecotone\Api\Redis\RedisConnectionReference::DEFAULT` |

`DbalConnectionReference::defaultConnection()`, `AmqpConnectionReference::defaultConnection()`,
`SqsConnectionReference::defaultConnection()` and `RedisConnectionReference::defaultConnection()`
each return the reference object, mirroring `SymfonyConnectionReference`, `LaravelConnectionReference` and
`TempestConnectionReference`. The four transport references are new in 2.0; the three framework ones existed in 1.x.
There they resolved to `Enqueue\Dbal\DbalConnectionFactory::class`; they now resolve to
`DbalConnectionReference::DEFAULT`, whose value is `'Ecotone\Api\Dbal\DbalConnectionFactory'`. Code that builds
them with `defaultConnection()` or the constructor follows on its own; a lookup of the old string id does not (see
below).

**How to adapt:**
- Replace the `use Enqueue\...\...ConnectionFactory;` import with the matching `Ecotone\Api\<Package>\...ConnectionFactory`
  one from the table above. The constructor signature (DSN string, config array, or an already-connected client where
  the transport supports it — e.g. an `Aws\Sqs\SqsClient` or `Enqueue\Redis\Redis` instance) is unchanged.
- Container service ids / reference names that were the literal string `Enqueue\...\...ConnectionFactory` must be renamed
  to `<Package>ConnectionReference::DEFAULT`; Ecotone no longer looks up the old id. For AMQP that name is
  `Ecotone\Api\Amqp\AmqpConnectionFactory`, the interface both drivers implement, whichever driver the
  application registers under it (see *One default RabbitMQ connection name for both drivers* in §14).
  ```php
  // 1.x
  [Enqueue\AmqpExt\AmqpConnectionFactory::class => new Enqueue\AmqpExt\AmqpConnectionFactory(['dsn' => $dsn])]

  // 2.0
  [AmqpConnectionReference::DEFAULT => new AmqpExtConnectionFactory(['dsn' => $dsn])]
  ```
- For AMQP, SQS and Redis, code that reaches into a transport's `Context` / `Consumer` / `Producer` / `Destination` /
  `Message` classes (e.g. `Enqueue\AmqpExt\AmqpContext`, `Enqueue\Sqs\SqsContext`, `Enqueue\Redis\RedisContext`) is
  unaffected — only the `ConnectionFactory` class moved into Ecotone's namespace.
- **DBAL is different: every vendored `Enqueue\Dbal` class moved, not only the factory.** 1.x `ecotone/dbal` shipped
  its own copy of `enqueue/dbal` under the `Enqueue\Dbal` namespace (and declared a conflict with the real package).
  2.0 moves all of it to `Ecotone\Dbal\Connection`, under the same class names, and the `Enqueue\Dbal` namespace no
  longer exists:

  | 1.x | 2.0 |
  |---|---|
  | `Enqueue\Dbal\DbalConnectionFactory` | `Ecotone\Api\Dbal\DbalConnectionFactory` |
  | `Enqueue\Dbal\ManagerRegistryConnectionFactory` | `Ecotone\Api\Dbal\ManagerRegistryConnectionFactory` |
  | `Enqueue\Dbal\DbalContext` | `Ecotone\Dbal\Connection\DbalContext` |
  | `Enqueue\Dbal\DbalConsumer`, `DbalProducer`, `DbalSubscriptionConsumer` | `Ecotone\Dbal\Connection\DbalConsumer`, `DbalProducer`, `DbalSubscriptionConsumer` |
  | `Enqueue\Dbal\DbalDestination`, `DbalMessage` | `Ecotone\Dbal\Connection\DbalDestination`, `DbalMessage` |
  | `Enqueue\Dbal\DbalConsumerHelperTrait`, `DbalType`, `JSON` | `Ecotone\Dbal\Connection\DbalConsumerHelperTrait`, `DbalType`, `JSON` |

  Every row is in `upgrade/namespace-map-2.0.csv`. Apart from the factory, these are transport internals an application
  meets only when it writes transport code: an `Interop\Queue\Context` type-hint on a DBAL connection becomes
  `Ecotone\Dbal\Connection\DbalContext`, in place of 1.x's `Enqueue\Dbal\DbalContext`.
- `enqueue/amqp-ext`, `enqueue/amqp-lib`, `enqueue/amqp-tools`, `enqueue/sqs`, `enqueue/redis` and `enqueue/dsn` remain
  composer dependencies of their respective packages and are used internally — unlike `enqueue/dbal`, which was dropped
  entirely when DBAL was internalised. Only the class you reference in your own configuration changed.

## 6. AMQP Distributed Bus removed

**Before:** `AmqpDistributedBusConfiguration::createPublisher()` / `createConsumer()` wired a RabbitMQ-specific
distributed bus using exchange/queue conventions.

**Now:** The only distributed bus is the Service Map one (`DistributedServiceMap`), which works over any channel
(AMQP, Kafka, DBAL, SQS, Redis). `DistributedServiceMap::withServiceMapping()` (legacy mode),
`getSubscriptionChannels()` and `getAllChannelNamesBesides()` are removed.

**How to adapt:** switch to the Service Map. It requires an Enterprise licence: write to
support@simplycodedsoftware.com for a trial licence.

```php
// 1.x
AmqpDistributedBusConfiguration::createPublisher(),
AmqpDistributedBusConfiguration::createConsumer(),

// 2.0
DistributedServiceMap::initialize()
    ->withCommandMapping('ticket_service', 'ticket_service.commands')
    ->withEventMapping('ticket_service.events', subscriptionKeys: ['*']),
AmqpBackedMessageChannelBuilder::create('ticket_service.commands'),
AmqpBackedMessageChannelBuilder::create('ticket_service.events'),
```

**2.0 does not read the `distributed_<service name>` queues of the AMQP bus, so a message left in one is never handled.**
Switch while still on 1.x, whose latest releases have the same `DistributedServiceMap`:

1. In every service, replace `createPublisher()` with the service map and its channels, and keep `createConsumer()`. The
   two run side by side (a publisher beside the map is refused), so a service receives both from services that have
   switched and from those that have not. Run a consumer for the new channel beside the old one.
2. Once every service is deployed and its `distributed_<service name>` queue is empty, remove `createConsumer()`.
3. Upgrade the services to 2.0, each when it is ready.

Consumers subscribe by having a channel with the mapped name; `#[Distributed]` handlers stay unchanged. Distributed event
routing wildcards are unchanged: `*` matches any run of characters, dots included, so `userService.*` matches
`userService.billing.DetailsWereChanged` and `*` alone matches every event.

- The AMQP bus declared a `ecotone.distributed` exchange and per-service queues automatically. Service Map has no exchange
  convention: each mapped channel is an ordinary channel you declare (`AmqpBackedMessageChannelBuilder::create('ticket_service.events')`
  creates the queue on first use; `AmqpStreamChannelBuilder` for RabbitMQ streams when several services consume the same events).
- To receive *all* events on a channel use `->withEventMapping('ticket_service.events', subscriptionKeys: ['*'])`; an empty key list
  subscribes to nothing, so the former "subscribe to everything by default" behaviour of `withServiceMapping()` must be made explicit.
- The AMQP Distributed Bus was free in 1.x. 2.0 removes it; `DistributedServiceMap` replaces it and requires an
  Enterprise licence (trial: support@simplycodedsoftware.com). Without a licence, publish to and consume from shared
  channels directly.

## 7. Deprecated API removed

| Removed | Use instead |
|---|---|
| `#[AggregateIdentifier]`, `#[SagaIdentifier]` | `#[Identifier]` |
| `#[AggregateIdentifierMethod]` | `#[IdentifierMethod]` |
| `#[TargetAggregateIdentifier]` | `#[TargetIdentifier]` |
| `#[AggregateVersion]` / `#[TargetAggregateVersion]` | `#[Version]` / `#[TargetVersion]` |
| `WithAggregateEvents` trait | `WithEvents` |
| `StandardRepository` interface | `Ecotone\Api\Modelling\StateStoredRepository` (same methods; §13j) |
| `EcotoneLite::bootstrapForTesting()`, `EcotoneLiteConfiguration`, `ecotone/lite-application` package | `EcotoneLite::bootstrapFlowTesting()` / `EcotoneLite::bootstrap()` |
| `MethodInvocation::getInterfaceToCall()`, `MethodInvocation::replaceArgument()` | `getObjectToInvokeOn()` / `getMethodName()`; pass changed values by returning a new message or header from `#[Before]` / `#[Presend]` |
| `Ecotone\Messaging\Gateway\Converter\Serializer` | `Ecotone\Api\Gateway\SerializerGateway` |
| `Type::STRING`, `Type::ARRAY`, `Type::OBJECT` | `Type::string()`, `Type::array()`, `Type::object()` |
| `Clock::get()` static access | inject `EcotoneClockInterface` |
| `FlowTestSupport::releaseAwaitingMessagesAndRunConsumer()` | `run()` |
| `BaseEventSourcingConfiguration::withSnapshots()` | `withSnapshotsFor()` |
| `ProjectingManager::backfill()` | `ecotone:projection:backfill <name>`; the manager is internal in 2.0 (§3) |
| `AmqpBackedMessageChannelBuilder::withPublisherAcknowledgments()` | `withPublisherConfirms()` |
| `DbalConfiguration::withCleanObjectManagerOnAsynchronousEndpoints()` | `withClearAndFlushObjectManagerOnAsynchronousEndpoints()` |
| `ProjectionRunningConfiguration::with*()` / `get*()` typed helpers | removed with projection v1 (§3) |
| `Module::canHandle()` | removed from the `Module` interface; modules receive every extension object and filter by `instanceof` inside `prepare()` |
| `TestConfiguration::withFailOnCommandHandlerNotFound()`, `withFailOnQueryHandlerNotFound()` | `withFailOnNotFoundHandler()`, one switch for both buses, `true` by default: a flow test sending a command or query nobody handles fails unless it opts out |
| `AmqpStreamChannelBuilder::create($channel, 'next')` | `first`, `last` or an absolute offset. A `next` consumer receives only what RabbitMQ sees published after it attaches, so messages published before the first poll or between two runs were lost; bootstrap now refuses it with a message naming the positions that replay |
| `CronExpression::factory()`, `CronExpression::YEAR` | `new CronExpression()`; the year field was never parsed |
| `ServiceActivatorBuilder` (internal) | `MessageProcessorActivatorBuilder::createForMethod($objectToInvokeOn, $method)`; invoker options such as changed headers or a custom result converter go on a `MethodInvokerBuilder` passed to `createForMethodInvoker()` |
| `#[ServiceActivator]` | `#[InternalHandler]` (1.x already had both names for one attribute; §7a) |
| `#[Transactional]` and the rest of `Ecotone\Messaging\Transaction` | `DbalConfiguration` transactions and `#[WithoutDatabaseTransaction]` (§7b) |
| `Configuration::registerMessageConverter()`, with `Ecotone\Messaging\MessageConverter\MessageConverter`, `MessageConverterRegistry` and `MessageConvertingException` | a module's `registerMessageConverter($referenceName)` made every gateway run that service's `toMessage()` on each call and `fromMessage()` on each reply. Nothing in Ecotone called it. Shape the request with `#[Payload]` / `#[Header]` gateway parameters and convert payloads and replies with `#[Converter]` or a `#[MediaTypeConverter]`. `HeaderMapper` and `DefaultHeaderMapper`, in the same namespace, are unchanged |


### 7a. `#[ServiceActivator]` is gone — `#[InternalHandler]` is the only name

**Before:** `#[InternalHandler]` and `#[ServiceActivator]` were two names for the same attribute, both in 1.x —
`InternalHandler extends ServiceActivator` and both worked identically.

**Now:** `Ecotone\Messaging\Attribute\ServiceActivator` (`Ecotone\Api\ServiceActivator` in early 2.0 builds) no longer exists. `#[InternalHandler]` is the only attribute.

**How to adapt:**
- Rename `#[ServiceActivator(...)]` to `#[InternalHandler(...)]` and update the `use` statement
  (`Ecotone\Messaging\Attribute\ServiceActivator` → `Ecotone\Api\Attribute\InternalHandler`).
- **Check positional arguments — the second one changed meaning.** `ServiceActivator`'s constructor was
  `(inputChannelName, endpointId, outputChannelName, requiresReply, requiredInterceptorNames, changingHeaders)`.
  `InternalHandler`'s is `(inputChannelName, outputChannelName, endpointId, requiredInterceptorNames, changingHeaders, requiresReply)`
  — positional argument 2 is `outputChannelName` on `InternalHandler`, not `endpointId`. A call like
  `#[ServiceActivator('orders.in', 'orders.processEndpoint')]` (channel + endpoint id) silently becomes
  `#[InternalHandler('orders.in', 'orders.processEndpoint')]` (channel + **output channel**) if renamed blindly —
  the endpoint id is lost and the second argument is now routed as an output channel instead. Use named arguments for
  every argument after the first: `#[InternalHandler('orders.in', endpointId: 'orders.processEndpoint')]`.
- `requiresReply` moved onto `InternalHandler` (it only existed on `ServiceActivator` before) and is still available
  as a named argument: `#[InternalHandler('orders.in', requiresReply: true)]`.
- Framework-internal cross-cutting concerns that target `InternalHandler::class` as a pointcut — the message-handler
  execution log line and OpenTelemetry's per-handler tracing span — now also apply to any handler that used to be
  `#[ServiceActivator]`-only and therefore invisible to them. If you assert on exact log/span sequences in tests that
  exercise such a handler, expect the extra entries.

### 7b. `#[Transactional]` and `Ecotone\Messaging\Transaction` are removed

**Before:** `Ecotone\Messaging\Transaction` held a `#[Transactional]` attribute taking a list of `TransactionFactory`
reference names, together with `Transaction`, `TransactionFactory`, `TransactionInterceptor`, `TransactionException`,
`NullTransaction` and `NullTransactionFactory`. Nothing in Ecotone registered `TransactionInterceptor`, so
`#[Transactional]` on a handler started no transaction, and the only `TransactionFactory` was the null one. Database
and broker transactions have always come from `DbalTransactionInterceptor` and `AmqpTransactionInterceptor`, which
never read `#[Transactional]`.

**Now:** the namespace is gone; no class replaces it, so `upgrade/namespace-map-2.0.csv` has no row for it.

- `#[Transactional([...])]` written on a handler and nothing else: the application still boots and handles messages
  exactly as before. PHP resolves an attribute class only when it is instantiated, and Ecotone never instantiates
  this one. Delete the attribute and its `use` statement; it did nothing.
- A pointcut naming it, for example `#[Around(pointcut: Transactional::class)]`, fails at bootstrap with
  `IncorrectPointcutException` (`'Ecotone\Messaging\Transaction\Transactional' is not a valid token`).
- An interceptor parameter typed with it fails at bootstrap with `InvalidArgumentException`
  (`Unknown type or class 'Ecotone\Messaging\Transaction\Transactional'`).
- A class implementing `Transaction` or `TransactionFactory`, or code calling `Transactional::createWith()` or
  `NullTransactionFactory`, fails with PHP's class-not-found error when it is loaded.

**How to adapt:**
- For database transactions, configure them on `DbalConfiguration` from a `#[ServiceContext]` method —
  `withTransactionOnCommandBus()`, `withTransactionOnAsynchronousEndpoints()` and `withTransactionOnConsoleCommands()`,
  all enabled by default — and opt a single handler out with `#[WithoutDatabaseTransaction]`
  (`Ecotone\Api\Attribute\WithoutDatabaseTransaction`). AMQP channel transactions are configured with the same three methods on
  `AmqpConfiguration`, where they are disabled by default.
- If you implemented `TransactionFactory` for some other resource, replace it with your own `#[Around]` interceptor
  that begins, commits and rolls back around `MethodInvocation::proceed()`, ordered with
  `Precedence::DATABASE_TRANSACTION_PRECEDENCE`, and pointed at an attribute your application owns.

If you implemented a custom `Module` / `AnnotationModule`, delete the `canHandle()` method and filter extension objects
with `ExtensionObjectResolver::resolve(MyConfig::class, $extensionObjects)` inside `prepare()`. The base and marker
classes that concrete attributes extend (`EndpointAnnotation`, `IdentifiedAnnotation`, `ChannelAdapter`,
`MessageConsumer`, `StreamBasedSource`, …) are now `@internal`: application code never uses them, and custom modules
that type against them should expect them to change in minor versions.

### 7c. `#[EventSourcingHandler]` is renamed to `#[Apply]`

**Before:** an event-sourced aggregate or a decision model folded its events in methods marked
`#[EventSourcingHandler]` (`Ecotone\Modelling\Attribute\EventSourcingHandler`).

**Now:** the attribute is `#[Apply]` (`Ecotone\Api\Attribute\Apply`), and it is `final`. Nothing else changed: the
same methods are found, they are invoked in the same order with the same arguments, and the same mistakes are refused
at bootstrap. `Ecotone\Modelling\Attribute\EventSourcingHandler` no longer exists and has no alias.

```php
use Ecotone\Api\Attribute\Apply;

#[EventSourcingAggregate]
final class Wallet
{
    #[Apply]
    public function applyCredited(WalletCredited $event): void
    {
        $this->balance += $event->amount;
    }
}
```

The exception messages that named the "Event Sourcing Handler" now name the `#[Apply]` method, for example
`Using multiple parameters for #[Apply] method: Wallet::applyCredited is part of Enterprise features.` Update any test
that asserts one of them verbatim.

**How to adapt:**
- Replace `#[EventSourcingHandler]` with `#[Apply]` and the import
  `Ecotone\Modelling\Attribute\EventSourcingHandler` with `Ecotone\Api\Attribute\Apply` —
  `upgrade/namespace-map-2.0.csv` maps the old class straight to the new one.
- An attribute of your own that extended `EventSourcingHandler` cannot extend `Apply`, which is `final`. Drop the
  `extends`, keep your attribute for whatever it carries, and put `#[Apply]` beside it on each method:
  `#[Apply] #[AuditedChange('balance')] public function applyCredited(WalletCredited $event): void`.

## 8. Database tables are no longer created on the fly

**Before:** `DbalTransactionInterceptor` and `DeduplicationInterceptor` created `ecotone_deduplication`,
`ecotone_error_messages`, `enqueue` and the rest during the first message. On MySQL and MariaDB that `CREATE TABLE`
statement commits the surrounding transaction implicitly, so Ecotone carried a workaround
(`ImplicitCommit::isImplicitCommitException()`) that string-matched the driver's error message and swallowed the
resulting commit failure. Deduplication additionally special-cased PostgreSQL, because only there could it insert its
row before running the handler without risking that insert being committed early by a table-creation statement later
in the same transaction.

**Now: Ecotone never creates a table while it handles a message, on any engine.** A table is created in exactly two
places:

- **`ecotone:migration:database:setup --initialize`** — or its programmatic twin
  (`DatabaseSetupManager` / `DatabaseSetupManagerRegistry`), or `--sql` fed to your own migration tool;
- **the test setup action, `$ecotone->setupDatabaseTables()`**, in an `EcotoneLite` flow test. The flow-test bootstrap
  (`bootstrapFlowTesting()`) calls it itself, for every connection the test
  registers, so a flow test does not create tables by hand.

Everywhere else — storing a dead letter, deduplicating a message, writing a document, appending events, reading the
tag index, a projection's state, sending to or receiving from a DBAL message channel (§8b) — a missing table raises a
`ConfigurationException` naming the feature, the table, and the exact command (or, without a console, the code) to
run for the integration your application is running under. The message is the same on PostgreSQL, MySQL, MariaDB and
SQLite: whether a table appeared mid-message no longer depends on the database underneath.

Reads are included. **Before:** `DeadLetterGateway::list()` and `count()` answered `[]` and `0` for a dead-letter
table that was never set up, and the DBAL `DocumentStore`'s reads and deletes (`findDocument()`, `getDocument()`,
`getDocumentVersion()`, `getAllDocuments()`, `countDocuments()`, `deleteDocument()`, `dropCollection()`) answered
`null`, `0`, `[]`, `DocumentNotFound` or nothing. **Now:** they raise the same `ConfigurationException`. **How to
adapt:** set the tables up; code that relied on an empty answer from a missing table was reading a configuration
mistake as data. Ecotone no longer asks the database whether a table exists before using it, so none of these
operations pays a schema query any more: the statement runs, and a missing table is reported from its failure.

`ImplicitCommit` is gone, `DbalTransactionInterceptor` raises a hard error again if a commit genuinely fails, and one
transaction wraps the whole message on every driver — including MySQL and MariaDB. Deduplication's concurrency
guarantee (a handler running twice for the same message collides on the primary key instead of running twice) works
on every driver, not just PostgreSQL. Deduplication cleanup runs on its own endpoint, outside your handler's
transaction, so it no longer holds row locks while your handler runs.

The removed configuration, one by one:

- **`DbalConfiguration::withAutomaticTableInitialization()` is removed**, with
  `isAutomaticTableInitializationEnabled()`. **Before:** the switch for creating tables on first use, on by default:
  with no call, the dead letter, deduplication, document store, DBAL channel and event store tables were each created
  by the first message that needed them, on every engine. `withAutomaticTableInitialization(false)` turned that off,
  leaving the tables to `ecotone:migration:database:setup --initialize`. **Now:** runtime creation is gone on every
  engine, so there is nothing left to switch — every application is in the position `false` put it in. **How to
  adapt:** delete the call, and run `ecotone:migration:database:setup --initialize` in your deploy (see below) — an
  application that relied on the default `true` has to add this step, or its first message fails on a missing table.
  In a flow test nothing replaces it: the bootstrap sets the tables up. A test that passed
  `false` to watch a missing table be refused passes
  `testConfiguration: TestConfiguration::createWithDefaults()->withDatabaseTablesSetUpOnBootstrap(false)` to
  `bootstrapFlowTesting()` instead, and calls `$ecotone->setupDatabaseTables()`
  when it wants the tables.
- **`AutoCreateLevel` and `DbalConfiguration::withAutoCreateLevel()` never shipped.** They existed only in pre-release
  2.0 builds, between `withAutomaticTableInitialization()` and its removal; 1.x never had them. **How to adapt:** only
  code written against a pre-release build has anything to do: delete `->withAutoCreateLevel(...)` and the
  `use Ecotone\Api\Dbal\AutoCreateLevel;` line.
- **`EventSourcingConfiguration::withInitializeEventStoreOnStart()` is removed**, with `isInitializedOnStart()`, and
  `LazyProophEventStore::INITIALIZE_ON_STARTUP`, its default, went with the Prooph store (§4). **Before:** on by default; `false` stopped the
  event store creating its tables on first append even while `withAutomaticTableInitialization()` was on — the two
  were AND-ed. It was not deprecated. **Now:** gone with what it modified. **How to adapt:** delete the call; stream
  tables come from the setup command like every other table.
- **`DbalConfiguration::withDocumentStore()` loses its `initializeDatabaseTable` parameter**, and
  `isInitializeDbalDocumentStore()` is removed. **Before:** `false` stopped the document store creating its table on
  first use even with `withAutomaticTableInitialization()` on. **Now:** it never creates it. **How to adapt:** drop the
  argument; it was the fourth positional one, so a positional call passing the arguments after it moves them one place
  left — or switch to named arguments.
- **`withDocumentStore()`'s `enableDocumentStoreStandardRepository` parameter is renamed
  `enableDocumentStoreStateStoredRepository`**, and `isEnableDocumentStoreStandardRepository()` is renamed
  `isEnableDocumentStoreStateStoredRepository()`, following `StandardRepository` → `StateStoredRepository` (§7). No
  alias is kept. **Before:** `withDocumentStore(enableDocumentStoreStandardRepository: true)`. **Now:** that call fails
  with PHP's `Unknown named parameter $enableDocumentStoreStandardRepository`. **How to adapt:**
  `withDocumentStore(enableDocumentStoreStateStoredRepository: true)`; the behaviour is unchanged.
- **A database event store without the DBAL module is refused at bootstrap.** **Before:** enabling
  `ModulePackageList::EVENT_SOURCING_PACKAGE` without `ModulePackageList::DBAL_PACKAGE` booted, and the first append
  failed on a missing event stream table whose instructions named `DatabaseSetupManager` and
  `ecotone:migration:database:setup` - both the DBAL module's, so neither existed. **Now:** the application refuses to
  start with a `ConfigurationException` that names the module to add. **How to adapt:** add
  `ModulePackageList::DBAL_PACKAGE` (`'dbal'` in `enabledModulePackageNames` — the Symfony bundle option, the
  `config/ecotone.php` key or the `EcotoneConfig` argument). A flow test given no database connection keeps its
  events in memory and needs neither.
- **New: `FlowTestSupport::setupDatabaseTables()`.** **Before:** 1.x had no such method: a flow test got its tables
  the way the application did, created on first use. (Pre-release 2.0 builds called it `initializeDatabase()`, and it
  caught every `InvalidArgumentException` and returned, so a test without the DBAL module, or a setup that failed
  half-way, carried on and failed later on a confusing missing-table error.) **Now:** it creates every
  table the test uses, on every connection that holds one, and refuses with what to do instead: with no module that
  keeps tables, it says to enable `ModulePackageList::DBAL_PACKAGE` or remove the call; with a used feature on a
  connection the test does not register, it names the feature and the connection reference to register.
  **How to adapt:** from 1.x, nothing — the bootstrap makes the call itself, so a
  test needs it only after opting out with `withDatabaseTablesSetUpOnBootstrap(false)`. Code written against a
  pre-release build renames `initializeDatabase()` to `setupDatabaseTables()`, and most such calls can go.

**How to adapt an application:**

- Add `ecotone:migration:database:setup --initialize` to your deploy pipeline (or repeat `--feature` for a
  subset: `--feature=deduplication --feature=dead_letter`; one value is one feature, so a comma-separated list is
  read as a single unknown feature name). It is the only way tables get created outside tests, on every engine — or use `--sql` to feed your own
  migration tool.
  — Symfony: `bin/console ecotone:migration:database:setup --initialize`
  — Laravel: `php artisan ecotone:migration:database:setup --initialize`
  — Tempest: `./tempest ecotone:migration:database:setup --initialize`
  — EcotoneLite / standalone: `$messagingSystem->getServiceFromContainer(DatabaseSetupManager::class)->initializeAll();`
- Add `--missing` to list only the tables that do not exist yet, or that 1.x created without a column 2.0 requires
  (`version` on `ecotone_document_store` and `ecotone_projection_state`, the partition columns on `ecotone_error_messages`
  when `#[PartitionDeadLetter]` is used, the aggregate columns of a `simple` stream on MySQL and MariaDB, §4), instead of every used feature. Combine it with
  `--sql` (`ecotone:migration:database:setup --missing --sql`) to get the `CREATE TABLE` and `ALTER TABLE` statements for
  only what's missing — the shape you want when pasting into an existing migration, rather than dumping SQL for tables
  you already created. `--initialize` creates tables and never alters one: it answers `Columns missing` for such a table.
- Run the setup again after deleting an event stream: `EventStore::delete()` drops the stream's table, and nothing
  recreates it on the next append any more. A stream no `#[Stream]` (and no aggregate) declares has no table the setup
  creates, so reaching it is a configuration mistake, refused with a `ConfigurationException` that names the stream,
  the `#[Stream('<name>')]` to add, the setup command and the streams that are declared: **at bootstrap** for a
  projection reading it through `#[FromStream('<name>')]`, and on `EventStore::appendTo()` for a name only known at
  runtime, once the append finds no table (a table your own migration created keeps working). Both apply to the database event store; the in-memory event store of a flow test has no tables, and
  still opens a stream on its first append. **How to adapt:** add `#[Stream('<name>')]` to the class that owns the
  stream's events — an event-sourced aggregate or any class Ecotone scans — or `#[EmitToStream('<name>')]` to the
  projection that emits to it, or return `StreamConfiguration::create('<name>')` from a `#[ServiceContext]` method, and run
  the setup.
- In an `EcotoneLite` flow test, nothing: the bootstrap sets up the tables of every connection the test registers.
  A test that must see a table missing opts out with
  `TestConfiguration::createWithDefaults()->withDatabaseTablesSetUpOnBootstrap(false)`; a Symfony, Laravel or Tempest
  kernel test, which does not go through the `EcotoneLite` bootstrap, runs the setup command in its own set-up.

Reading an event stream raises too. `EventStore::load()` and
`EventStore::loadAggregateEvents()` used to probe `information_schema` on every call and answer "no events" when the
stream table was absent, which turned a missing `ecotone:migration:database:setup` into an `AggregateNotFoundException`
for an aggregate whose events were never readable in the first place. **They raise the same `ConfigurationException`
as every other missing table**, and the probe they paid for on every aggregate load is gone. Projections reading a
stream table that does not exist raise it too, instead of reporting themselves up to date against a stream nobody
created. Event-sourced aggregate command handlers, `#[Fetch]`, `Repository::getFor()` and partitioned and global
projections all surface it. `EventStore::hasStream()` is unchanged: it answers whether the stream exists, so it still
returns `false` rather than raising.

`EventStore::hasStream()` is the only read that answers a missing table without raising. To list the tables that are
absent, run `ecotone:migration:database:setup --missing`.

Dropping a table is DDL too, and one runs when your code asks for it: `EventStore::delete()` drops the stream's table.
On MySQL and MariaDB, calling it while a database transaction is open — from a command handler, an asynchronous
handler or a `#[ConsoleCommand]`, each of which runs inside one by default, or from a `#[ProjectionReset]` handler,
which always runs inside the projection's own transaction — raises a `ConfigurationException` before anything is
dropped. Before, the `DROP TABLE` committed everything the message had written, and the message then failed at commit
with "There is no active transaction". Outside a transaction `delete()` works on every engine, and on PostgreSQL and
SQLite it also works inside one, because DDL is transactional there.

- Deduplication cleanup: run the endpoint with `ecotone:run ecotone.deduplication.cleanup` on a schedule (a
  Kubernetes CronJob, Supervisor timer, or your own scheduler), or keep using
  `ecotone:deduplication:remove-expired-messages` if you already trigger it from your own cron. Both call the same
  code; neither runs inside your handler's transaction any more.
- Remove any application code that relied on the implicit commit (for example, DDL issued from inside a handler on
  MySQL) — it is no longer swallowed, and a genuinely failing commit now throws.
- On MySQL/MariaDB, delete an event stream outside any database transaction: mark the handler or `#[ConsoleCommand]`
  that calls `EventStore::delete()` with `#[WithoutDatabaseTransaction]`, or turn the transaction off for that entry
  point with `DbalConfiguration::withTransactionOnCommandBus(false)`, `withTransactionOnAsynchronousEndpoints(false)`
  or `withTransactionOnConsoleCommands(false)`. A projection that deletes the stream it emits to does it in
  `#[ProjectionDelete]`, not `#[ProjectionReset]`, and is deleted before it is rebuilt — through
  `ecotone:projection:delete`, which like `ecotone:projection:init` and `ecotone:projection:backfill` runs outside the
  console-command transaction — and `ecotone:migration:database:setup --initialize` recreates the dropped stream table
  before the rebuild emits into it again.
- `#[ProjectionInitialization]` runs only when the projection is initialized, never while Ecotone handles a message.
  **Before:** the first event of a projection that nobody had initialized ran its `#[ProjectionInitialization]` inside
  that event's transaction — the command's, or the asynchronous endpoint's — so DDL in it committed implicitly on
  MySQL/MariaDB and the event failed with `There is no active transaction`; a partitioned projection ran it again for
  every new partition. **Now:** `ecotone:projection:init <name>` (or `--all`) runs it once, outside any transaction,
  and records the projection as initialized; running the command again leaves an initialized projection as it is, so
  it belongs in every deployment, after `ecotone:migration:database:setup`. A new partition of an initialized
  projection only gets its position recorded. An event reaching a projection that was never initialized is refused
  with a `ConfigurationException` naming the projection and the command. `#[ProjectionDeployment(manualKickOff: true)]`
  keeps its meaning for an initialized projection: it waits for `ecotone:projection:backfill` before projecting.
  **How to adapt:** add `ecotone:projection:init --all` to your deployment, or create what your projections project
  into in your own migrations and initialize them the same way. An EcotoneLite flow test initializes every projection
  on bootstrap together with the database tables, and `$ecotone->setupDatabaseTables()` does too —
  `setupDatabaseTables(initializeProjections: false)` sets up the tables only.
- **Before (early 2.0):** `ecotone:projection:init` and `ecotone:projection:delete` ran inside the console-command
  transaction, so a projection whose `#[ProjectionInitialization]` or `#[ProjectionDelete]` issues DDL failed on
  MySQL/MariaDB with `There is no active transaction`; and `ecotone:projection:init` left a global projection's state
  unrecorded, so its first event ran the initialization handler again, inside the command's transaction.
  **Now:** both commands run outside the console-command transaction, as `ecotone:projection:backfill` already did,
  and `ecotone:projection:init` records a global projection's state, so its first event does not initialize it again.
  **How to adapt:** drop `withTransactionOnConsoleCommands(false)` if you set it only for these commands.
- **Before:** a synchronous `#[CommandHandler]` marked `#[WithoutDatabaseTransaction]` was only honoured when it ran
  through a `#[ConsoleCommand]` or an asynchronous endpoint. Dispatched through `CommandBus` (`send()` /
  `sendWithRouting()`), the transaction was still opened around the whole gateway call before routing picked a
  handler, so the attribute had no effect there — a handler doing its own DDL still hit MySQL/MariaDB's implicit
  commit despite being marked `#[WithoutDatabaseTransaction]`.
  **Now:** `#[WithoutDatabaseTransaction]` is honoured for command handlers reached through `CommandBus`, whether
  dispatched with `send()` (routed by the command's class) or `sendWithRouting()` (routed by an explicit routing key).
  **How to adapt:** nothing to change in application code — mark the handler `#[WithoutDatabaseTransaction]` as
  documented and it is skipped regardless of whether it is called directly, through a console command, an
  asynchronous endpoint, or the command bus via `send()` / `sendWithRouting()`.

### 8a. The setup CLI covers every connection Ecotone knows about at configuration time

**Before (early 2.0):** `ecotone:migration:database:setup` was wired to a single `DatabaseSetupManager`, bound to
whichever connection `DbalConfiguration::withDefaultConnectionReferenceNames()` (or the DBAL default) resolved to. A
feature declared on any other connection — most commonly an event stream declared with
`StreamConfiguration::create('orders_stream')->withConnection('secondary')` — was written to and read from correctly, but its
table was invisible to the command: absent from the status table, `--sql`, and `--missing`, and the missing-table
`ConfigurationException` told you to run a command that only ever touched the default connection.

**Now:** Ecotone builds one `DatabaseSetupManager` per connection it can see declared in your configuration — the
default connection(s), plus the connection named by every feature that accepts one
(`StreamConfiguration`, `DbalConfiguration::withDeduplication()`, `withDeadLetter()`, `withDocumentStore()`, and each
`CustomDeadLetterGateway`'s connection) — and a
`DatabaseSetupManagerRegistry` that holds all of them. `DatabaseSetupManager::class` still resolves to the default
connection's manager for backward compatibility.

- **Status output names the connection.** `ecotone:migration:database:setup` (and `--sql`, `--missing`) now show a
  `Connection` column; the same feature name can appear more than once, once per connection it is declared on.
- **`--connection=<reference>`** scopes any invocation (status, `--sql`, `--missing`, `--initialize`, and
  `ecotone:migration:database:delete`) to one connection. Omitting it covers every connection Ecotone knows about —
  the default invocation does not silently skip a secondary connection any more.
  ```
  bin/console ecotone:migration:database:setup --initialize --feature=event_stream --connection=secondary
  ```
- **The missing-table exception names the connection** whenever the table is not on the default one, and its
  suggested command carries the matching `--connection=` flag (or, without a console, calls
  `DatabaseSetupManagerRegistry::getManagerFor('secondary')` instead of the default-connection-only
  `DatabaseSetupManager`):
  ```
  The 'orders_stream' table required by the 'event_stream' feature does not exist on connection 'secondary'.
  Run:
    bin/console ecotone:migration:database:setup --initialize --feature=event_stream --connection=secondary
  ```
- **Multi-tenant connections are covered tenant by tenant.** When a connection Ecotone knows about is a
  multi-tenant one (`MultiTenantConfiguration`), every invocation runs against the database of each tenant in its
  `tenantToConnectionMapping`, plus its default connection, each physical connection once. `--initialize` creates the
  missing tables in every tenant database; `ecotone:migration:database:delete` drops them in every one; the status
  table reports a feature `Initialized` only when every tenant database has its table; and `--sql` prints each
  tenant database's statements under a `-- connection '<reference>'` line, since tenants may run different engines.
  `--connection=` takes the multi-tenant reference, not a tenant's own. The tenant list is the configured mapping,
  not header-driven discovery: a tenant added later is provisioned by running the command again. If one tenant
  database is unreachable, the command stops with that connection's error; the tables already created stay, and
  running it again finishes the rest, since it skips tables that exist. Early 2.0 refused here with `Lack of context
  about tenant in Message Headers`.
- **`DatabaseSetupManager` is `final`.** Nothing in Ecotone extended it; an application that did composes it instead.
- This generalizes beyond event streams: any table manager whose feature is configured on a non-default connection —
  today that is deduplication, dead letter and the document store, alongside event streams — is now covered the same
  way. `message_queue` (DBAL-backed channels/publishers) and `projection_state` are still tied to the default
  connection; they do not yet accept a per-feature `connectionReferenceName`.

### 8b. DBAL message channels no longer create the `enqueue` table

**Before:** a DBAL-backed message channel (`DbalBackedMessageChannelBuilder`) or a DBAL message publisher created the
`enqueue` table on its first send or receive, when it found it missing (on PostgreSQL and SQLite under the test
bootstraps' `AutoCreateLevel::CreateOnly`; in 1.x, everywhere). **Now:** it never does. A channel that finds the table
missing — on its first send, its first receive, or its declare-on-startup check — raises the missing-table
`ConfigurationException` naming the `message_queue` feature, the `enqueue` table and the command to run, on every
engine. This is the change most likely to break an upgrade: an application whose queue table used to appear by itself
now needs the setup command before its first message.

**How to adapt:** run `ecotone:migration:database:setup --initialize` (or `--feature=message_queue` for this table
alone, or `--sql` for your migration tool) in your deploy before the application sends or consumes its first DBAL
message — the same step §8 asks for every other table. `DbalBackedMessageChannelBuilder::withAutoDeclare()` keeps its
name and still checks for the table before the channel's first send or receive, but checking is all it does now. An `EcotoneLite` flow
test needs nothing: its bootstrap sets the table up.

## 9. Changed defaults

| Setting | 1.x default | 2.0 default | Where to override |
|---|---|---|---|
| JMS: serialize `null` properties | off | on | `JMSConverterConfiguration::createWithDefaults()->withDefaultNullSerialization(false)` |
| JMS: native enum support | off | on; an enum with a `#[Converter]` still uses it | `->withDefaultEnumSupport(false)` |
| JMS: `DateTime` / `DateTimeImmutable` format | `Y-m-d\TH:i:sP` (seconds) | `Y-m-d\TH:i:s.uP` (microseconds); payloads stored in the old format still deserialize | a `#[Converter]` for `DateTimeInterface`, as before |
| `SimpleMessageChannelBuilder::createQueueChannel()` delayable | `false` | `true` | `createQueueChannel('x', delayable: false)` |
| `ExecutionPollingMetadata::createWithTestingSetup()` messages handled | 1 | 100 | `createWithTestingSetup(handledMessageLimit: 1)` |
| `ExecutionPollingMetadata::withTestingSetup()` messages handled | 1 | 100 | `withTestingSetup(handledMessageLimit: 1)` |
| `PollingMetadata::withTestingSetup()` messages handled | 1 | 100 | `withTestingSetup(handledMessageLimit: 1)` |
| Instant retries on asynchronous endpoints | disabled | enabled (3 retries, so up to 4 handler invocations per delivery) when `DbalConfiguration` runs asynchronous endpoints in a database transaction (its default), except an endpoint in `withoutTransactionOnAsynchronousEndpoints()` or a handler with `#[WithoutDatabaseTransaction]`; an asynchronous projection, which manages its own transaction, always; a `#[Polling]` projection, whose endpoint is an asynchronous endpoint, on the same condition as any other; anything else not, and not a consumer started inside a transaction already open (§14) | `InstantRetryConfiguration::createWithDefaults()->withAsynchronousEndpointsRetry(false)`, or `(true)` to retry without a transaction |
| Instant retries on the command bus | disabled | enabled (3 retries, every exception except the two never retried, see below) when `DbalConfiguration` runs the command bus in a database transaction (its default), except a command whose handler has `#[WithoutDatabaseTransaction]` or that is sent inside a transaction already open (§14); without one not | `InstantRetryConfiguration::createWithDefaults()->withCommandBusRetry(false)`, or `(true)` to retry without a transaction |
| Kafka publisher: how long librdkafka tries to deliver a message (`message.timeout.ms`) | 8000 configured, 300000 applied (see §14) | 20000 | `KafkaPublisherConfiguration::createWithDefaults()->setConfiguration('message.timeout.ms', '...')` |
| Kafka publisher: how long librdkafka waits for a request (`request.timeout.ms`) | 15000 configured, 30000 applied (see §14) | 10000 | `->setConfiguration('request.timeout.ms', '...')` |
| Kafka publisher: how long a publish waits for delivery confirmation | 12000 fixed | `message.timeout.ms` + `request.timeout.ms` + 1000, 31000 by default | `->withHighThroughputPublishing(confirmationTimeoutInMilliseconds: ...)` |
| Module packages | all except explicitly skipped | Core + Asynchronous + what `enabledModules:` lists; when it is not given, all installed packages load | `EcotoneLite::bootstrap(..., enabledModules: [...])`, or the framework key `enabledModulePackageNames` |

A `#[Converter]` registered for an enum takes precedence over the native enum support, in each direction it is registered
for, on single properties and on lists (`@var Status[]`), so events, documents and messages that 1.x wrote through it read
back unchanged. An enum, or a direction, without a converter uses the backing value, or the case name of a pure enum.
A list of enums without a converter, which 1.x could write but not read, reads back as well.
**Who is affected:** an application that already switched `withDefaultEnumSupport(true)` on in 1.x *and* registers a
converter for an enum. 1.x skipped that converter for enum properties and stored the backing value; 2.0 calls it. **How to
adapt:** make the converter accept the stored backing value too, or remove it when the backing value is the format you want.

Test-suite impact of the new defaults:
- A `DateTimeImmutable` round-trips through a JSON-serialized channel, event store or document store with its microseconds, so
  a comparison such as `$updatedAt > $createdAt` holds on both sides of an asynchronous channel. A test asserting the serialized
  string sees `2021-01-01T12:00:00.000000+00:00` where it saw `2021-01-01T12:00:00+00:00`.
- A test that asserted "exactly one message handled per `run()`" now sees up to 100; pass
  `ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1)`, or
  `->withTestingSetup(handledMessageLimit: 1)` on an `ExecutionPollingMetadata` it already builds (or
  `--handledMessageLimit=1` on `ecotone:run`).
- Instant retry never retries a `ConfigurationException`, whatever `InstantRetryConfiguration` or `#[InstantRetry]` lists:
  a missing table, a refused setup or an uninitialized projection fails the same way on every attempt, so it reaches the
  caller or the error channel on the first one. The same holds for an `InvalidMessageHeaderException`: a header without a
  name or a value a channel cannot read does not change between two attempts. Delayed retries and the error channel take
  both as before.
- A flow test applies the instant-retry defaults of the two rows above too. A test that expected the first consumer run to fail
  and a second run to succeed now sees the failure retried instantly inside the first run, and a test that expects a command or
  a consumer to fail runs it up to 4 times before the failure reaches it. Switch the defaults off for such a test with
  `testConfiguration: TestConfiguration::createWithDefaults()->withDefaultInstantRetries(false)` — an `InstantRetryConfiguration`
  the test sets still applies — or assert the retried outcome.
- Instant retries multiply the delayed ones: `ErrorHandlerConfiguration` counts *deliveries*, and each delivery runs the
  handler up to `1 + asynchronousRetryTimes` times before the error channel sees it. With the default of 3 instant retries and a
  `RetryTemplateBuilder` of 3 retries, a message that always fails runs its handler 16 times before it reaches the dead letter.
  The dead-letter log line and the final `MessageHandlingException` name both budgets: `4 failed deliveries (1 initial + 3
  retries), each delivery tried up to 4 times by instant retry (InstantRetryConfiguration): up to 16 handler invocations`.

Delayable channels change in-memory behaviour: a message sent with `delay` is not visible to `run()` until the
clock passes the delay. Use `$ecotone->advanceTimeBy(Duration::seconds(5))->run('x')` (§15)
or `TestConfiguration::createWithDefaults()->withSpyOnChannel()` to assert delayed messages.

## 10. Aggregate identifier resolution for queued messages (unchanged)

Consumer-side identifier resolution stays as it was in 1.x: when a message reaches an aggregate handler without the
`aggregate.id` header, the identifier is resolved again from the payload at consumption time. This also covers messages
whose `aggregate.id` is supplied by a `#[Before]` or `#[Presend]` interceptor rather than by the sending bus.

**How to adapt:** Nothing. Queues produced by older Ecotone versions do not need draining.

## 11. Routing keys and channel names

**Before:** An asynchronous channel name could not be equal to a routing key of a handler.

**Now:** a handler's routing key may equal an asynchronous channel name; sending through the bus by that routing key
(`sendWithRouting()`, `publishWithRouting()`) reaches the handler. Routing keys are not a separate namespace from
channels, though: a `#[CommandHandler]` or `#[QueryHandler]` routing key still registers a message channel of the same
name, which a `#[BusinessMethod]` gateway, an `outputChannelName` or a direct channel send reaches.

**How to adapt:** Nothing; remove workarounds that renamed channels to avoid the clash.

## 12. Framework configuration: `ServiceContext` only

**Before:** Symfony `config/packages/ecotone.yaml`, Laravel `config/ecotone.php` and Tempest `EcotoneConfig` each
exposed most `ServiceConfiguration` options (`serviceName`, `defaultSerializationMediaType`, `defaultErrorChannel`,
`defaultMemoryLimit`, `defaultConnectionExceptionRetry`, `headersInLogContext`, `failFast`, `cacheConfiguration`), and
`ServiceConfiguration` also carried the discovery settings (`withNamespaces()`, `withEnvironment()`,
`withEnabledModulePackageNames()`, `withLicenceKey()`, `withExtensionObjects()`, `withCacheDirectoryPath()`). A
`ServiceConfiguration` returned from a `#[ServiceContext]` method was merged into the framework's one, and only its
serialization media type and default error channel survived the merge; every other value set there was ignored.

**Now:** `ServiceConfiguration` is an extension object like `DbalConfiguration`: it holds the application settings
only - `withServiceName()`, `withDefaultSerializationMediaType()`, `withDefaultErrorChannel()`,
`withConsumerMemoryLimit()`, `withConnectionRetryTemplate()`, `withHeadersInLogContext()`,
`withPayloadInFailureLogs()` - and is returned from exactly one `#[ServiceContext]` method (or passed once in
`EcotoneLite`'s `extensionObjects:`). Nothing is merged: a second one is refused at bootstrap, naming both origins:
`ConfigurationException: Ecotone was given more than one ServiceConfiguration: App\Billing::first() and
App\Shipping::second() each return one. Ecotone reads exactly one ServiceConfiguration, so it cannot tell which
serviceName, defaultSerializationMediaType, defaultErrorChannel, defaultMemoryLimit, connectionRetryTemplate,
headersInLogContext or withPayloadInFailureLogs to apply. Keep one #[ServiceContext] method returning
ServiceConfiguration::createWithDefaults() and move every with*() call onto it.`

The framework configuration keeps only what has to be known before the `#[ServiceContext]` methods can be found:
`namespaces`, `loadSrcNamespaces` / `loadAppNamespaces`, `enabledModulePackageNames`, `test` and `licenceKey`. The
environment comes from the framework. `failFast` is gone (it was read nowhere) and `cacheConfiguration` is gone: the
dumped container is reused as is in the production environment, or when the framework caches its own configuration
(Laravel after `config:cache`, Tempest with `DISCOVERY_CACHE=true`), and rebuilt whenever a scanned file changes
otherwise. Symfony's kernel cache always owned the Ecotone container, so nothing changes there. A removed key is
refused with its replacement:
`ConfigurationException: Ecotone does not recognise the \`defaultErrorChannel\` key in config/ecotone.php. Since Ecotone
2.0 it is set on ServiceConfiguration, returned from a #[ServiceContext] method:
ServiceConfiguration::createWithDefaults()->withDefaultErrorChannel('errorChannel'). Move it there and remove the key.
The keys Ecotone reads in config/ecotone.php are: enabledModulePackageNames, licenceKey, loadAppNamespaces, namespaces, test.`

`EcotoneLite` takes the discovery settings as parameters instead of a `configuration:` object: `extensionObjects:`,
`enabledModules:`, `licenceKey:`, `namespaces:`, `environment:` and `cacheDirectoryPath:`. There is no catalog
parameter: `withLoadCatalog('src')` becomes `namespaces: ['App']`, the namespace your composer autoload maps to that
directory, and the scan reads the same files.

**How to adapt:**

```php
final class EcotoneConfiguration
{
    #[ServiceContext]
    public function service(): ServiceConfiguration
    {
        return ServiceConfiguration::createWithDefaults()
            ->withServiceName('billing')
            ->withDefaultSerializationMediaType(MediaType::APPLICATION_JSON)
            ->withDefaultErrorChannel('errorChannel');
    }
}
```

Delete the corresponding keys from `ecotone.yaml` / `config/ecotone.php` / `EcotoneConfig`. In tests, replace the
`configuration:` argument:

```php
// Before
EcotoneLite::bootstrapFlowTesting(
    [OrderService::class],
    [new OrderService()],
    ServiceConfiguration::createWithDefaults()
        ->withEnabledModulePackageNames([ModulePackageList::DBAL_PACKAGE])
        ->withDefaultErrorChannel('errorChannel')
        ->withExtensionObjects([SimpleMessageChannelBuilder::createQueueChannel('orders')])
        ->withLicenceKey($licenceKey),
);

// Now
EcotoneLite::bootstrapFlowTesting(
    [OrderService::class],
    [new OrderService()],
    extensionObjects: [
        ServiceConfiguration::createWithDefaults()->withDefaultErrorChannel('errorChannel'),
        SimpleMessageChannelBuilder::createQueueChannel('orders'),
    ],
    enabledModules: [ModulePackageList::DBAL_PACKAGE],
    licenceKey: $licenceKey,
);
```

## 13. Public API moved to `Api` namespaces, split into `Attribute` / `ExtensionObject` / `Gateway` / module sub-namespaces

**Before:** User-facing attributes and configuration objects lived in module namespaces
(`Ecotone\Messaging\Attribute\*`, `Ecotone\Modelling\Attribute\*`, `Ecotone\Projecting\Attribute\*`, `Ecotone\Dbal\Attribute\*`,
`Ecotone\Messaging\Config\ServiceConfiguration`, `Ecotone\Dbal\Configuration\DbalConfiguration`, ...).

**Now:** Everything you are meant to reference from application code — attributes, `#[ServiceContext]` extension
objects, and gateways/buses alike — lives under `Ecotone\Api`, organized by kind:
- attributes that are cross-cutting messaging/modelling vocabulary → `Ecotone\Api\Attribute\*`
  (e.g. `Ecotone\Api\Attribute\CommandHandler`, `Ecotone\Api\Attribute\EventHandler`, `Ecotone\Api\Attribute\Asynchronous`,
  `Ecotone\Api\Attribute\Aggregate`, `Ecotone\Api\Attribute\Saga`, `Ecotone\Api\Attribute\Header`)
- configuration/extension-object value objects → `Ecotone\Api\ExtensionObject\*`
  (e.g. `Ecotone\Api\ExtensionObject\ServiceConfiguration`, `Ecotone\Api\ExtensionObject\PollingMetadata`,
  `Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder`, `Ecotone\Api\ExtensionObject\DistributedServiceMap`)
- gateway interfaces → `Ecotone\Api\Gateway\*`
  (e.g. `Ecotone\Api\Gateway\CommandBus`, `Ecotone\Api\Gateway\EventBus`, `Ecotone\Api\Gateway\QueryBus`,
  `Ecotone\Api\Gateway\DistributedBus`, `Ecotone\Api\Gateway\DocumentStore`, `Ecotone\Api\Gateway\MessagePublisher`)
- classes that belong to a feature sub-module → `Ecotone\Api\<Module>\*`, flat inside the module with **no** further
  `Attribute`/`ExtensionObject`/`Gateway` segment (e.g. `Ecotone\Api\Projecting\Projection`,
  `Ecotone\Api\Projecting\ProjectionDelete`, `Ecotone\Api\Projecting\ProjectionStateGateway`) — a module-scoped class stays
  flat inside its module even when it would otherwise be an attribute or extension object
- classes belonging to another Composer package → `Ecotone\Api\<Package>\*`, and only split into kind sub-namespaces
  when that package's own `Api` dir mixes enough kinds to warrant it — today only `Dbal` does
  (`Ecotone\Api\Dbal\Attribute\DbalWrite`, `Ecotone\Api\Dbal\ExtensionObject\DbalConfiguration`,
  `Ecotone\Api\Dbal\Gateway\DeadLetterGateway`); every other package (`Amqp`, `Kafka`, `Redis`, `Sqs`, `Symfony`,
  `Laravel`, `Tempest`, `DataProtection`, `JMSConverter`, `EventSourcing`) stays flat, e.g.
  `Ecotone\Api\Amqp\AmqpBackedMessageChannelBuilder`, `Ecotone\Api\Kafka\KafkaMessageChannelBuilder`,
  `Ecotone\Api\Laravel\LaravelConnectionReference`, `Ecotone\Api\Symfony\SymfonyConnectionReference`,
  `Ecotone\Api\Tempest\TempestConnectionReference`, `Ecotone\Api\EventSourcing\EventSourcingConfiguration`,
  `Ecotone\Api\JMSConverter\JMSConverterConfiguration`, `Ecotone\Api\Redis\*`, `Ecotone\Api\Sqs\*`,
  `Ecotone\Api\DataProtection\*`

New classes, not renamed from 1.x, follow the same rules: DCB's attributes (`#[EventTag]`, `#[DecisionModel]`,
`#[DecisionBoundary]` — cross-cutting modelling vocabulary, same precedent as `#[EventSourcingAggregate]`) are
`Ecotone\Api\Attribute\*`; its core interfaces and value objects (`EventCriteria`, `AppendCondition`,
`DecisionModelConcurrencyException`) are module-scoped, `Ecotone\Api\EventSourcing\*` — living in
core (`packages/Ecotone`) even though that namespace is also where `PdoEventSourcing`'s own `Api` classes
(`EventSourcingConfiguration`, `Stream`) live; Composer merges both packages' directories under the one namespace.

Classes outside `Api` are `@internal` and may change in minor versions. `DistributedServiceMap` and `DistributedBusHeader` (formerly
`Ecotone\Modelling\Api\Distribution\*`) become `Ecotone\Api\ExtensionObject\DistributedServiceMap` and
`Ecotone\Api\Gateway\DistributedBusHeader`; `KafkaHeader` (formerly `Ecotone\Kafka\Api\KafkaHeader`) becomes
`Ecotone\Api\Kafka\KafkaHeader`, consistent with every other Kafka class (Kafka's `Api` dir is small enough to stay flat).

**The Kafka broker's default container id changes with its class.** Kafka consumers and publishers look the broker up
by `brokerConfigurationReference`, whose default is `KafkaBrokerConfiguration::class` — so the default id moves from
`Ecotone\Kafka\Configuration\KafkaBrokerConfiguration` to `Ecotone\Api\Kafka\KafkaBrokerConfiguration`. Code that
registers the broker with `KafkaBrokerConfiguration::class` follows the move once its import is updated; a broker
registered under the old id as a string (a Symfony service id, a Laravel binding) or a `brokerConfigurationReference`
passed as the old string is no longer found. Register it under the new id.

**The gateways' container ids change with their classes too.** Ecotone registers each gateway below — and the clock —
under its interface's `::class`, so its container id is the class's FQCN and moves with it. No alias is kept under the
1.x id:

| Service | 1.x id | 2.0 id | Defaults that follow it |
|---|---|---|---|
| `CommandBus` | `Ecotone\Modelling\CommandBus` | `Ecotone\Api\Gateway\CommandBus` | |
| `EventBus` | `Ecotone\Modelling\EventBus` | `Ecotone\Api\Gateway\EventBus` | |
| `QueryBus` | `Ecotone\Modelling\QueryBus` | `Ecotone\Api\Gateway\QueryBus` | |
| `DistributedBus` | `Ecotone\Modelling\DistributedBus` | `Ecotone\Api\Gateway\DistributedBus` | `DistributedServiceMap::initialize(referenceName:)`, `FlowTestSupport::getDistributedBus()` |
| `MessagePublisher` | `Ecotone\Messaging\MessagePublisher` | `Ecotone\Api\Gateway\MessagePublisher` | the default reference name of `AmqpMessagePublisherConfiguration`, `SqsMessagePublisherConfiguration`, `RedisMessagePublisherConfiguration` and `KafkaPublisherConfiguration`; `getMessagePublisher()` |
| `DocumentStore` | `Ecotone\Messaging\Store\Document\DocumentStore` | `Ecotone\Api\Gateway\DocumentStore` | `DbalConfiguration::withDocumentStore(reference:)` |
| `DeadLetterGateway` | `Ecotone\Dbal\Recoverability\DeadLetterGateway` | `Ecotone\Api\Dbal\Gateway\DeadLetterGateway` | |
| `SerializerGateway` (1.x `Serializer`, renamed; §7) | `Ecotone\Messaging\Gateway\Converter\Serializer` | `Ecotone\Api\Gateway\SerializerGateway` | |
| `EcotoneClockInterface` | `Ecotone\Messaging\Scheduling\EcotoneClockInterface` | `Ecotone\Api\Gateway\EcotoneClockInterface` | |
| `EventStore` (§13b) | `Ecotone\EventSourcing\EventStore` | `Ecotone\Api\EventSourcing\EventStore` | |

**Code that names these by `::class` is unaffected** once its import is updated: a constructor or handler parameter
typed `CommandBus`, `$container->get(CommandBus::class)`, `$app->make(EventStore::class)`,
`$ecotone->getGateway(DeadLetterGateway::class)`, and every default in the last column follow the class. **What breaks
is the 1.x id spelled as a string**: a Symfony `services.yaml` argument or alias such as `'@Ecotone\Modelling\CommandBus'`,
a Laravel `app('Ecotone\EventSourcing\EventStore')` or a binding keyed on the old name, or a publisher, distributed bus or
document store reference passed as the old string. Nothing is registered under the old id any more, so a lookup
fails, and a reference name that was meant to match the default now names a separate service. A clock you registered
yourself under the old `EcotoneClockInterface` id is not the one Ecotone uses: it looks the clock up under the new id
and, finding nothing there, uses its own. Spell the new id, or use `::class`. `EventStore::RAW_REFERENCE` is the
exception: it is a string constant, still `'ecotone.eventSourcing.eventStore.instance'`.

**How to adapt:** Replace the imports using the full old → new mapping in
[`upgrade/namespace-map-2.0.csv`](https://github.com/ecotoneframework/ecotone-dev/blob/2.0/upgrade/namespace-map-2.0.csv)
(two columns, `old_fqcn,new_fqcn`) — a find-and-replace or `sed` over your `use` statements covers it.
Examples:

| 1.x | 2.0 |
|---|---|
| `Ecotone\Modelling\Attribute\CommandHandler` | `Ecotone\Api\Attribute\CommandHandler` |
| `Ecotone\Messaging\Attribute\Asynchronous` | `Ecotone\Api\Attribute\Asynchronous` |
| `Ecotone\Projecting\Attribute\ProjectionV2` | `Ecotone\Api\Projecting\Projection` |
| `Ecotone\Messaging\Config\ServiceConfiguration` | `Ecotone\Api\ExtensionObject\ServiceConfiguration` |
| `Ecotone\Dbal\Configuration\DbalConfiguration` | `Ecotone\Api\Dbal\ExtensionObject\DbalConfiguration` |
| `Ecotone\Amqp\AmqpBackedMessageChannelBuilder` | `Ecotone\Api\Amqp\AmqpBackedMessageChannelBuilder` |
| `Ecotone\Modelling\CommandBus` | `Ecotone\Api\Gateway\CommandBus` |

The full mapping is in `upgrade/namespace-map-2.0.csv`.

### 13a. `MediaType`, `FinalFailureStrategy` and `RetryTemplateBuilder` moved into `Api` too

**Before:** three value objects an application has to write sat in `@internal` namespaces, even though the `Api`
classes that take them are public:

```php
use Ecotone\Messaging\Conversion\MediaType;                              // internal
use Ecotone\Messaging\Endpoint\FinalFailureStrategy;                     // internal
use Ecotone\Messaging\Handler\Recoverability\RetryTemplateBuilder;       // internal

ServiceConfiguration::createWithDefaults()
    ->addExtensionObject(ErrorHandlerConfiguration::create('errorChannel', RetryTemplateBuilder::exponentialBackOff(1000, 2)))
    ->addExtensionObject(SimpleMessageChannelBuilder::createQueueChannel(
        'orders',
        conversionMediaType: MediaType::createApplicationXPHP(),
        finalFailureStrategy: FinalFailureStrategy::STOP,
    ));
```

**Now:** all three are `Ecotone\Api\ExtensionObject\*`, beside the `ServiceConfiguration`,
`ErrorHandlerConfiguration` and `SimpleMessageChannelBuilder` that take them:

```php
use Ecotone\Api\ExtensionObject\MediaType;
use Ecotone\Api\ExtensionObject\FinalFailureStrategy;
use Ecotone\Api\ExtensionObject\RetryTemplateBuilder;
```

| 1.x and early 2.0 | 2.0 |
|---|---|
| `Ecotone\Messaging\Conversion\MediaType` | `Ecotone\Api\ExtensionObject\MediaType` |
| `Ecotone\Messaging\Endpoint\FinalFailureStrategy` | `Ecotone\Api\ExtensionObject\FinalFailureStrategy` |
| `Ecotone\Messaging\Handler\Recoverability\RetryTemplateBuilder` | `Ecotone\Api\ExtensionObject\RetryTemplateBuilder` |

**How to adapt:** replace the three imports. Nothing else changes — same class names, same methods, same enum
cases — except one method on `MediaType`, below.

**`MediaType::getTypeParameter()` is removed.** It returned `Ecotone\Messaging\Handler\Type`, an internal class, so
the one `Api` method an application could call kept it on the public surface. The `type` parameter is still on the
media type; read it as the string it is:

```php
// Before
$mediaType->getTypeParameter();                          // Ecotone\Messaging\Handler\Type, internal
// Now
$mediaType->getParameter(MediaType::TYPE_PARAMETER);    // 'array<App\Order>'
```

`MediaType::TYPE_PARAMETER`, private until now, is public for that call. `hasTypeParameter()` is unchanged.

Only the builder moved, not what it builds: `RetryTemplateBuilder::build()` still returns
`Ecotone\Messaging\Handler\Recoverability\RetryTemplate`, which stays internal because the framework, not the
application, calls `build()`. `MediaType` is also still what `CommandBus`, `QueryBus`, `EventBus`,
`DistributedBus`, `MessagePublisher` and `#[ContentType]` name, which is why it could not stay in `src`: a public
signature was forcing an `@internal` import on every application that used it. The rule this closes is
[conventions rule 12a](.agents/skills/framework-public-api/references/rules.md#12a-the-boundary-holds-in-both-directions).

### 13b. `EventStore` moved into `Api`; `ConversionService` moved in and back out

**Before:** the event store gateway sat in an `@internal` namespace, although an application fetches it:

```php
use Ecotone\EventSourcing\EventStore;                  // internal
```

**Now:** `EventStore` lives beside the `AppendCondition`, `EventCriteria` and `LoadedEvents` it takes and returns,
so a typical usage imports from one namespace:

```php
use Ecotone\Api\EventSourcing\EventStore;
```

| 1.x and early 2.0 | 2.0 |
|---|---|
| `Ecotone\EventSourcing\EventStore` | `Ecotone\Api\EventSourcing\EventStore` |

**How to adapt:** replace the import; the row is in `upgrade/namespace-map-2.0.csv`. Same interface name, same
methods. **The gateway's container id moves with the class**, from `Ecotone\EventSourcing\EventStore` to
`Ecotone\Api\EventSourcing\EventStore` — the table in §13 lists what
breaks: a lookup or reference spelling the 1.x id as a string. Only `EventStore::RAW_REFERENCE`, a string constant,
is unchanged: still `'ecotone.eventSourcing.eventStore.instance'`.

**`ConversionService` is internal, at its 1.x name — this is its second move inside 2.0.** An earlier 2.0 build moved
it to `Ecotone\Api\Conversion\ConversionService`, and this section then told you to follow it. It has moved back to
`Ecotone\Messaging\Conversion\ConversionService`: its `convert()` and `canConvert()` take the internal
`Ecotone\Messaging\Handler\Type`, so it cannot be public surface. The application-facing conversion API is
`Ecotone\Api\Gateway\SerializerGateway`, which takes media types and target types as strings:

| | class | container id |
|---|---|---|
| 1.x | `Ecotone\Messaging\Conversion\ConversionService` | `'Ecotone\Messaging\Conversion\ConversionService'` |
| first 2.0 move | `Ecotone\Api\Conversion\ConversionService` | `'Ecotone\Api\Conversion\ConversionService'` |
| 2.0 | `Ecotone\Messaging\Conversion\ConversionService`, internal | `'Ecotone\Messaging\Conversion\ConversionService'` |

`ConversionService::REFERENCE_NAME` is `self::class`, so the container id followed the class both times.

**How to adapt:**

- **Coming from 1.x:** the class name and the container id are what they were, so nothing breaks. Code that
  converts through the engine should move to `SerializerGateway`, since the engine is no longer covered by the
  upgrade guarantees.
- **Coming from an earlier 2.0 build that followed the first note:** the `Ecotone\Api\Conversion\ConversionService`
  import and the `'Ecotone\Api\Conversion\ConversionService'` id no longer exist — in `getServiceFromContainer()`,
  a `#[Reference('...')]`, or a framework alias or binding. Move to `SerializerGateway` rather than back to the
  internal name.

```php
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\ExtensionObject\MediaType;
use Ecotone\Api\Gateway\SerializerGateway;

#[CommandHandler]
public function handle(ExportOrder $command, SerializerGateway $serializer): void
{
    $json = $serializer->convertFromPHP($command->order, MediaType::APPLICATION_JSON);
    $order = $serializer->convertToPHP($json, MediaType::APPLICATION_JSON, Order::class);
}
```

### 13c. Aggregate traits, `Event`, interceptor types, `MessageHeaders`, `ModulePackageList` and `DynamicMessageChannelBuilder` moved into `Api` too

**Before:** eight types an application writes sat in `@internal` namespaces. Several were already named by a public
`Api` signature — `EventStore` returned `Event`, `#[Around]` and its siblings defaulted to a `Precedence` constant,
`#[Delayed]` and `#[TimeToLive]` took a `TimeSpan` (replaced by `Duration`, §13l) — so an application using the
public class still had to import an internal one:

```php
use Ecotone\Messaging\Channel\DynamicChannel\DynamicMessageChannelBuilder;    // internal
use Ecotone\Messaging\Config\ModulePackageList;                              // internal
use Ecotone\Messaging\Handler\Processor\MethodInvoker\MethodInvocation;      // internal
use Ecotone\Messaging\MessageHeaders;                                        // internal
use Ecotone\Messaging\Precedence;                                            // internal
use Ecotone\Modelling\Event;                                                 // internal
use Ecotone\Modelling\WithAggregateVersioning;                               // internal
use Ecotone\Modelling\WithEvents;                                            // internal
```

**Now:** each sits beside the public types that take or return it. The aggregate traits get a `Modelling` area,
`Event` joins the `EventStore` and `LoadedEvents` that return it, the two types every interceptor writes get an
`Interceptor` area, and the two `#[ServiceContext]` values join the other extension objects:

```php
use Ecotone\Api\EventSourcing\Event;
use Ecotone\Api\ExtensionObject\DynamicMessageChannelBuilder;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\Interceptor\MethodInvocation;
use Ecotone\Api\Interceptor\Precedence;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Api\Modelling\WithAggregateVersioning;
use Ecotone\Api\Modelling\WithEvents;
```

| 1.x and early 2.0 | 2.0 |
|---|---|
| `Ecotone\Modelling\WithEvents` | `Ecotone\Api\Modelling\WithEvents` |
| `Ecotone\Modelling\WithAggregateVersioning` | `Ecotone\Api\Modelling\WithAggregateVersioning` |
| `Ecotone\Modelling\Event` | `Ecotone\Api\EventSourcing\Event` |
| `Ecotone\Messaging\Handler\Processor\MethodInvoker\MethodInvocation` | `Ecotone\Api\Interceptor\MethodInvocation` |
| `Ecotone\Messaging\Precedence` | `Ecotone\Api\Interceptor\Precedence` |
| `Ecotone\Messaging\MessageHeaders` | `Ecotone\Api\Messaging\MessageHeaders` |
| `Ecotone\Messaging\Config\ModulePackageList` | `Ecotone\Api\ExtensionObject\ModulePackageList` |
| `Ecotone\Messaging\Channel\DynamicChannel\DynamicMessageChannelBuilder` | `Ecotone\Api\ExtensionObject\DynamicMessageChannelBuilder` |

**How to adapt:** replace the imports; every row is in `upgrade/namespace-map-2.0.csv`. Same class names, same
methods, same constants with the same values — a header named with `MessageHeaders::MESSAGE_ID` is still `'id'`, a
skip list built from `ModulePackageList::DBAL_PACKAGE` is still `'dbal'`, and `Precedence::DATABASE_TRANSACTION_PRECEDENCE`
is still `-2000`. None of the eight is a container service, so no service id changes with them.

A trait is resolved when its class is loaded, so an aggregate that still says `use Ecotone\Modelling\WithEvents;`
fails at that point with PHP's `Trait "Ecotone\Modelling\WithEvents" not found`, not at bootstrap; a stale
`Precedence` or `MessageHeaders` import fails as soon as the attribute or constant is read. `Event` stays
extendable — its constructor is still `protected`.

**The framework-only members did not come with them.** `MessageHeaders` and `ModulePackageList` moved because an
application names their constants; their static helpers are module and transport plumbing that only Ecotone calls,
so they left the public classes:

| Removed from `Api` | Now |
|---|---|
| `MessageHeaders::unsetAllFrameworkHeaders()`, `unsetNonUserKeys()`, `unsetEnqueueMetadata()`, `unsetAggregateKeys()`, `propagateContextHeaders()` | internal, `Ecotone\Messaging\Support\FrameworkHeaders` |
| `MessageHeaders::getFrameworksHeaderNames()` | gone — the names are a private constant of `FrameworkHeaders` |
| `MessageHeaders::unsetCoreFrameworkHeaders()`, `unsetAsyncKeys()`, `unsetDistributionKeys()`, `unsetBusKeys()` | internal and private to `FrameworkHeaders` |
| `MessageHeaders::unsetFrameworkKeys()`, `unsetTransportMessageKeys()` | gone — nothing called them |
| `ModulePackageList::allPackages()` | internal, `Ecotone\Messaging\Config\ModuleClassList::packageNames()`, which now includes `TEST_PACKAGE` |
| `ModulePackageList::getModuleClassesForPackage()` | internal, `ModuleClassList::forPackage()` |
| `ModulePackageList::allPackagesExcept()` | gone — pass the packages it kept as `enabledModules:` (§1) |
| `ModulePackageList::ASYNCHRONOUS_PACKAGE` | gone — asynchronous processing is part of Core and always loads (§1) |

**How to adapt:** nothing, unless you called one of them. The set of keys Ecotone treats as its own is not a contract
and changes between releases, so do not re-create these filters from the internal class: an application that
forwarded metadata with framework keys stripped keeps the keys it set itself, by name —
`array_intersect_key($metadata, array_flip(['tenantId', 'userId']))`. Code that listed every package to build the
list of packages to load names the packages it needs instead, as `ModulePackageList` constants in `enabledModules:`.

Only these eight moved here. `EcotoneLite` stayed behind at first: it hands the application `FlowTestSupport` and
`ConfiguredMessagingSystem`, so moving it alone would have relocated the boundary without closing it. The three
moved together later, in §13e. `ErrorMessage` moved last, in §13i. The rule this closes is
[conventions rule 12a](.agents/skills/framework-public-api/references/rules.md#12a-the-boundary-holds-in-both-directions).

### 13d. `MetadataMatcher`, the clock's types, `Future`, `ErrorContext`, `LoggingLevel` and `FetchMode` moved into `Api` too

**Before:** each of these was named by a public `Api` signature or written as an attribute argument, while it sat
in an `@internal` namespace. `EventStore::load()` took a `MetadataMatcher`, which is built from `Operator` and
`FieldType`; `EcotoneClockInterface::now()` returned a `DatePoint`, the interface extended `SleepInterface`, and both
work in `Duration`s; `MessagePublisher::publishDeferred()` returned a `Future`; Dbal's `DeadLetterGateway::list()`
returned `ErrorContext[]`; and `#[LogError]` and `#[DbalQuery]` took a `LoggingLevel` and a `FetchMode` constant:

```php
use Ecotone\Dbal\DbaBusinessMethod\FetchMode;                    // internal
use Ecotone\EventSourcing\EventStore\FieldType;                  // internal
use Ecotone\EventSourcing\EventStore\MetadataMatcher;            // internal
use Ecotone\EventSourcing\EventStore\Operator;                   // internal
use Ecotone\Messaging\Future;                                    // internal
use Ecotone\Messaging\Handler\Logger\LoggingLevel;               // internal
use Ecotone\Messaging\Handler\Recoverability\ErrorContext;       // internal
use Ecotone\Messaging\Scheduling\DatePoint;                      // internal
use Ecotone\Messaging\Scheduling\Duration;                       // internal
use Ecotone\Messaging\Scheduling\SleepInterface;                 // internal
```

**Now:** each sits beside the public type that takes or returns it — the matcher and its enums with `EventStore`,
the clock's types in `Ecotone\Api\Scheduling`, `Future` and `ErrorContext` with `MessageHeaders`, `FetchMode` in
`Ecotone\Api\Dbal` — and `LoggingLevel` gets a `Logging` area of its own:

```php
use Ecotone\Api\Dbal\FetchMode;
use Ecotone\Api\EventSourcing\FieldType;
use Ecotone\Api\EventSourcing\MetadataMatcher;
use Ecotone\Api\EventSourcing\Operator;
use Ecotone\Api\Logging\LoggingLevel;
use Ecotone\Api\Messaging\ErrorContext;
use Ecotone\Api\Messaging\Future;
use Ecotone\Api\Scheduling\DatePoint;
use Ecotone\Api\Scheduling\Duration;
use Ecotone\Api\Scheduling\SleepInterface;
```

| 1.x and early 2.0 | 2.0 |
|---|---|
| `Ecotone\EventSourcing\EventStore\MetadataMatcher` | `Ecotone\Api\EventSourcing\MetadataMatcher` |
| `Ecotone\EventSourcing\EventStore\Operator` | `Ecotone\Api\EventSourcing\Operator` |
| `Ecotone\EventSourcing\EventStore\FieldType` | `Ecotone\Api\EventSourcing\FieldType` |
| `Ecotone\Messaging\Scheduling\DatePoint` | `Ecotone\Api\Scheduling\DatePoint` |
| `Ecotone\Messaging\Scheduling\SleepInterface` | `Ecotone\Api\Scheduling\SleepInterface` |
| `Ecotone\Messaging\Scheduling\Duration` | `Ecotone\Api\Scheduling\Duration` |
| `Ecotone\Messaging\Future` | `Ecotone\Api\Messaging\Future` |
| `Ecotone\Messaging\Handler\Recoverability\ErrorContext` | `Ecotone\Api\Messaging\ErrorContext` |
| `Ecotone\Messaging\Handler\Logger\LoggingLevel` | `Ecotone\Api\Logging\LoggingLevel` |
| `Ecotone\Dbal\DbaBusinessMethod\FetchMode` | `Ecotone\Api\Dbal\FetchMode` |

**How to adapt:** replace the imports; every row is in `upgrade/namespace-map-2.0.csv`. Same class names, same
methods, same constants with the same values — `FetchMode::FIRST_ROW` is still `2`, `LoggingLevel::CRITICAL` is still
PSR-3's `'critical'`, `Operator::EQUALS` is still `'='`, and `ErrorContext`'s constants are still the header names a
failed message carries, so dead letters stored before the upgrade read back unchanged. None of the ten is a
container service, so no service id changes with them.

A stale import does not fail where it is written. PHP evaluates an attribute's arguments only when the attribute
is instantiated, so `#[DbalQuery('…', fetchMode: FetchMode::FIRST_ROW)]` with the old import fails then, with
`Class "Ecotone\Dbal\DbaBusinessMethod\FetchMode" not found`; a PSR clock that implements the old `SleepInterface`
fails when the clock class is loaded.

The namespace `FetchMode` left is renamed too: `Ecotone\Dbal\DbaBusinessMethod` was a typo for
`Ecotone\Dbal\DbalBusinessMethod`, and `DbaBusinessMethodModule` is `DbalBusinessMethodModule`. Everything left in it
is internal — the module, `DbalBusinessMethodHandler` and `DbalParameterConfig` — so an application only ever met
the old name through `FetchMode`; the three rows are in the namespace map for code that named them anyway.

`ErrorMessage` stayed `Ecotone\Messaging\Support\ErrorMessage` at this step, now returning the public `ErrorContext`
from `getErrorContext()`. It implements `Message` and takes one in `create()` and `createFromMessage()`, and `Message`
was then still internal; once `Message` moved (§13g), `ErrorMessage` followed it (§13i). The rule this closes is
[conventions rule 12a](.agents/skills/framework-public-api/references/rules.md#12a-the-boundary-holds-in-both-directions).

### 13e. `EcotoneLite`, `FlowTestSupport`, `ConfiguredMessagingSystem` and the channel interfaces moved into `Api` — two container ids change with them

**Before:** the entry point of every flow test and standalone application, and both types it returns, were
internal. So were the channel interfaces those two hand back:

```php
use Ecotone\Lite\EcotoneLite;                               // internal
use Ecotone\Lite\Test\FlowTestSupport;                      // internal
use Ecotone\Lite\Test\MessagingTestSupport;                 // internal
use Ecotone\Messaging\Config\ConfiguredMessagingSystem;     // internal
use Ecotone\Messaging\MessageChannel;                       // internal
use Ecotone\Messaging\MessagePoller;                        // internal
use Ecotone\Messaging\PollableChannel;                      // internal
```

**Now:** the factory and its test support have a `Lite` area, and the messaging system sits with the channels it
returns:

```php
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Lite\Test\MessagingTestSupport;
use Ecotone\Api\Messaging\ConfiguredMessagingSystem;
use Ecotone\Api\Messaging\MessageChannel;
use Ecotone\Api\Messaging\MessagePoller;
use Ecotone\Api\Messaging\PollableChannel;
```

| 1.x and early 2.0 | 2.0 |
|---|---|
| `Ecotone\Lite\EcotoneLite` | `Ecotone\Api\Lite\EcotoneLite` |
| `Ecotone\Lite\Test\FlowTestSupport` | `Ecotone\Api\Lite\Test\FlowTestSupport` |
| `Ecotone\Lite\Test\MessagingTestSupport` | `Ecotone\Api\Lite\Test\MessagingTestSupport` |
| `Ecotone\Messaging\Config\ConfiguredMessagingSystem` | `Ecotone\Api\Messaging\ConfiguredMessagingSystem` |
| `Ecotone\Messaging\MessageChannel` | `Ecotone\Api\Messaging\MessageChannel` |
| `Ecotone\Messaging\PollableChannel` | `Ecotone\Api\Messaging\PollableChannel` |
| `Ecotone\Messaging\MessagePoller` | `Ecotone\Api\Messaging\MessagePoller` |

`MessagingTestSupport` moved because `FlowTestSupport::getMessagingTestSupport()` returns it, and `MessagePoller`
because `PollableChannel` extends it.

**How to adapt:** replace the imports; every row is in `upgrade/namespace-map-2.0.csv`. Same class names, same
methods, same parameters — `EcotoneLite::bootstrapFlowTesting(classesToResolve: …, licenceKey: …)` takes the same
named arguments, and a channel you implemented yourself keeps its methods, now implementing the `Api` interface.

**Two container ids change**, as the gateways' did in §13 and `EventStore`'s in §13b; §13a, §13c and §13d moved no
container service. Two of these types are services registered under their class name, so the id is the new FQCN:

| Service | 1.x and early 2.0 id | 2.0 id |
|---|---|---|
| `ConfiguredMessagingSystem` | `Ecotone\Messaging\Config\ConfiguredMessagingSystem` | `Ecotone\Api\Messaging\ConfiguredMessagingSystem` |
| `MessagingTestSupport`, a gateway registered only when testing is enabled | `Ecotone\Lite\Test\MessagingTestSupport` | `Ecotone\Api\Lite\Test\MessagingTestSupport` |

Ecotone registers both by `::class` and bridges them the same way, so nothing that names the class changes beyond
its import. That covers Symfony and Laravel, which receive both through `EcotoneContainer::registerBridgesInto()`,
and Tempest, which binds `ConfiguredMessagingSystem` through an initializer typed on the interface: a
`$container->get(ConfiguredMessagingSystem::class)`, a `$app->make(...)`, a constructor argument autowired by type,
and `getGatewayByName(MessagingTestSupport::class)` all resolve once the import is updated. No alias is kept under
the old id. What breaks is a lookup that spells the old id as a string — a `services.yaml` argument or alias naming
`Ecotone\Messaging\Config\ConfiguredMessagingSystem`, a `$container->get('Ecotone\Messaging\Config\ConfiguredMessagingSystem')`,
a Laravel binding keyed on the old name. Each fails because nothing is registered under that id any more; spell the
new id, or use `::class`.

**Clear Ecotone's cache when deploying the upgrade.** A container compiled before it holds the old ids, and the
gateway proxies generated with it take the old `ConfiguredMessagingSystem` in their constructor. Delete Ecotone's cache
directory before the first request: `ecotone/` under the kernel's build directory in Symfony (`var/cache/<env>/ecotone`
by default), `storage/framework/cache/ecotone` in Laravel, and the `ServiceConfiguration::withCacheDirectoryPath()`
directory in Ecotone Lite.

**What is still internal**, and why each one is not a reason to keep the old imports:

- `Message`, named by five `FlowTestSupport` methods, the `popRecorded…Messages…()` methods of
  `MessagingTestSupport`, `MessageChannel::send()`, `PollableChannel::receive()` and
  `MessagePoller::receiveWithTimeout()`, was internal when this section was written and has since moved (§13g)
- `InMemoryConsoleWriter`, returned by `FlowTestSupport::getInMemoryConsoleWriter()`, was internal when this section
  was written and has since moved with the rest of the console writer types (§13f)
- `Gateway` and `GatewayProxyMethodReference`, named by `ConfiguredMessagingSystem::getNonProxyGatewayByName()`, and
  `GatewayProxyReference`, the element type of `getGatewayList()`. Only the framework calls those two methods
- `ConfiguredMessagingSystemWithTestSupport` and `InMemoryPSRContainer`: `EcotoneLite` builds them, and no signature
  an application calls names either

The rule this closes is
[conventions rule 12a](.agents/skills/framework-public-api/references/rules.md#12a-the-boundary-holds-in-both-directions).

### 13f. The console writer types moved into `Api` — the `ConsoleWriter` and `InMemoryConsoleWriter` container ids change with them

**Before:** a `#[ConsoleCommand]` that writes output takes a `ConsoleWriter` parameter and may call its
`progressBar()`, and a flow test reads what the command wrote through `FlowTestSupport::getInMemoryConsoleWriter()` —
all four types internal:

```php
use Ecotone\Messaging\Console\ConsoleWriter;                // internal
use Ecotone\Messaging\Console\ConsoleProgressBar;           // internal
use Ecotone\Messaging\Console\InMemoryConsoleWriter;        // internal
use Ecotone\Messaging\Console\InMemoryConsoleProgressBar;   // internal
```

**Now:**

```php
use Ecotone\Api\Console\ConsoleWriter;
use Ecotone\Api\Console\ConsoleProgressBar;
use Ecotone\Api\Console\InMemoryConsoleWriter;
use Ecotone\Api\Console\InMemoryConsoleProgressBar;
```

| 1.x and early 2.0 | 2.0 |
|---|---|
| `Ecotone\Messaging\Console\ConsoleWriter` | `Ecotone\Api\Console\ConsoleWriter` |
| `Ecotone\Messaging\Console\ConsoleProgressBar` | `Ecotone\Api\Console\ConsoleProgressBar` |
| `Ecotone\Messaging\Console\InMemoryConsoleWriter` | `Ecotone\Api\Console\InMemoryConsoleWriter` |
| `Ecotone\Messaging\Console\InMemoryConsoleProgressBar` | `Ecotone\Api\Console\InMemoryConsoleProgressBar` |

`ConsoleProgressBar` moved because `ConsoleWriter::progressBar()` returns it, and `InMemoryConsoleProgressBar` because
`InMemoryConsoleWriter::getProgressBars()` returns the ones it created.

**How to adapt:** replace the imports; every row is in `upgrade/namespace-map-2.0.csv`. Same methods, same
parameters. A console command keeps taking the writer as a parameter:

```php
use Ecotone\Api\Attribute\ConsoleCommand;
use Ecotone\Api\Console\ConsoleWriter;

final class ImportProducts
{
    #[ConsoleCommand('products:import')]
    public function import(ConsoleWriter $writer): void
    {
        $progressBar = $writer->progressBar(2);
        $progressBar->advance();
        $progressBar->finish();
    }
}
```

A writer you implemented yourself keeps its methods and now implements `Ecotone\Api\Console\ConsoleWriter`.

**Two container ids change**, as in §13e. Both types are services registered under their class name, so the id is the
new FQCN:

| Service | 1.x and early 2.0 id | 2.0 id |
|---|---|---|
| `ConsoleWriter`, the writer a console command receives | `Ecotone\Messaging\Console\ConsoleWriter` | `Ecotone\Api\Console\ConsoleWriter` |
| `InMemoryConsoleWriter`, registered only when testing is enabled | `Ecotone\Messaging\Console\InMemoryConsoleWriter` | `Ecotone\Api\Console\InMemoryConsoleWriter` |

Ecotone registers and looks up both by `::class`, so nothing that names the class changes beyond its import: a
`ConsoleWriter` parameter on a `#[ConsoleCommand]`, `FlowTestSupport::getInMemoryConsoleWriter()`, and
`getServiceFromContainer(ConsoleWriter::class)`. Symfony receives `ConsoleWriter` as a service of the same id and
passes it to every Ecotone console command; Laravel's artisan commands and Tempest's generated console commands fetch
it from Ecotone by `::class`. No alias is kept under either old id. What breaks is a lookup that spells an old id as a
string — a `services.yaml` argument naming `Ecotone\Messaging\Console\ConsoleWriter`, a
`$container->get('Ecotone\Messaging\Console\ConsoleWriter')`; spell the new id, or use `::class`.

**Clear Ecotone's cache when deploying the upgrade**, in the directories §13e lists. Tempest needs it for one more
reason: the console command classes it generates import `ConsoleWriter`, and they are regenerated only when the
configuration changes, so a stale one names a type that no longer exists. Run `ecotone:cache:clear`, or delete
`ecotone_tempest` under the system temporary directory.

**What stays internal:** the writers the framework constructs — `DelegatingConsoleWriter`, `PlainConsoleWriter`,
`SymfonyConsoleWriter`, Tempest's `TempestConsoleWriter` and their progress bars. An application never names them;
they implement the `Api` interfaces.

**`ConsoleCommandResultSet` moved with them.** A `#[ConsoleCommand]` that prints a table returns
`Ecotone\Messaging\Config\ConsoleCommandResultSet`; it is now `Ecotone\Api\Console\ConsoleCommandResultSet`, built
with the same `ConsoleCommandResultSet::create($columnHeaders, $rows)`. Its `getColumnHeaders()` and `getRows()` are the
public readonly properties `columnHeaders` and `rows`, which matters to a test that reads the result a console command
returned: `$result->getRows()` becomes `$result->rows`.

### 13g. `Message` moved into `Api`

**Before:** the message itself was internal, although an application meets it whenever it works below the buses — a
handler or interceptor that takes the whole message, a flow test that sends to or receives from a channel, the
dead-letter gateway:

```php
use Ecotone\Messaging\Message;   // internal
```

**Now:** it sits beside `MessageHeaders`, which its `getHeaders()` returns, and the channel interfaces that send and
receive it:

```php
use Ecotone\Api\Messaging\Message;
```

| 1.x and early 2.0 | 2.0 |
|---|---|
| `Ecotone\Messaging\Message` | `Ecotone\Api\Messaging\Message` |

The signatures it closes, all of them methods an application calls: `FlowTestSupport::popRecordedMessagesFrom()`
and `sendDirectToChannelWithMessageReply()` (its `receiveMessageFrom()`, `sendMessageDirectToChannel()` and
`sendMessageDirectToChannelWithMessageReply()` were removed later, see §15); the `popRecorded…Messages…()` methods of `MessagingTestSupport`;
`MessageChannel::send()`, `PollableChannel::receive()` and `MessagePoller::receiveWithTimeout()`; Dbal's
`DeadLetterGateway::store()` and `show()`; and `getFailedMessage()` on the exceptions an application catches, such as
`DecisionModelConcurrencyException`.

**How to adapt:** replace the import; the row is in `upgrade/namespace-map-2.0.csv`. Same two methods,
`getHeaders()` and `getPayload()`. A handler that takes the whole message keeps doing so with the new import:

```php
use Ecotone\Api\Attribute\InternalHandler;
use Ecotone\Api\Messaging\Message;

final class ErrorChannelService
{
    #[InternalHandler('default_dead_letter')]
    public function errorChannel(Message $errorMessage): void
    {
    }
}
```

A parameter still typed with the old name does not silently stop receiving the message: bootstrap refuses it with
`Interface ErrorChannelService has problem with type declaration. Error while parsing 'Ecotone\Messaging\Message'.
Unknown type or class 'Ecotone\Messaging\Message'`. Fix the import.

**No container id changes.** `Message` is not a service: Ecotone uses its class name only to decide whether a
parameter or a reply is the whole message, and that follows the import. Clear Ecotone's cache on deploy all the same,
in the directories §13e lists, because a compiled container records parameter types by name.

**What stays internal:** the implementations — `GenericMessage` and `MessageBuilder`, in
`Ecotone\Messaging\Support`. An implementation in `src` of an `Api` interface is the permitted direction. One of them
an application used to meet: a test that called `sendMessageDirectToChannel()` built its `Message` with
`MessageBuilder`, since `Api` has no way to construct one — closed by removing that method (§15). The third
implementation, `ErrorMessage`, is one an application types its error-channel handler's parameter with, so it moved
into `Api` (§13i).

### 13h. `MessageChannelBuilder` moved into `Api`

**Before:** the type `DynamicMessageChannelBuilder` takes for its internal channels was internal, so an application
building a dynamic channel, or declaring a `#[ServiceContext]` that returns any channel builder, imported it from
`src`:

```php
use Ecotone\Messaging\Channel\MessageChannelBuilder;   // internal
```

**Now:** it sits beside `DynamicMessageChannelBuilder` and `SimpleMessageChannelBuilder`:

```php
use Ecotone\Api\ExtensionObject\MessageChannelBuilder;
```

| 1.x and early 2.0 | 2.0 |
|---|---|
| `Ecotone\Messaging\Channel\MessageChannelBuilder` | `Ecotone\Api\ExtensionObject\MessageChannelBuilder` |

The signatures it closes: `DynamicMessageChannelBuilder::createWithSendOnlyStrategy()` and `withInternalChannels()`
take it, and `createRoundRobin()` and `createRoundRobinWithDifferentChannels()` take a list of it.

**How to adapt:** replace the import; the row is in `upgrade/namespace-map-2.0.csv`. The interface is unchanged —
`getMessageChannelName()`, `isPollable()`, `isStreamingChannel()` and the `compile()` it inherits — so a class
implementing it needs only the import.

**No container id changes.** Channels are registered under their channel names, not under this type.

**What stays internal:** `CompilableBuilder`, which it extends, and `MessageChannelWithSerializationBuilder`, which
extends it. Only the framework calls what they add — `compile()`, `getConversionMediaType()`, `getHeaderMapper()`.

### 13i. `ErrorMessage` moved into `Api`

**Before:** an error-channel handler that wants the failure as a typed object, rather than reading `ErrorContext`'s
header keys itself, types its parameter `ErrorMessage`, and that class was internal:

```php
use Ecotone\Messaging\Support\ErrorMessage;   // internal
```

**Now:** it sits beside the `Message` it implements and the `ErrorContext` its `getErrorContext()` returns:

```php
use Ecotone\Api\Messaging\ErrorMessage;
```

| 1.x and early 2.0 | 2.0 |
|---|---|
| `Ecotone\Messaging\Support\ErrorMessage` | `Ecotone\Api\Messaging\ErrorMessage` |

Nothing it names had to move with it: `Message`, `MessageHeaders` and `ErrorContext` were already in `Api`.

**How to adapt:** replace the import; the row is in `upgrade/namespace-map-2.0.csv`. Same methods —
`getErrorContext()`, `getExceptionMessage()` and the other `getException…()` accessors, `getHeaders()`, `getPayload()`:

```php
use Ecotone\Api\Attribute\InternalHandler;
use Ecotone\Api\Messaging\ErrorMessage;

final class ErrorHandler
{
    #[InternalHandler('errorChannel')]
    public function handle(ErrorMessage $errorMessage): void
    {
    }
}
```

A parameter still typed with the old name is refused at bootstrap, as §13g describes for `Message`, naming the class
it cannot find. **No container id changes** — `ErrorMessage` is not a service.

### 13j. Types the documentation tells applications to name moved into `Api`

**Before:** writing the 2.0 documentation found internal `src` classes that an application has to name because the
tree offered nothing else — a repository it implements, an attribute it targets with a pointcut, a value it constructs
or an exception it catches. Each sat outside `Api`.

**Now:** each one below is in its package's `Api`, with the same methods. A type moves together with any type the
methods an application calls on it name — `AmqpBinding` with `AmqpQueue` and `AmqpExchange`, `DataProtectionConfiguration`
with `Key` — so none of those methods points back into `src`. Some keep an internal parent the application never calls
directly (`ConcurrencyException` and `AggregateNotFoundException` extend `MessagingException`; `AmqpStreamChannelBuilder`
extends `EnqueueMessageChannelBuilder`, as `AmqpBackedMessageChannelBuilder` already did).

| 1.x and early 2.0 | 2.0 | Why an application names it |
|---|---|---|
| `Ecotone\Modelling\StandardRepository` (1.x; `Ecotone\Modelling\StateStoredRepository` in pre-release 2.0) | `Ecotone\Api\Modelling\StateStoredRepository` | a custom `#[Repository]` implements it |
| `Ecotone\Modelling\EventSourcedRepository` | `Ecotone\Api\Modelling\EventSourcedRepository` | a custom event-sourced `#[Repository]` implements it |
| `Ecotone\Modelling\EventStream` | `Ecotone\Api\Modelling\EventStream` | a custom event-sourced `#[Repository]` returns it from `findBy()` |
| `Ecotone\Messaging\Attribute\AsynchronousRunningEndpoint` | `Ecotone\Api\Attribute\AsynchronousRunningEndpoint` | the pointcut that targets every asynchronously running handler: `#[Around(pointcut: AsynchronousRunningEndpoint::class)]` |
| `Ecotone\Messaging\Attribute\AsynchronousEndpointAttribute` | `Ecotone\Api\Attribute\AsynchronousEndpointAttribute` | a custom attribute passed in `#[Asynchronous(asynchronousExecution: [...])]` implements it |
| `Ecotone\Messaging\BatchMessage` | `Ecotone\Api\Messaging\BatchMessage` | an application builds one and hands it to `MessagePublisher` to deliver a set of messages as one unit |
| `Ecotone\Messaging\Channel\Manager\ChannelInitializationConfiguration` | `Ecotone\Api\ExtensionObject\ChannelInitializationConfiguration` | returned from a `#[ServiceContext]` method, it is the one switch for automatic AMQP and SQS channel initialization |
| `Ecotone\Projecting\EventStoreAdapter\EventStreamingChannelAdapter` | `Ecotone\Api\Projecting\EventStreamingChannelAdapter` | returned from a `#[ServiceContext]` method, it feeds an event stream into a streaming channel (Enterprise) |
| `Ecotone\Messaging\Support\ConcurrencyException` | `Ecotone\Api\Messaging\ConcurrencyException` | a custom repository throws `ConcurrencyException::forStaleAggregate()`, and retry configuration and `catch` blocks name it |
| `Ecotone\Modelling\AggregateNotFoundException` | `Ecotone\Api\Modelling\AggregateNotFoundException` | thrown to the caller when a command or a `#[Repository]` lookup finds no aggregate; §14 tells applications which catches of it move |
| `Ecotone\Messaging\Config\ConnectionReference` | `Ecotone\Api\ExtensionObject\ConnectionReference` | an `#[OnTenantActivation]` / `#[OnTenantDeactivation]` hook receives it, and `MultiTenantConfiguration` takes it; every `*ConnectionReference` extends it |
| `Ecotone\Amqp\AmqpStreamChannelBuilder` | `Ecotone\Api\Amqp\AmqpStreamChannelBuilder` | returned from a `#[ServiceContext]` method, it declares a RabbitMQ Streams channel (Enterprise; §5, §6) |
| `Ecotone\Amqp\AmqpQueue` | `Ecotone\Api\Amqp\AmqpQueue` | returned from a `#[ServiceContext]` method, it declares a RabbitMQ queue |
| `Ecotone\Amqp\AmqpExchange` | `Ecotone\Api\Amqp\AmqpExchange` | declares a RabbitMQ exchange; `AmqpQueue::withDeadLetterExchangeTarget()` and `AmqpBinding` take it |
| `Ecotone\Amqp\AmqpBinding` | `Ecotone\Api\Amqp\AmqpBinding` | binds an `AmqpQueue` to an `AmqpExchange` |
| `Ecotone\DataProtection\Configuration\DataProtectionConfiguration` | `Ecotone\Api\DataProtection\DataProtectionConfiguration` | returned from a `#[ServiceContext]` method, it switches data protection on and names its keys (Enterprise) |
| `Ecotone\DataProtection\Configuration\ChannelProtectionConfiguration` | `Ecotone\Api\DataProtection\ChannelProtectionConfiguration` | returned from a `#[ServiceContext]` method, it protects one channel (Enterprise) |
| `Ecotone\DataProtection\Encryption\Key` | `Ecotone\Api\DataProtection\Key` | an application creates or loads a key (`Key::createNewRandomKey()`, `Key::loadFromAsciiSafeString()`) to pass to `DataProtectionConfiguration` |
| `Ecotone\EventSourcing\EventStreamEmitter` | `Ecotone\Api\EventSourcing\EventStreamEmitter` | a projection handler takes it as a parameter to `emit()` or `linkTo()` events (§3) |
| `Ecotone\Dbal\DbalTransaction\DbalTransaction` | `Ecotone\Api\Dbal\Attribute\DbalTransaction` | written on a handler or its class, it runs that handler in a transaction on the connections it names — `#[DbalTransaction(connectionReferenceNames: [...])]`, the default connection when it names none; the list was a writable property, and is now a constructor argument |

**How to adapt:** replace the imports; every row is in `upgrade/namespace-map-2.0.csv`. Clear Ecotone's cache on
deploy, since the compiled container records class names. **One container id changes:** `EventStreamEmitter` is a
gateway registered under its class name, so its id is now `Ecotone\Api\EventSourcing\EventStreamEmitter`. A handler
parameter typed with it, and `$container->get(EventStreamEmitter::class)` with the new import, follow on their own; a
lookup by the old id as a string no longer finds it. None of the other types is a service.

### 13k. The connection factories moved into `Api`

**Before:** the connection factory an application constructs and registers in its container (§5) lived under each
package's `src`: `Ecotone\Dbal\Connection\DbalConnectionFactory` and `ManagerRegistryConnectionFactory`,
`Ecotone\Amqp\Connection\AmqpExtConnectionFactory` and `AmqpLibConnectionFactory`,
`Ecotone\Sqs\Connection\SqsConnectionFactory`, `Ecotone\Redis\Connection\RedisConnectionFactory`.

**Now:** each is in its package's `Api` namespace, with the same constructor:

| Pre-release 2.0 | 2.0 |
|---|---|
| `Ecotone\Dbal\Connection\DbalConnectionFactory` | `Ecotone\Api\Dbal\DbalConnectionFactory` |
| `Ecotone\Dbal\Connection\ManagerRegistryConnectionFactory` | `Ecotone\Api\Dbal\ManagerRegistryConnectionFactory` |
| `Ecotone\Amqp\Connection\AmqpExtConnectionFactory` | `Ecotone\Api\Amqp\AmqpExtConnectionFactory` |
| `Ecotone\Amqp\Connection\AmqpLibConnectionFactory` | `Ecotone\Api\Amqp\AmqpLibConnectionFactory` |
| `Ecotone\Sqs\Connection\SqsConnectionFactory` | `Ecotone\Api\Sqs\SqsConnectionFactory` |
| `Ecotone\Redis\Connection\RedisConnectionFactory` | `Ecotone\Api\Redis\RedisConnectionFactory` |

Two classes an application calls to build a connection moved from `Ecotone\Dbal` as well, and one was renamed:

| 1.x | 2.0 |
|---|---|
| `Ecotone\Dbal\DbalConnection` | `Ecotone\Api\Dbal\DbalConnection` |
| `Ecotone\Dbal\ManagerRegistryEmulator` | `Ecotone\Api\Dbal\ManagerRegistryProvider` |

Their static methods keep their names. They are declared to return the `Api` types
(`ManagerRegistryConnectionFactory`, `Interop\Queue\ConnectionFactory`) instead of the internal classes behind them, and
`ManagerRegistryProvider` is no longer a Doctrine `ManagerRegistry` itself: it only builds connections. Three
signatures changed: `ManagerRegistryProvider::fromDsnAndConfig()` names its second argument `pathsToMapping`,
`ManagerRegistryProvider::createEntityManager()` no longer takes `$pathsToMapping` (the entity manager handed in
carries its own mapping), and `DbalConnection::resolve()` is removed: call `DbalConnection::create()` or
`createForManagerRegistry()` for the kind of connection you have. `DbalConnection` is `final`.

`new ManagerRegistryEmulator($connection, $pathsToMapping)`, also when it was passed on to
`DbalConnection::createForManagerRegistry()`, becomes `ManagerRegistryProvider::create($connection, $pathsToMapping)`,
registered as the connection; an existing EntityManager is wrapped with
`ManagerRegistryProvider::createEntityManager($entityManager)`.

`DbalConnectionReference::DEFAULT`, `SqsConnectionReference::DEFAULT` and `RedisConnectionReference::DEFAULT` are the
factory class names, so their string values move with them (`AmqpConnectionReference::DEFAULT` is the
`Ecotone\Api\Amqp\AmqpConnectionFactory` interface instead, see §14): `DbalConnectionReference::DEFAULT` is now `'Ecotone\Api\Dbal\DbalConnectionFactory'`. A
container that registers the factory under the `::DEFAULT` constant, or that passes the reference object, follows on its
own. One that registers it under the literal pre-release string has to use the constant.

**How to adapt:** change the import; `upgrade/namespace-map-2.0.csv` has every row. The transport internals
(`DbalContext`, `DbalConsumer`, the Enqueue contexts) stay where §5 lists them.

### 13l. `TimeSpan` is replaced by `Duration`

**Before:** a length of time had two types. `Ecotone\Messaging\Scheduling\TimeSpan` was what an application passed
to `#[Delayed]`, `#[TimeToLive]` and `releaseMessagesAwaitingFor()`; `Ecotone\Messaging\Scheduling\Duration` was what
the clock, `DatePoint` and `advanceTimeTo()` worked in. `TimeSpan` could be written inside an attribute and held
milliseconds; `Duration` held microseconds and could be added and compared, but was built only through static
factories, which an attribute argument can not call.

**Now:** `Ecotone\Api\Scheduling\Duration` is the only one, everywhere a length of time is passed or returned, and
`TimeSpan` is removed. `Duration` takes the units `TimeSpan` took, in the same order, so it can be written inside an
attribute:

```php
use Ecotone\Api\Scheduling\Duration;

#[Delayed(new Duration(hours: 24))]
#[TimeToLive(new Duration(minutes: 5))]
```

| 1.x | 2.0 |
|---|---|
| `use Ecotone\Messaging\Scheduling\TimeSpan;` | `use Ecotone\Api\Scheduling\Duration;` |
| `new TimeSpan(hours: 1, minutes: 30)`, `new TimeSpan(500)` | `new Duration(hours: 1, minutes: 30)`, `new Duration(500)` — same parameters, same order, the first is still milliseconds |
| `TimeSpan::withMilliseconds(500)`, `withSeconds(5)`, `withMinutes(5)`, `withHours(1)`, `withDays(1)` | `Duration::milliseconds(500)`, `seconds(5)`, `minutes(5)`, `hours(1)`, `days(1)` |
| `$timeSpan->toMilliseconds()` | `$duration->inMilliseconds()` |
| `$timeSpan->toDuration()` | the value itself |
| `$timeSpan->seconds`, `->minutes`, `->hours`, `->days`, `->milliseconds` | removed: a `Duration` is one length, read with `inMicroseconds()`, `inMilliseconds()` or `inSeconds()` |
| `TimeSpan::fromDateInterval($interval)` — months and years were dropped without a word, and so was the direction of an interval pointing into the past (`$later->diff($earlier)`) | `Duration::fromDateInterval($interval)` — an interval holding months or years is refused, because their length depends on the calendar; an interval pointing into the past gives a negative `Duration` |
| `new Duration($microseconds)` | `Duration::microseconds($microseconds)` or `new Duration(microseconds: $microseconds)` |

**How to adapt:** apply the table. A left-over `TimeSpan` import, constructor, factory, `toMilliseconds()` or
`toDuration()` fails loudly — a missing class, or `Call to undefined method`. Three rows do not, so search for them:

- **`new Duration(`** — the first constructor parameter was microseconds and is now milliseconds, so a positional
  `new Duration(1000)` that meant one millisecond now means one second. Name the unit. The static factories
  (`Duration::seconds(5)` and the others) are unchanged.
- **`fromDateInterval(`** — an interval pointing into the past was read as a positive length and is now negative,
  and a negative delivery delay is no delay: the message is delivered at once. Diff in the other order
  (`$now->diff($deliverAt)`), or call `->absolute()` on the result.
- **`->seconds`, `->minutes`, `->hours`, `->days`, `->milliseconds`** read from the value — PHP only warns about an
  undefined property and carries on with `null`.

## 14. Smaller behaviour changes

- **A failed message put back on an in-memory queue comes back exactly as it was sent to the channel.** **Before:**
  a failed message put back on a queue channel (`SimpleMessageChannelBuilder::createQueueChannel()`) lost the headers a
  `#[ChannelInterceptor]` with a negative precedence had added, and its trace context, so the retry started a new
  trace. **Now:** it comes back exactly as it was sent to the channel, as on DBAL and AMQP, and stays in its trace;
  only the acknowledgement headers of the first delivery are not carried over. `#[AddHeader]`, `#[RemoveHeader]`,
  `#[Delayed]`, `#[Priority]`, `#[TimeToLive]` and `#[Presend]` are unaffected: they apply before the message
  reaches the channel. A negative-precedence `#[ChannelInterceptor]` that adds a header without checking for it now
  sees the header it added on the first delivery when the message comes back, as it already did on DBAL. **How to
  adapt:** nothing, unless a test relied on the retried message missing a header a negative-precedence
  `#[ChannelInterceptor]` adds, or the interceptor is not idempotent: make it keep a header that is already there.
- **`EventStore::load()` and `loadAggregateEvents()` refuse a `count` of `0` on DBAL too.** Before, DBAL returned no
  events while in-memory refused; both now throw `InvalidArgumentException` saying a count caps how many events are
  loaded and to pass `null` for all of them. **How to adapt:** pass `null`, or skip the call, where you passed `0`.
- **A document given as a string must be JSON on every engine and every write.** SQLite stored a non-JSON string,
  and the in-memory store refused one on `addDocument()` but stored it on `updateDocument()` / `upsertDocument()`;
  every store now refuses it with a `DocumentException` naming the document and the JSON error. The in-memory
  document store also keeps a copy: changing an object after storing it, or one it returned, no longer changes what
  is stored, as on DBAL.
- **The in-memory event store refuses a repeated aggregate version or event id** with `ConcurrencyException`, as
  DBAL's unique indexes do, and records nothing from that append. A flow test that appended the same message id
  twice to one stream gives each event its own `MessageHeaders::MESSAGE_ID`.
- **A negative metadata match keeps the events that lack the field.** **Before:** `MetadataMatcher::withMetadataMatch()`
  with `Operator::NOT_EQUALS` or `Operator::NOT_IN` dropped every event that carried no such metadata key — the
  in-memory store failed any match on a missing key, and DBAL's `NULL NOT IN (…)` / `NULL <> ?` filtered the row —
  while an empty `NOT_IN` list kept them on DBAL and dropped them in memory. **Now:** a missing field satisfies a
  negative match on every store, so `withMetadataMatch('tenant', Operator::NOT_IN, $excludedTenants)` excludes the
  listed tenants and keeps the events with no tenant, whatever the list holds. Positive matches (`EQUALS`, `IN`,
  the comparisons) still never return an event lacking the field. **How to adapt:** if you used a negative match to
  load only the events that *carry* a field, there is no operator for that any more: add an `EQUALS`/`IN` on the
  values you expect, or filter the loaded events yourself.
- **A decision model over an aggregate sees the aggregate's `#[NamedEvent]` events.** **Before (2.0 betas up to
  2.0.0-beta.18; 1.x has no decision models):** a `#[DecisionModel(aggregate: Wallet::class)]` asked the event store for
  its events by their class names, so an event stored under the name its `#[NamedEvent]` gives was not read. The model was
  folded without it, on an empty history when every event is named, and the decision was made on that state without an
  error. **Now:** the events are read by the name they are stored under, and also by their class name, so events recorded
  before the class was given a name are read too, as the aggregate and a model scoped by tags read them. Snapshots of
  models that fold no named event, and of models scoped by tags, stay valid. **What to expect on upgrade:** a stored
  snapshot of a model that folds a named event may hold the wrong state, so it is not continued: the whole history is
  folded and this warning is logged:

  ```
  Snapshot of DecisionModel App\WalletBalance for Wallet|w-1 ignored to self-heal system, folding the whole history instead. Reason: the model reads a different set of stored events than when the snapshot was taken, because the model was changed, an event it folds was given a #[NamedEvent], or Ecotone was upgraded
  ```

  It repeats at each read of that instance until a handler that appends writes the new snapshot, so an instance that
  only query handlers read keeps logging it. While processes of the previous version still run, each version ignores the
  snapshots of the other, and the warning repeats until the last of them has stopped. Giving an event its
  `#[NamedEvent]` later has the same effect once more, on the snapshots of every `#[DecisionModel(aggregate: ...)]` that
  folds it. **How to adapt:** nothing in the code. Decisions already recorded are not repaired: look for the handlers
  that take a `#[DecisionModel(aggregate: ...)]` with an `#[Apply]` method for an event with `#[NamedEvent]`, check what
  they recorded while that model was in use, and correct it with new events.
- **A projection gets the events stored before their class was given a `#[NamedEvent]`.** **Before (2.0 betas up to
  2.0.0-beta.18, and a `#[Partitioned]` projection on 1.x):** once a class had a `#[NamedEvent]`, a projection on a
  database read its events under that name only. The events stored earlier, under the class name, were skipped without
  an error, also when the projection was built again. **Now:** a handler of the class or of a parent class of it, and a
  handler that listens to the name, such as `#[EventHandler('order.placed')]`, get the events stored under either. A
  projection with `#[FromTaggedStream]` already did, and the patterns you give
  `EventStreamingChannelAdapter::withEventNames()` match as you write them. **How to adapt:** a projection built or run
  since the class got its name does not go back for what it missed: build it again with
  `ecotone:projection:rebuild <name>` once no process of the previous version handles the projection any more. The
  command rebuilds the projection itself, unless `#[ProjectionRebuild(asyncChannelName: ...)]` names a channel: then a
  worker of that channel does, and a worker of the previous version would skip the older events again and mark the
  rebuild as done. The projection then shows more rows than before. Without a rebuild a handler can also be called for
  old events for the first time: a new projection starts with them, and a `#[Partitioned]` projection reads those of an
  aggregate for which it has handled no later event yet. If such a handler does more than write the projection, such as
  sending a message, check that this is safe for old events first. When you give a class its name, stop the processes
  that run the code without it before new events are stored under the name: a global projection run by such a process
  moves past them without an error. If that happened, rebuild the projection. If you give
  `EventStreamingChannelAdapter::withEventNames()` the name of such an event, or a pattern that matches it such as
  `order.*`, list its class too, for example `withEventNames(['order.placed', OrderPlaced::class])`: otherwise the
  events stored before the name do not reach the channel. An adapter that already ran past those events does not go back
  for them.
- **A boolean in a metadata match finds the events that carry that boolean.** **Before (2.0 betas up to
  2.0.0-beta.18):** on MySQL and MariaDB, `withMetadataMatch('urgent', Operator::EQUALS, true)` did not find the events
  with `true`, and with `false` it also found the events with `true` and with a text such as `phone`;
  `Operator::NOT_EQUALS` was wrong in the same way. A boolean in the list of `Operator::IN` or `Operator::NOT_IN` was
  compared as `1` or as an empty text, on PostgreSQL and SQLite too: `IN [false]` found nothing on any database, and
  `NOT_IN [true]` kept the events with `true` on PostgreSQL, MySQL and MariaDB. An event recorded with the number `1` or
  the text `"1"` was found by `EQUALS` with `true` on MySQL and MariaDB, and by `IN [true]` on every database; one
  recorded with `0` or `"0"` was found by `EQUALS` with `false` on MySQL and MariaDB. The operators `<`, `<=`, `>` and
  `>=` given a boolean compared the value as a number with `1` or `0` on MySQL and MariaDB. **Before (1.x):** a single
  boolean was matched correctly on PostgreSQL and MySQL; on MariaDB `false` also found the events with a text such as
  `phone`, and `NOT_EQUALS` was wrong in the same way. A boolean in a list was compared as `1` or as an empty text on
  all three. **Now:** `true`, `false`, a missing key and any other text are told apart on every database as in memory,
  and a boolean in a list compares as it does with `EQUALS` and `NOT_EQUALS`. One difference between the stores remains:
  the text `"true"` counts as `true` on PostgreSQL, MySQL and MariaDB, `1` and `"1"` count as `true`, and `0` and `"0"`
  as `false`, on SQLite, and in memory none of them does. On PostgreSQL, MySQL and MariaDB a boolean therefore no longer
  finds an event recorded with `1` or `0`, and `NOT_EQUALS` and `NOT_IN` return it. The operators `<`, `<=`, `>` and
  `>=` given a boolean compare it as text on MySQL and MariaDB too, as PostgreSQL does. **How to adapt:** pass the
  boolean where you matched the text `'true'` or `'false'` as a workaround: that text matches no boolean on SQLite and
  in memory. Record the metadata as a boolean, not as the text `"true"` or the number `1`, the values the stores read
  differently. To find the events already recorded with `1` or `0` as well, match both forms: `Operator::IN` with
  `[true, '1']` or `[false, '0']`, and `Operator::NOT_IN` with the same list for the opposite. Write the text `'0'`, not
  the number: on MySQL and MariaDB the number `0` in a list also finds `true` and any text such as `phone`. Check a read
  that relied on the old result, such as `NOT_IN [true]` returning the events with `true`: it now returns other events.
- **A failed message with a delay, time to live or priority that cannot be read reaches the error channel.** **Before:**
  a bus or gateway with `#[ErrorChannel]` that was given a delay, a time to live or a priority that is no number, such
  as `[MessageHeaders::DELIVERY_DELAY => 'tomorrow']`, failed with a `TypeError` about that header while it passed the
  failure on: the caller never saw the exception of the handler, and the error channel and the dead letter got nothing.
  **Now:** the failed message reaches the error channel with the exception of the handler, and it can be listed in the
  dead letter and replayed. The delay and the time to live are not on a failed message, as before; a priority that
  cannot be read is left out too, and one that can be read stays. When an asynchronous channel refuses the message
  because of such a header, that refusal is the failure the error channel gets: a `TypeError`, or an
  `InvalidMessageHeaderException` from a coroutine channel. **How to adapt:** nothing, unless the caller caught this
  `TypeError`: a bus with an error channel no longer throws it.
- **A missing dead-letter table fails fast.** **Before:** `DbalDeadLetterStore` treated a missing table as a transient
  failure and retried storing the failed message three times on an exponential backoff, closing the connection each
  time, before raising the setup instructions. **Now:** the `ConfigurationException` naming the
  `ecotone:migration:database:setup` command is raised on the first attempt; a lost connection is still retried, as
  before. Nothing to adapt.
- **A discarded application releases its broker and database connections.** **Before:** every DBAL, AMQP, SQS and
  Redis connection Ecotone opened was cached for the life of the PHP process, so a test suite booting an application
  per test kept one connection open per bootstrap until the database ran out of `max_connections`, and
  `CachedConnectionFactory::clearInstances()` was the way to reset it. **Now:** the connections belong to the booted
  application: its channels, transactions and stores still share one connection, and Ecotone no longer keeps it
  open. Once the application is discarded and PHP's cycle collector has run (`gc_collect_cycles()`, or PHP's
  automatic collection), the connection is closed unless something else still holds its connection factory, such as a
  `DbalConnectionFactory` kept in a test property or a framework's database manager. **How to adapt:** remove calls to
  `CachedConnectionFactory::clearInstances()`, and any workaround that terminated leftover backends between tests.
  Replace `CachedConnectionFactory::createFor()` with the connection factory you registered:
  `$connectionFactory->createContext()->getDbalConnection()` returns the Doctrine connection Ecotone runs its
  transaction on.
- **An unknown case name for a pure enum is reported as a `ValueError`.** Converting a scalar to a non-backed enum
  (a header `'PENDING'` into a `#[Header] Status $status` parameter, say) failed with a `MethodInvocationException`
  whose cause was a `ReflectionException` ("Case … does not exist"); the cause is now a `ValueError` reading
  `"PENDING" is not a valid case name for enum Status`, as an unknown value for a backed enum always was. **How to
  adapt:** only code inspecting the previous exception's class changes.
- Internal, nothing to adapt unless you used these directly: the 42 module and builder classes whose
  `create(): static` returned `new self` (`AggregateModule`, `DbalConnectionModule`, `EventSourcingModule`, …) are
  `final`; `MessagingException::create()`, `createWithFailedMessage()` and `createFromPreviousException()` declare
  `static` instead of `self`, so a subclass overriding one declares `static` too; `Ecotone\Messaging\Scheduling\TaskExecutor`
  is gone, `SyncTaskScheduler` and `ScheduledTaskConsumer` take `PollToGatewayTaskExecutor`;
  `Clock::createBasedOnConfig()` is `Clock::createWithFallback(?ClockInterface $clock, ClockInterface $fallbackClock)`,
  the testing module supplying `StaticPsrClock` as the fallback; and `RetryRunner` no longer retries a
  `ConfigurationException`.
- **An aggregate's identifier travels on its events as a string.** **Before:** an aggregate's events carried
  `MessageHeaders::EVENT_AGGREGATE_ID` (`_aggregate_id`) as the identifier's raw PHP value, so an `int`
  `#[Identifier]` recorded a JSON integer, while `EventStore::loadAggregateEvents()` takes the id as a `string`.
  **Now:** a single identifier is cast to its string form when the events are enriched — in the metadata an
  event-sourced aggregate records, on every event store, and on the event messages published after any aggregate's
  save, state-based ones included; `#[Identifier] int $id = 42` carries `'42'`.
  Ids already recorded as integers stay readable: SQLite and the in-memory store compare metadata by its text form, as
  PostgreSQL, MySQL and MariaDB always did, so an aggregate whose history mixes both forms still loads. A composite
  identifier is unchanged. **How to adapt:** a handler reading the header with `#[Header('_aggregate_id')] int $id`
  declares `string` (or casts), and code comparing `$event->getMetadata()['_aggregate_id']` with `===` against an
  `int` compares against the string.
- **`Message` and `MessageChannel` extend `Stringable`.** **Before:** neither interface declared `__toString()`, yet
  Ecotone interpolates both into exception messages and descriptions, so a channel or message that could not be
  stringified turned the exception being built into `Object of class … could not be converted to string`. Six of
  Ecotone's own channels were such channels. **Now:** `Ecotone\Api\Messaging\Message` and
  `Ecotone\Api\Messaging\MessageChannel` (and so `PollableChannel` and `SubscribableChannel`) extend `Stringable`, and
  every implementation Ecotone ships describes itself. **How to adapt:** a class of yours implementing `Message`,
  `MessageChannel`, `PollableChannel` or `SubscribableChannel` adds `public function __toString(): string` — PHP
  refuses to load it otherwise. A message describes its payload and headers (`(string) $this->getHeaders()` is their
  JSON); a channel returns its name. Internal, nothing to adapt: `MessageHandler`, `MessageHandlerBuilder` and
  `RouteSelector` extend `Stringable` too, which fixes the one crash reachable from an application — a `#[Router]`
  subscribed to a direct channel that already has a handler threw `Object of class … could not be converted to string`.
- **Two handlers on one direct input channel are refused at bootstrap.** **Before:** a `#[Router]`, `#[InternalHandler]`
  or any other handler sharing a direct channel with another handler booted, and the first message to reach the
  channel failed — with the cast error above in 1.x, and in early 2.0 builds with a `WrongHandlerAmountException`. A
  direct channel delivers a message to one handler only, so the configuration could never work. **Now:** bootstrap
  throws `WrongHandlerAmountException` naming the channel and both handlers (`Router - invocation of Class::method`,
  `Service Activator - Class::method`, …) and the two ways out. **How to adapt:** give one of the handlers its own
  input channel, or register the channel with `SimpleMessageChannelBuilder::createPublishSubscribeChannel('<name>')`
  so that each of them receives the message. A channel subscribed by hand at runtime keeps the same refusal on the
  second `subscribe()`.
- `ServiceConfiguration::withSkippedModulePackageNames()` → the `enabledModules:` argument of `EcotoneLite::bootstrap()`,
  and the framework key `skippedModulePackageNames` → `enabledModulePackageNames`, each listing packages to load rather
  than skip (see §1/§9).
- `MessageHeaders::STREAM_BASED_SOURCED` is removed. Projections set it on every projected event, and nothing read
  it: a stream-sourced endpoint is recognised by the `#[StreamBasedSource]` attribute `#[Projection]` extends.
  **How to adapt:** delete any reference to the constant; a handler reading the `streamBasedSourced` header no longer
  receives it.
- `ecotone/lite-application` package is discontinued; use `ecotone/ecotone` `EcotoneLite::bootstrap()`.
- Laravel: `LaravelConnectionReference::defaultConnection()` resolves to the Ecotone DBAL factory (§5); `SHELL_VERBOSITY` handling in tests unchanged.
- **`#[Asynchronous]` requires an explicit `endpointId` on `#[InternalHandler]`**, as it
  already did for `#[CommandHandler]`/`#[EventHandler]`. Before, a generated endpoint id was accepted and failed later
  with an unrelated missing-channel error. Bootstrap now throws a `ConfigurationException` naming the class and method,
  ending with `should have endpointId defined for handling asynchronously`.
  **How to adapt:** add it — `#[InternalHandler('orders.process', endpointId: 'orders.process.endpoint')]`, and use
  that id with `run()` / consumer commands.
- **`changingHeaders: true` on `#[InternalHandler]` requires an Enterprise licence.** In this
  mode the returned `array` is merged into the message headers, the payload is left untouched, and the message
  continues to `outputChannelName`. Without a licence bootstrap throws `LicensingException` naming the method.
  **How to adapt:** provide the licence key, or move the header enrichment into a `#[Before(changeHeaders: true)]`
  interceptor on the handler that needs the headers.
- **Returning `null` in header-changing mode keeps the message.** For `changingHeaders: true` handlers and for
  `#[Before]`, `#[Presend]`, `#[After]` and `#[ChannelInterceptor]` with `changeHeaders: true`, a `null`/`void` return
  used to drop the message silently; it now passes the message on unchanged. If you relied on `null` to stop the flow,
  throw or route explicitly instead.
- **Gateway `iterable<T>` replies are converted element by element.** A `#[MessageGateway]`/`#[BusinessMethod]`
  declaring `@return iterable<Foo>` used to receive the raw array unconverted when the handler `return`ed
  an array (only a `yield`ing handler was converted). Each element now goes through the registered converters, as the
  return type says. If you worked around it by converting in the caller, remove that step.
- **A parameter documented as a list receives the list.** An `array` parameter documented `@param string[]`,
  `@param int[]` or `@param array<string>` — as the payload or a `#[Header]`, reached through a bus, a
  `#[BusinessMethod]`, an asynchronous channel or the `EventStore` gateway — failed on any non-empty array with
  `Cannot resolve parameter '…'` and `Reason: Call to a member function accepts() on null`. One documented as a list
  of objects (`@param Order[]`) refused a header already holding `Order`s with
  `Can't convert … from array<Order> to array<Order>`. Both now resolve; elements that are not of the documented type
  are still converted, or refused when no converter exists. If you removed a `@param` annotation or added
  `#[IgnoreDocblockTypeHint]` to get past either error, you can put it back.
- **`#[LogBefore]` / `#[LogAfter]` work.** In 1.x they threw on the first handler call and were unusable; they now log
  the payload (and headers with `logFullMessage: true`) through the configured PSR logger. They moved, with
  `#[LogError]`, to `Ecotone\Api\Attribute\LogBefore`, `Ecotone\Api\Attribute\LogAfter` and `Ecotone\Api\Attribute\LogError` (§13).
- **New, Enterprise: `#[ChannelInterceptor('channelName')]`.** A method with this attribute runs as a pre-send
  interceptor for that exact channel, with the same `changeHeaders` / `precedence` semantics as `#[Before]` /
  `#[Presend]`. In 1.x the attribute existed but did nothing. Nothing to change unless you had it in code expecting it
  to be ignored; without a licence bootstrap throws `LicensingException`.
- **The channel builders' `with…()` methods return the builder you called them on.** `withReceiveTimeout()`,
  `withAutoDeclare()`, `withFinalFailureStrategy()`, `withHeaderMapping()`, `withDefaultTimeToLive()`,
  `withDefaultDeliveryDelay()` and `withDefaultConversionMediaType()` were declared on an internal parent as `: self`,
  so static analysis read `DbalBackedMessageChannelBuilder::create('orders')->withReceiveTimeout(100)` as the internal
  `EnqueueMessageChannelBuilder` parent — a `#[ServiceContext]` declaring `: DbalBackedMessageChannelBuilder` was
  reported as returning the wrong type at phpstan level 3, and a subclass method chained after an inherited one was
  an undefined method. They now return `static`, as do the fluent methods of `AmqpBackedMessageChannelBuilder`,
  `DbalBackedMessageChannelBuilder` and `AmqpStreamChannelBuilder`; `AmqpBackedMessageChannelBuilder::create()`,
  which declared no return type, returns `self`. Runtime behaviour is unchanged. Nothing to change; drop any
  `@var` or baseline entry you added to silence it.
- **`EventSourcingConfiguration::withDefaults()` returns an `EventSourcingConfiguration`.** It was inherited from an
  internal base and built that base, so a `#[ServiceContext]` declaring `: EventSourcingConfiguration` failed with a
  `TypeError`, and chaining `withLoadBatchSize()` or any other `EventSourcingConfiguration` method was a call to an
  undefined method. It now behaves as `createWithDefaults()`.
- **DBAL 3 compatibility layer removed (internal).** With DBAL 4 as the minimum (see the top of this guide),
  `Ecotone\Dbal\Compatibility\QueryBuilderProxy` and `Ecotone\Dbal\Compatibility\SchemaManagerCompatibility` are gone,
  together with the version checks around `getSchemaManager()`, `ArrayParameterType`, `ParameterType` and
  `connect()`/`close()`; Ecotone calls DBAL 4 directly. Both classes were internal (`src/`, never part of `Api/`), so
  there is nothing to change. If you referenced them anyway, use the native methods: `$connection->createQueryBuilder()`
  with its own `executeQuery()` / `executeStatement()` / `fetch*()`, and
  `$connection->createSchemaManager()->tableExists($table)`.

### `#[Fetch]` without an Enterprise licence is refused at bootstrap

**Before:** `#[Fetch]` is an Enterprise feature, but the licence was checked only when the parameter was resolved: the
first message sent to a handler declaring it failed with a `MethodInvocationException` wrapping a
`LicensingException`. An application running without a licence booted normally, and one whose `#[Fetch]` handler was
never called never found out.

**Now:** bootstrap refuses `#[Fetch]` without an Enterprise licence, wherever it is declared — a command, event or
query handler, an asynchronous handler, an aggregate or saga handler, a `#[Before]` or `#[Around]` interceptor, or a
`#[ConsoleCommand]`. The `LicensingException` names the parameter, the method and both ways out:

```
#[Fetch] on $user in App\OrderService::place is available as part of Ecotone Enterprise, and this application runs without an Enterprise licence. Either obtain an Enterprise licence (see https://docs.ecotone.tech/enterprise), or remove #[Fetch] and load App\User in the handler body through its repository, for example a business interface method marked with #[Repository] that returns it.
```

An application that runs open-core today with `#[Fetch]` on a handler nothing calls stops booting.

**How to adapt:** provide the licence key (`licenceKey:` argument of `EcotoneLite`, `ecotone.licenceKey` in Symfony,
`licenceKey` in `config/ecotone.php` in Laravel, `licenceKey:` argument of `EcotoneLite`), or remove
`#[Fetch]` and load the aggregate in the method body through its repository — a business interface method marked
with `#[Repository]` that returns it. A handler nothing calls can simply be deleted.

### `#[ProjectionName]` that cannot be absent is refused at bootstrap without a licence

**Before:** a projection handler reading `#[ProjectionName] string $projectionName` booted without an Enterprise
licence and then failed on every event with a `MethodInvocationException` about the missing `projection.name` header,
which is set only under a licence.

**Now:** bootstrap refuses it with a `LicensingException` when the parameter is neither nullable nor defaulted, on an
event handler or a `#[ProjectionInitialization]`, `#[ProjectionDelete]`, `#[ProjectionFlush]` or `#[ProjectionReset]`
handler. The message names the parameter, the handler and the three ways out:

```
#[ProjectionName] on $projectionName of App\OrderList::onOrderPlaced requires the projection name, which is passed to a projection handler only under an Ecotone Enterprise licence, and this application runs without one: a parameter that is neither nullable nor defaulted would fail on every call. Either declare it as ?string $projectionName = null to receive null without a licence, remove #[ProjectionName] if the handler does not need the name (the projection declares it in #[Projection('order_list')]), or obtain an Enterprise licence (see https://docs.ecotone.tech/enterprise) and pass it with ServiceConfiguration::withLicenceKey().
```

A nullable or defaulted parameter is unchanged: without a licence it receives `null` (or its default), as before.

**How to adapt:** pick one of the three ways out the message names.

### `#[Stream]` on a projection is refused; `#[EmitToStream]` names where `emit()` writes

**Before:** on 2.0 betas up to 2.0.0-beta.17, `#[Stream('order_list_updates')]` on a `#[Projection]` class named the
stream `EventStreamEmitter::emit()` wrote to, but only under an Enterprise licence: without one `emit()` wrote to
`ecotone_event_stream` whatever the attribute said. On a projection the attribute also read as the stream the
projection consumes, which it never was. On 1.x `emit()` wrote to `projection_<projection name>` and took no attribute.

**Now:** the target of `emit()` has its own attribute, `#[EmitToStream]`, which works with and without a licence, and
`#[Stream]` on a `#[Projection]` class is refused at bootstrap:

```
#[Stream] is declared on the projection App\OrderList, where it could be read as the stream the projection reads or as the stream it emits to. Replace it with #[EmitToStream('order_list_updates')] to make EventStreamEmitter::emit() write there, which also declares the stream for EventStreamEmitter::linkTo(). The streams the projection reads are named with #[FromStream] or #[FromAggregateStream]; to declare a stream it reads, move #[Stream('order_list_updates')] to the class that owns the stream's events, or to any other class Ecotone scans.
```

`#[EmitToStream]` on a class that is not a projection is refused at bootstrap as well. Several projections may emit to
one stream, and a `#[Stream]` on another class may declare the same stream. A projection may emit to a stream it reads, `ecotone_event_stream` included.
`#[EmitToStream('ecotone_event_stream')]` and a `#[Stream('ecotone_event_stream')]` on a class mean the default stream,
where `StreamConfiguration::forDefault()` puts it, so they behave as leaving the attribute out. A projection must not handle an
event it emits or links itself, whichever stream the event goes to (see "A projection must not handle an event it
writes itself"). The name of the emitting projection reaches `emit()` in the message header
`ecotone_projection_emitting_projection`. It is not stored on the emitted event, and reading it is Enterprise, as
`#[ProjectionName]` is (see the next entry).

**How to adapt:**

- A projection carrying `#[Stream('name')]` because it emits: replace it with `#[EmitToStream('name')]`. A
  legacy name or a connection it carried moves to `StreamConfiguration`. Under a licence the events keep landing in the same
  stream.
- The same projection **without a licence** wrote its emitted events to `ecotone_event_stream` on those betas. After
  the change new events go to the named stream and the earlier ones stay in `ecotone_event_stream`. To keep one
  stream, either leave the attribute out, so `emit()` keeps writing to `ecotone_event_stream`, or copy the emitted
  events into the named stream before the release.
- A projection that emitted on 1.x: add `#[EmitToStream('projection_<projection name>')]` and
  `StreamConfiguration::createdByEcotone1('projection_<projection name>')`, with the name read from `event_streams.real_stream_name` (§3).
- A projection carrying `#[Stream]` to declare a stream it reads, as a projection run in a composable unit did: move
  the attribute to another class the application scans.
- An application on an earlier 2.0 beta that combined `#[Stream('ecotone_event_stream')]` on any class with
  `EventSourcingConfiguration::withDefaultEventStreamTableName()` or with an `EventSourcingConfiguration` on a
  non-default connection: on those betas the attribute won, and the whole default stream (every aggregate without its
  own `#[Stream]`, and what projections emitted there) was stored in the table `ecotone_event_stream` on the default
  connection. Now `StreamConfiguration::forDefault()` decides, so the application reads and writes the configured table, and the events
  written on the betas are no longer read. **Nothing refuses this at bootstrap.** Keep them in one of two ways, before
  the release:
  - point the configuration at where the events are: leave `StreamConfiguration::forDefault()` out, which is the table
    `ecotone_event_stream` on the default connection; or
  - copy the events into the configured table, with the application stopped, in the order they were recorded:
    `INSERT INTO <configured_table> (event_id, event_name, payload, metadata, created_at) SELECT event_id,
    event_name, payload, metadata, created_at FROM ecotone_event_stream ORDER BY no`. When the configured connection
    is another database, export the rows in that order and import them there.

  An application with the default configuration, or without `#[Stream('ecotone_event_stream')]`, is not affected.

### Reading the header `ecotone_projection_emitting_projection` without a licence is refused at bootstrap

**Before:** there was no such header. A projection handler learned its projection's name only through
`#[ProjectionName]`, under an Enterprise licence.

**Now:** every message a projection handler or `#[ProjectionFlush]` method receives carries the projection's name in
the header `ecotone_projection_emitting_projection`, with and without a licence, because `EventStreamEmitter::emit()`
finds its stream by it. Like the other projection headers it also travels on the commands and events that handler
sends. Reading it is Enterprise: without a licence, bootstrap refuses with a `LicensingException` a parameter of any
handler or interceptor carrying `#[Header('ecotone_projection_emitting_projection')]`, and an attribute expression that
names the header, such as `#[Payload("headers['ecotone_projection_emitting_projection']")]`:

```
#[Header('ecotone_projection_emitting_projection')] on $projectionName of App\OrderList::onOrderPlaced reads the name of the projection the message comes from, which is available only under an Ecotone Enterprise licence, and this application runs without one. Either obtain an Enterprise licence (see https://docs.ecotone.tech/enterprise), pass it as the licenceKey of your framework's Ecotone configuration or of EcotoneLite::bootstrap() and take the name with a #[ProjectionName] parameter, or remove the parameter.
```

With a licence the header is read like any other.

**How to adapt:** nothing for an application that does not name the header. Otherwise take the name with
`#[ProjectionName]` under a licence, or remove the parameter or the header from the expression.

### A bare boolean console option switches it on, on Symfony and Laravel

**Before:** a boolean option given without a value — `bin/console ecotone:migration:database:setup --initialize`,
`php artisan ecotone:run orders --stopOnFailure` — reached the command as `null` and was read as its default, so
`--initialize` created no table and exited successfully. Only `--initialize=true` (or `true` from code) worked, while
Ecotone's own missing-table messages print the bare form.

**Now:** a bare boolean option is `true`; `--initialize=false` and leaving the option out keep their meaning.

**How to adapt:** nothing. Deployment scripts that already pass `--initialize=true` behave as before.

### Finish-when-no-messages keeps the run's other limits

**Before:** `PollingMetadata::withFinishWhenNoMessages()` set the handled-message, execution-amount and
execution-time limits to zero, so `ecotone:run orders --finishWhenNoMessages --executionTimeLimit=2000` ignored the
time limit, `--handledMessageLimit` was ignored the same way, and a run of a queue that kept receiving messages never
stopped.

**Now:** every limit stays as configured and the run stops at whichever comes first: no message left, the handled
messages, the executions, or the execution time. `ExecutionPollingMetadata::createWithFinishWhenNoMessages()` clears
the handled-message, execution-amount and execution-time limits on purpose, so a test drains the channel whatever the
endpoint's own polling metadata says. Before, it left the execution-amount limit as configured, so an endpoint whose
`PollingMetadata` set `withExecutionAmountLimit()` capped a test run at that many executions.

**How to adapt:** drop a limit you passed together with `--finishWhenNoMessages` (or `withFinishWhenNoMessages(true)`)
only if you relied on it being ignored. An endpoint whose `PollingMetadata` sets a limit and calls
`withFinishWhenNoMessages(true)` now honours that limit; remove the limit to drain the channel in one run.

### Finish-when-no-messages stops on the first empty receive

**Before:** a run with finish-when-no-messages stopped only once 10 ms of the clock had passed without a message.
On a pinned test clock that took about ten polls, and against a broker each empty poll waits for the broker's receive
timeout, so a test run of an idle AMQP queue took about ten seconds.

**Now:** no clock decides it: an idle queue without tenants ends the run on its first receive that returns no message.
With tenants, or with a dynamic channel that receives from several channels, the run ends once each of them was found
empty (see the next section), and the receive no longer waits for the receive timeout (see the section after it). A
receive that failed — a lost connection retried through the connection retry template — is not an empty one: the run
keeps going and handles the messages waiting behind it, where before that failed poll ended the run. A channel that
stays unreachable is retried through the whole connection retry template, and then the run throws the connection
failure, where before it ended quietly: `ecotone:run orders --finishWhenNoMessages` against a database or broker that
is down now exits with an error after the back-off — about two minutes with the default `exponentialBackOff(1000,
3)->maxRetries(5)`.

**How to adapt:** nothing, unless a test relied on a message becoming available a few milliseconds after the channel
went empty within the same run: call `run()` again after it arrives. A cron job or CI step that runs
`--finishWhenNoMessages` and must give up sooner on an unreachable channel bounds the run with `--executionTimeLimit`,
or shortens the back-off with `ServiceConfiguration::withConnectionRetryTemplate()`.

A consumer with an initial delay now waits for it, receives once, and then stops. Before, the delay already passed the
10 ms window, so the run stopped without receiving.

A polled-method consumer has no queue to drain, so it stops after its first execution: a `#[Polling]` projection and a
`#[Scheduled]` method. The value a `#[Scheduled]` method
returns is still sent to its channel and handled, and a method returning `null` stops the run as before. A `#[Polling]`
projection's one execution projects every event in its stream, so `$ecotone->run('tickets_runner',
ExecutionPollingMetadata::createWithFinishWhenNoMessages())` leaves it caught up. Before, these runs stopped only once
10 ms of the clock had passed, which on a pinned test clock depended on how long the execution took.

### A finish-when-no-messages run waits for its schedule once

**Before:** an endpoint of a channel with a cron, a cron expression or a fixed-rate expression waited for its schedule
before every receive, also in a run with `--finishWhenNoMessages`. With the cron `0 * * * *` and three waiting
messages such a run handled one message an hour, and ended an hour after the last one.

**Now:** the run waits for its schedule before the first receive only. Then it handles all waiting messages one after
another and ends when no message is left. A receive that failed is retried after the back-off of the connection retry
template, not at the next time of the schedule. The same holds for a `#[KafkaConsumer]` or `#[RabbitConsumer]` method.

Unchanged: a run without finish-when-no-messages keeps its schedule between receives, a `#[Scheduled]` method is called
once, and the limits of the run still end it.

**How to adapt:** nothing, unless the schedule was there to slow down the handling in such a run. To handle one message
per run, add `--handledMessageLimit=1`; to keep the pace, run the consumer without `--finishWhenNoMessages`.

### Finish-when-no-messages ends after every tenant and every channel was found empty

**Before (2.0.0-beta.18):** the first empty receive ended the run, also when it had polled only one of several tenants
or one of several channels. With tenants `a`, `b`, a run that found `a` empty ended while a message of `b` was
waiting; a `DynamicMessageChannelBuilder::createRoundRobin('orders', ['one', 'two'])` ended at an empty `one` while
`two` had messages, also without tenants.

**Now:** the run ends once a whole cycle found no message. A cycle is one receive for every tenant on every channel: as
many empty receives in a row as there are tenants in the `MultiTenantConfiguration` times channels the dynamic channel
receives from. A received message starts the count again, when it is received and once more when it was handled, and so
does a receive that failed. A channel that `createThrottlingStrategy()` skips counts as an empty receive. A dynamic
channel that receives from other dynamic channels counts its own channels times the most any of them needs. A channel
with `withCustomReceivingStrategy()` counts as one channel, and one plain channel without tenants still ends the run on
its first empty receive. With `withCoroutines()` the coroutines of one consumer count together.

The endpoints of one process take their tenants from one shared order. The run reaches every tenant on every channel as
long as no other endpoint of the same process, such as a second consumer or a coroutine message channel, takes
tenants while it runs.

Only consumers of a channel count tenants and channels. A `#[KafkaConsumer]` or `#[RabbitConsumer]` method reads the
same topic or queue whatever the tenants are, so its run still ends on the first empty receive.

**How to adapt:** nothing in the configuration. An idle run receives once for every tenant on every channel before it
ends. What each of those empty receives costs depends on the channel:

- DBAL, AMQP queue, Redis: it does not wait, so the run only makes more queries. `withReceiveTimeout()` is not used in
  such a run.
- SQS: one second, whatever `withReceiveTimeout()` says.
- AMQP stream: up to one second, or the channel's own `withReceiveTimeout()` when you set one.
- Kafka: until every assigned partition was read to its end, at most the receive timeout (10 seconds by default). A
  consumer that has no partition assigned yet waits up to 10 seconds, also with a shorter timeout.

With four tenants and three SQS channels an idle run therefore takes about twelve seconds. Bound a run that must end
sooner with `--executionTimeLimit`.

A test or cron job that ran `--finishWhenNoMessages` several times to reach every tenant or channel needs one run.

### Finish-when-no-messages does not wait for the receive timeout

**Before (2.0.0-beta.8):** the empty receive that ends a finish-when-no-messages run still waited the channel's
receive timeout, 10 seconds by default, so `ecotone:run orders --finishWhenNoMessages` or
`$ecotone->run('orders', ExecutionPollingMetadata::createWithFinishWhenNoMessages())` on an idle queue took that
long to end.

**Now:** the receive that finds no message does not wait. A DBAL, AMQP queue or Redis consumer polls once and the
run ends at once. An SQS consumer long-polls for one second, because a short poll (`WaitTimeSeconds=0`) samples a
subset of the SQS servers and may report an empty queue that is not. An AMQP stream consumer waits at most one
second for the broker to start delivering, unless the channel sets its own receive timeout with `withReceiveTimeout()`,
which is then waited. A DBAL, AMQP queue, Redis or SQS channel's `withReceiveTimeout()` is not applied to that one
receive.
A DBAL message whose delivery delay has not passed is not a waiting message: the run ends and the next run handles it
once it is due, where before a delay shorter than the receive timeout was waited out within the run.

**How to adapt:** nothing, unless a drain relied on a message published a few seconds after the queue went empty
being handled in the same run; run again, or bound the run with `--executionTimeLimit` and no
`--finishWhenNoMessages`.

### Every console command a module registers runs as a console command

**Before:** a console command registered by a module rather than by `#[ConsoleCommand]` carried the
`ConsoleCommand` endpoint annotation only when the module asked for it. `ecotone:deduplication:remove-expired-messages`
and `ecotone:tracing:remove-expired-traces` did not, so no `ConsoleCommand` interceptor ran for them: an application
interceptor with `pointcut: ConsoleCommand::class` did not wrap them, and a `--header tenant:<name>` did not
activate that tenant around them.

**Now:** every registered console command carries `ConsoleCommand`, so the console command's interceptors wrap it
like an application `#[ConsoleCommand]`. The two cleanup commands still run without the console command's database
transaction (`#[WithoutDatabaseTransaction]`), because they delete in short batches. `ecotone:run` and `ecotone:list`
are not wrapped by any `ConsoleCommand` interceptor, as before: a consumer gives each message its own transaction.

The same holds for a console command your own module registers from code, as a handler plus
`ConsoleCommandConfiguration` or through `ConsoleCommandModule::prepareConsoleCommandForReference()`: it now runs in
the console command's database transaction (and the AMQP one, when enabled for console commands), where before it
ran with none unless the module asked for `ConsoleCommand`. `prepareConsoleCommandForReference()` no longer takes the
`$discoverableByConsoleCommandAttribute` argument.

**How to adapt:** nothing, unless an interceptor with `pointcut: ConsoleCommand::class` must not run for the two
cleanup commands; narrow its pointcut to the commands it is for. A module command doing batched or long work adds
`#[WithoutDatabaseTransaction]` to its handler's endpoint annotations; one that must not be treated as a console
command at all is registered with `ConsoleCommandConfiguration::withoutConsoleCommandInterception()`. Drop the
fourth argument from `prepareConsoleCommandForReference()` calls.

### A message handled by `ecotone:run` keeps its own correlation id and headers

**Before:** `ecotone:run` kept its console command as the propagation context for as long as the consumer ran. Every
message the consumer handled got the console command's correlation id in place of its own, the console command's id
as its parent id, and the command's parameters and `--header` values as extra headers
(`ecotone_console_one_time_command_consumerName` and the like). All messages handled by one consumer process
therefore shared one correlation id, and so did everything they sent.

**Now:** a consumed message starts its own propagation context, so it keeps the correlation id, parent id and headers
it was sent with, and the messages its handler sends inherit those. A handler that read a `--header` value of
`ecotone:run` from the headers of the consumed message no longer finds it there; send the value with the message, or
read it from the application's configuration.

### A DBAL channel consumer waits through Ecotone's clock

**Before:** a DBAL channel consumer polling an empty queue slept in real time between its polls, whatever clock the
application ran on. A test on a pinned clock (`bootstrapFlowTesting(initialTime: ...)`) running such a consumer with
`ExecutionPollingMetadata::createWithTestingSetup()` therefore never reached its 100 ms execution time limit on the
pinned clock and polled for about ten seconds of real time before another limit stopped it.

**Now:** the consumer sleeps through Ecotone's clock, as the DBAL subscription consumer already did. In production
that is the system clock and nothing changes. On a pinned test clock, an empty poll advances the clock by the time it
would have waited (the receive timeout, at most the execution time limit left), so the run stops at its execution
time limit at once and the `#[OnConsumerStop]` handler observes the clock moved by that limit, e.g.
`00:00:00.200` after an idle run with the testing setup.

**How to adapt:** a test that asserted an exact timestamp read after a run of an idle DBAL channel on a pinned clock
now sees it advanced by the execution time limit; read the clock before the run, or assert the value the run produces.

### An expired message on a DBAL channel is removed and no longer holds back the messages behind it

**Before:** when the time to live of a message (`#[TimeToLive]`, the `timeToLive` header or
`withDefaultTimeToLive()`) ended just before a DBAL channel consumer reached it, the consumer took the messages behind
it too and handled none of them. All of them, the expired one included, were handled only after the redelivery time,
20 minutes by default. With messages of different priorities, acknowledging one message could delete another one that
was never handled (seen on SQLite, MySQL and MariaDB). A forwarding run of an outbox (`OutboxForwardingMessageChannel`,
Enterprise) that met two batches of only expired messages counted the outbox as empty and forwarded nothing.

**Now:** the consumer removes an expired message when it meets it, together with every other expired message of the
DBAL channels in that table that no consumer has taken, and handles the valid ones behind it in the same run. An
acknowledgement removes only its own message. The outbox fills its batch with valid messages only, however many
expired ones are in front of them. Before claiming a batch, the outbox removes up to 1000 unclaimed expired messages
from its own channel. If more remain or a lock conflict interrupts cleanup, the next call tries again. Those rows
cannot fill a batch while they wait for cleanup. The table is unchanged and needs no migration.

As before, a message that is delivered again is handled even when its time to live has ended meanwhile. That includes
an expired one whose consumer stopped after taking it and before removing it.

**How to adapt:** nothing for most applications. A handler that has to run for late messages too needs a longer time to
live, or none. A metric, an alert or a test that counted the late deliveries sees none any more, and messages behind an
expired one arrive in the same run instead of about 20 minutes later.

### An idle consumer of an asynchronous channel waits between empty receives

**Before:** a consumer of an asynchronous channel asked its channel again one millisecond after a receive that found
no message. A channel whose receive returns at once when it is empty (Laravel Queue, Symfony Messenger, an in-memory
queue) was therefore asked hundreds of times a second by every idle consumer, each time with a database or broker
call.

**Now:** after a receive that finds no message the consumer waits before the next one: 0.3 s, then 0.9 s, then 2.7 s
for every further empty receive. The wait is counted from the moment the receive started, so a channel that already
blocked that long (AMQP, DBAL, SQS, Redis, Kafka with their receive timeouts) is not delayed further. A handled
message brings the wait back to 0.3 s, and while messages keep coming they are handled one after another with no
wait. The wait ends at the consumer's execution time limit.

Unchanged: a consumer run with `finishWhenNoMessages`, an inbound channel adapter (`#[Scheduled]`,
`#[KafkaConsumer]`, `#[RabbitConsumer]`), and a consumer of a dynamic channel (`DynamicMessageChannelBuilder`), where
an empty channel of one tenant says nothing about the others.

**How to adapt:** nothing for most applications. On a channel without a blocking receive, a message sent to a channel
that has been empty for a while is picked up at most 2.7 s later than before; a channel that must react within
milliseconds is one with a blocking receive (AMQP, DBAL, Redis, SQS). A test that runs a consumer on the pinned clock
without `finishWhenNoMessages` and asserts the time of a message that arrives while the consumer is idle sees the
later time.

### A consumer receives its next message without a one-millisecond pause

**Before:** a consumer that polls continuously (an asynchronous channel, `#[KafkaConsumer]`, `#[RabbitConsumer]`)
planned each receive one millisecond after the previous one, also while messages were waiting, so one consumer handled
at most 1,000 messages a second however fast the broker and the handler were. The pauses counted as executions, so
`executionAmountLimit: 3` handled two messages. The initial delay counted as an execution of its own too, so a
consumer whose delay was longer than its execution time limit stopped without receiving.

**Now:** the next receive starts as soon as a message is handled; a consumer waits only after a receive that found no
message. `executionAmountLimit` counts receives. The initial delay does not count towards it, and a run always receives
once after the delay, also when the delay is longer than the execution time limit or the consumer is told to stop
during it.

Unchanged: a consumer with a cron expression or a fixed rate expression, and `#[Scheduled]` methods, keep their rate.

**How to adapt:** nothing for most applications. A consumer that relied on the pause to limit its throughput sets a
`cronExpression` or a `fixedRateExpression` on its `#[Poller]`. An `executionAmountLimit` raised to make up for the
pauses can be lowered to the number of receives wanted. A test that asserts the pinned clock after `run()` no longer
sees it move one millisecond per message. On a channel with a blocking receive, a run that handled messages and then
waited until its execution time limit now ends where an idle run ends, after one more empty receive: `00:00:00.200`
instead of `00:00:00.101` with the testing setup on a DBAL channel. Read the clock before the run, or assert the value
the run produces.

### A Kafka publisher waits for Kafka's own delivery report

**Before:** a publish waited a fixed time for Kafka to confirm the message: 12 s, or the
`confirmationTimeoutInMilliseconds` of `withHighThroughputPublishing()`. The `message.timeout.ms` and
`request.timeout.ms` of the publisher never reached the messages, so librdkafka used its own topic defaults: it
kept trying to deliver a message for 300 s and waited 30 s for a request. Only a `TopicConfiguration` of the topic
could set them. When the broker was slow to confirm, Ecotone reported the publish as failed while librdkafka still
delivered the message, and a retry of the publish stored it a second time.

**Now:** the publisher's `message.timeout.ms` and `request.timeout.ms` apply to every message it sends, and a
publish waits as long as librdkafka may take to report: `message.timeout.ms` plus `request.timeout.ms`, plus the
second librdkafka takes to notice a timeout. A publish that fails, fails with the reason Kafka reports, such as
`Local: Message timed out`, and Kafka will not deliver that message later. The defaults are 20 s for
`message.timeout.ms` (8 s configured and 300 s applied before) and 10 s for `request.timeout.ms` (15 s configured
and 30 s applied before), so a request that hangs leaves librdkafka time to send the message once more. A publish
to an unreachable broker fails after about 20 s, and one whose request hangs after at most 31 s; the process waits
that long. A
`TopicConfiguration` that sets either timeout for the publisher's topic still applies when the publisher does not
set it, and Ecotone waits for it too.

A `confirmationTimeoutInMilliseconds` now bounds librdkafka's timeouts. When neither is set, two thirds of it go to
`message.timeout.ms` and one third to `request.timeout.ms`; when one is set, the other gets what remains. Refused
while the application boots: a confirmation timeout shorter than the two timeouts set, or not longer than the one
timeout set, and a `message.timeout.ms` not longer than `linger.ms` (20 ms with batch publishing), which librdkafka
refuses at the first publish, and a `message.timeout.ms` of 0, with which librdkafka never gives up and never
reports. `KafkaPublisherConfiguration::DEFAULT_CONFIRMATION_TIMEOUT` is removed: there is no fixed wait any more.

**How to adapt:** to fail faster against an unreachable broker, pass a shorter `confirmationTimeoutInMilliseconds`
to `withHighThroughputPublishing()`, or set `message.timeout.ms` and `request.timeout.ms` with
`setConfiguration()`. An application that sets a timeout and a confirmation timeout keeps the confirmation timeout
longer than the timeouts set.

### A Kafka consumer with assigned partitions honours a short execution time limit

**Before:** every poll of a Kafka consumer waited at least ten seconds (`MINIMUM_REQUIRED_TIME_FOR_LOAD_BALANCING`),
also once the consumer group had assigned its partitions, so `ecotone:run orders --executionTimeLimit=1000` or a test
run with `ExecutionPollingMetadata::createWithTestingSetup()` on an idle topic ended after ten seconds, not one.

**Now:** the ten-second floor applies only while the consumer has no partition assignment yet, which is the time the
group needs to balance. Once assigned, a poll waits the configured receive timeout bounded by the execution time
limit, as every other channel does, so an idle run stops at its execution time limit. A consumer leaves its group
when its run ends (see the rebalance entry below), so every run starts unassigned: the floor applies again until the
group assigns its partitions, and a run on an idle topic lasts at least ten seconds.

**How to adapt:** nothing. A run that relied on the floor to give a rebalance time after a consumer joined later keeps
its execution time limit at or above ten seconds.

### The receive timeout of `KafkaConsumerConfiguration` takes effect

**Before:** `KafkaConsumerConfiguration::withReceiveTimeoutInMilliseconds()` was ignored. A consumer waited ten seconds
for a message, or as long as `KafkaMessageChannelBuilder::withReceiveTimeout()` said.

**Now:** the consumer of the endpoint the configuration names waits that long: a `#[KafkaConsumer]`, or a Kafka message
channel, also one read through a dynamic channel. A receive timeout set on the message channel wins over it, and with
neither it stays at ten seconds. While the consumer has no partition assigned yet, it still waits at least ten seconds.

**How to adapt:** nothing when you did not call it. If you did and want the old wait, remove the call.

### Stopping one Kafka consumer leaves other endpoints running

**Before:** when two endpoints polled the same Kafka channel in one process, stopping one closed both consumers.
If the other endpoint was still handling a message, it could receive that message again.

**Now:** when an endpoint finishes polling, it closes only its own Kafka consumers.
For all transports, a run that ends before its first poll leaves the channel alone. Custom channels should
release resources allocated during polling in `onConsumerStop()`. The endpoint still emits `OnConsumerStop`.

**How to adapt:** no configuration change is needed. Stop each endpoint when it finishes its work.

### A dynamic message channel stops the channels it polled

**Before:** a Kafka consumer behind a dynamic channel could keep its partitions until the process ended.
Another application in the same group could then wait for messages that the stopped consumer still held.

**Now:** when the run ends, the dynamic channel calls `onConsumerStop()` once on each channel it polled,
including channels that returned no message. If a callback fails, the other callbacks still run and the first
failure reaches the caller.

**How to adapt:** Kafka consumers leave their groups automatically. If you supply a custom `PollableChannel`,
make sure its `onConsumerStop()` releases the resources used by that run and allows the next run to poll again.

### A Kafka consumer reads every assigned partition before it counts a receive as empty

**Before:** a Kafka consumer took the end of one partition (`enable.partition.eof`, which
`KafkaConsumerConfiguration::createWithDefaults()` switches on) for an empty receive, although its other partitions
still held messages, and a partition reports its end again after each message read from it. A consumer of a Kafka
message channel (`KafkaMessageChannelBuilder`) therefore waited 0.3 s, 0.9 s or 2.7 s between waiting messages: 100
messages on a topic with 64 partitions took 4.6 to 12.7 s, and take 0.1 to 0.2 s now. A consumer run with
`finishWhenNoMessages`, also a `#[KafkaConsumer]`, ended at the end of the first partition it read, leaving the
messages of the others for the next run.

**Now:** a receive goes on past the end of a partition until it gets a message, reaches its receive timeout, or every
partition assigned to the consumer has reported its end. The consumer waits between receives only when nothing is
waiting on any of its partitions, and `finishWhenNoMessages` ends once every assigned partition is read, without
waiting for the receive timeout. On coroutines (`withCoroutines()`) each coroutine counts the partitions assigned to
it.

Unchanged: a consumer whose application sets `enable.partition.eof` to `false` gets no report of a partition's end,
so its receive ends at a message or at the receive timeout, as before, and `finishWhenNoMessages` ends at the first
receive timeout.

**How to adapt:** nothing. A run with `finishWhenNoMessages` handles more messages than before when its topic has
several partitions; a test that counted on it stopping early gives the run a `handledMessageLimit`.

### A Kafka consumer commits what it handled of the partitions taken from it in a rebalance

**Before:** a Kafka consumer with `commitIntervalInMessages` above 1 (`#[KafkaConsumer(commitIntervalInMessages: 10)]`,
`KafkaMessageChannelBuilder::withCommitInterval(10)`) kept the offsets of the messages it handled since its last commit
when a rebalance took a partition from it, for example when another process of the consumer started. The partition's
next owner started from the last commit and handled those messages again, and the old owner's later commit could set
the partition's position back.

**Now:** the consumer commits the handled messages of the partitions taken from it before giving them up, and leaves
them out of its later commits, so the next owner starts after the last handled message. This works with the default
assignment and with `partition.assignment.strategy` set to `cooperative-sticky`; with `cooperative-sticky` it needs
php-rdkafka 6 built against librdkafka 1.6 or newer (`RdKafka\KafkaConsumer::incrementalAssign()`), and on an older
build the consumer hands over partitions as before, without this commit.

To take part in the rebalance, every consumer of the group serves it while it polls, so a consumer now leaves its
group when its run ends: a consumer that stayed in the group without polling would hold up the rebalance of the whole
group. Before, it stayed joined between runs of the same application. Every run now joins the group again and waits
for its assignment, which takes the broker's `group.initial.rebalance.delay.ms` (3 seconds by default) and keeps a
run on an idle topic going for at least ten seconds, also with a shorter execution time limit.

**How to adapt:** nothing for `ecotone:run`, which runs once per process. A test that runs the same Kafka consumer
several times on an idle topic takes at least ten seconds per run; give each run a `handledMessageLimit` so it stops
once the expected messages are handled. A message is still handled again when a consumer stops without committing
(a crash).

### A `#[KafkaConsumer]` endpoint polls continuously

**Before:** a `#[KafkaConsumer]` endpoint polled at the default fixed rate of `PollingMetadata` (one second), so it
handled at most one message per second, also with many messages waiting in its topic.

**Now:** it polls again as soon as a message is handled, like the consumer of a Kafka channel, and a poll waits up to
the receive timeout for the next message. A fixed rate set for the endpoint with
`PollingMetadata::create('<endpoint id>')->withFixedRateInMilliseconds()` is not used any more, as for every consumer
of a channel; a cron set with `withCron()` and a fixed rate expression set with `withFixedRateExpression()` still are.

**How to adapt:** nothing for most applications. An application that relied on the fixed rate to slow its consumer
down limits it with `withHandledMessageLimit()` and runs it on a schedule, or throttles in its handler.

### A RabbitMQ, Redis or SQS message consumer polls continuously

**Before:** an endpoint consuming a queue directly (`#[RabbitConsumer]`, or a `#[MessageConsumer]` set up with
`AmqpMessageConsumerConfiguration`, `RedisMessageConsumerConfiguration` or `SqsMessageConsumerConfiguration`) polled
at the default fixed rate of `PollingMetadata` (one second), so it handled at most one message per second, also with
many messages waiting in its queue.

**Now:** it polls again as soon as a message is handled, like the consumer of a channel, and a poll waits up to the
receive timeout for the next message. A fixed rate set for the endpoint with
`PollingMetadata::create('<endpoint id>')->withFixedRateInMilliseconds()` is not used any more, as for every consumer
of a channel; a cron set with `withCron()` and a fixed rate expression set with `withFixedRateExpression()` still are.

**How to adapt:** nothing for most applications. An application that relied on the fixed rate to slow its consumer
down limits it with `withHandledMessageLimit()` and runs it on a schedule, or throttles in its handler.

### One default RabbitMQ connection name for both drivers

**Before:** the default RabbitMQ connection was looked up under a driver's class name:
`AmqpConnectionReference::DEFAULT` was `Ecotone\Api\Amqp\AmqpExtConnectionFactory`, and stream channels had a second
default, `AmqpConnectionReference::DEFAULT_STREAM` (`Ecotone\Api\Amqp\AmqpLibConnectionFactory`). An application
running on `php-amqplib` either registered its `AmqpLibConnectionFactory` under the ext class name, or passed its own
name to every channel and then failed on its first send with
`Reference Ecotone\Api\Amqp\AmqpExtConnectionFactory was not found in definitions`, because RabbitMQ transactions
still looked up the default.

**Now:** `Ecotone\Api\Amqp\AmqpConnectionFactory` is an interface that `AmqpExtConnectionFactory` and
`AmqpLibConnectionFactory` both implement, and it is the one default name: `AmqpConnectionReference::DEFAULT`, used by
queue channels, stream channels, publishers, consumers and transactions alike. `AmqpConnectionReference::DEFAULT_STREAM`
and `AmqpConnectionReference::defaultStreamConnection()` are removed. A stream channel whose connection is not an
`AmqpLibConnectionFactory` is refused when it is consumed, with a message naming the connection and the way out.

**How to adapt:** register the connection under the interface, with the driver you use:

```php
// before
[AmqpExtConnectionFactory::class => new AmqpExtConnectionFactory(['dsn' => $dsn])]

// now, on the amqp extension
[AmqpConnectionFactory::class => new AmqpExtConnectionFactory(['dsn' => $dsn])]

// now, on php-amqplib
[AmqpConnectionFactory::class => new AmqpLibConnectionFactory(['dsn' => $dsn])]
```

```yaml
# Symfony; class is AmqpLibConnectionFactory on php-amqplib
Ecotone\Api\Amqp\AmqpConnectionFactory:
    class: Ecotone\Api\Amqp\AmqpExtConnectionFactory
    arguments: ['%env(AMQP_DSN)%']
```

```php
// Laravel; new AmqpLibConnectionFactory(...) on php-amqplib
$this->app->singleton(AmqpConnectionFactory::class, fn () => new AmqpExtConnectionFactory(config('amqp.dsn')));
```

Drop `amqpConnectionReferenceName: AmqpLibConnectionFactory::class` from `AmqpStreamChannelBuilder::create()` and replace
`AmqpConnectionReference::DEFAULT_STREAM` with `AmqpConnectionReference::DEFAULT`. An application that used the ext driver
for queues and the lib driver for streams either moves both to `AmqpLibConnectionFactory`, or keeps the second
connection under a name of its own and passes that name to its stream channels.

An application that registers its connection only under a name of its own, and nothing under
`AmqpConnectionFactory`, passes that name to every channel, publisher and consumer and also names it in
`AmqpConfiguration`, whether RabbitMQ transactions are on or off:

```php
#[ServiceContext]
public function amqp(): AmqpConfiguration
{
    return AmqpConfiguration::createWithDefaults()->withDefaultConnectionReferenceNames(['billing_broker']);
}
```

Without it the application is refused with `RabbitMQ connection 'Ecotone\Api\Amqp\AmqpConnectionFactory' is not
registered as a service` followed by these two ways out; the same refusal is given for every connection name a
channel (also one inside a dynamic channel), publisher or consumer uses that is not registered. When it comes depends
on how the application is booted: Symfony and `EcotoneLite::bootstrap()` refuse the application while it boots;
Laravel, Tempest and an application booted with `EcotoneLite::bootstrapFlowTesting()` boot and are refused on the first
message sent or consumed. Before, every application booted and its first message failed with PHP's
`InvalidArgumentException` (`Reference ... was not found in definitions`); it is now an
`Ecotone\Messaging\Config\ConfigurationException`. The refusal of a stream channel on a connection that is not an
`AmqpLibConnectionFactory` changed type the same way, from `Ecotone\Messaging\Support\InvalidArgumentException` to
`ConfigurationException`, and still comes when the channel is consumed. A `catch` or `expectException()` on the
previous types has to name the new one.

`#[AmqpTransaction]` without an argument opens its transaction on the default name; before this release it failed on
every connection. With a connection under a name of its own the attribute names it,
`#[AmqpTransaction(['billing_broker'])]`, and a name that is not in `withDefaultConnectionReferenceNames()` (or, without
that call, is not the default) is refused when the application boots.

### Symfony and Laravel `defaultConnectionExceptionRetry` is applied as configured

**Before:** both integrations passed `maxAttempts` as the back-off multiplier and `multiplier` as a maximum delay in
milliseconds, and set no attempt limit. With the shipped example (`initialDelay: 100, maxAttempts: 3, multiplier: 2`)
the first retry's 100 ms delay already exceeded the "maximum delay" of 2 ms, so a lost connection was never retried;
with `initialDelay: 0` it was retried forever.

**Now:** `initialDelay` and `multiplier` shape an exponential back-off and `maxAttempts` is the number of reconnection
attempts before the consumer gives up.

**How to adapt:** check that the configured values describe the reconnection behaviour you want — they now take effect.
The key itself has since moved to `ServiceConfiguration::withConnectionRetryTemplate()` in a `#[ServiceContext]` method (§12).

### A DBAL channel send that lost its transaction's connection is not retried in place

**Before:** a message that failed to reach a DBAL channel was retried in place by the channel's send retries (or sent
to its error channel), even when the failure was the database connection of the transaction it was sent in being lost
(a database restart). Doctrine reset that connection, and the retry wrote the message on a fresh connection in
autocommit, outside the transaction it belonged to. The transaction then failed to commit, the command or consumed
message ran again, and the outbox message was sent twice.

**Now:** such a send fails with `Ecotone\Api\Messaging\DatabaseTransactionLost`, which the send retries and the channel's error channel
leave alone: the transaction rolls back and the whole command or consumed message is retried — by the instant retries
a transactional command bus and asynchronous endpoint have by default (§9), or by the consumer's redelivery. Every
other send failure is retried and dead-lettered as before, inside a transaction or outside one, on DBAL and on brokers.

**How to adapt:** nothing for most applications. With a transactional command bus whose instant retries are turned
off (`InstantRetryConfiguration::createWithDefaults()->withCommandBusRetry(false)`), or that lists its retry
exceptions without `DatabaseTransactionLost::class`, such a command now fails with `DatabaseTransactionLost`: turn the
command bus retry back on, add `DatabaseTransactionLost::class` to the listed exceptions, or catch it and send the
command again in the caller. A console command run in a transaction and a transaction the application opened itself are
not retried by Ecotone: run the command again, or retry the work that opened the transaction. To keep the message being
stored and retried in place instead, run its handler without a database transaction: `#[WithoutDatabaseTransaction]`
on the handler, or `DbalConfiguration::createWithDefaults()->withTransactionOnCommandBus(false)`,
`->withTransactionOnAsynchronousEndpoints(false)` or `->withTransactionOnConsoleCommands(false)`.

### A Laravel connection recovers after the database restarts

**Before:** Ecotone wrapped the PDO object the Laravel connection held when Ecotone first used it. After a database
restart a consumer on a DBAL channel, the dead letter or the outbox over a `LaravelConnectionReference` reconnected to
that same dead PDO: every message failed with `no connection to the server`, then `There is already an active
transaction`, until the worker was restarted.

**Now:** Ecotone connects through the Laravel connection each time it connects. A failure Laravel recognises as a lost
connection drops Laravel's PDO and is raised as Doctrine's `ConnectionLost`, so the consumer reconnects, the failed
message is redelivered, and the worker keeps handling messages. A connect the database refuses while it is still
starting is raised as Doctrine's `ConnectionException`, so the consumer backs off with its connection retry template
(`ServiceConfiguration::withConnectionRetryTemplate()`) instead of exiting.

**How to adapt:** nothing.

### A Tempest connection recovers after the database restarts

**Before:** a `TempestConnectionReference::create($configTag)` handed Ecotone the PDO object the Tempest connection held
when Ecotone first used it, and `TempestConnectionReference::defaultConnection()` kept using the Tempest connection's
PDO after it was lost. After a database restart a consumer on a DBAL channel, the dead letter or the outbox failed every
message with `no connection to the server` until the worker was restarted.

**Now:** Ecotone connects through the Tempest connection each time it connects. A failure that reports a lost
connection closes the Tempest connection and is raised as Doctrine's `ConnectionLost`, so the next connect opens a new
one for Ecotone and for the Tempest ORM alike, the failed message is redelivered, and the worker keeps handling
messages. That includes a transaction refused with `There is already an active transaction`, which is how
`pdo_pgsql` reports a connection the server has terminated. A connect the database refuses while it is still starting
is raised as Doctrine's `ConnectionException`, so the consumer backs off with its connection retry template
(`ServiceConfiguration::withConnectionRetryTemplate()`) instead of exiting.

**How to adapt:** nothing.

### A transactional message that lost its database connection is retried whole, never continued on a new connection

**Before:** when the database connection was lost while a message was handled inside Ecotone's database transaction
(a restart, an idle timeout, a failover), the next SQL statement usually failed and the message was retried. In some
flows, though — a middleware in your codebase, or a library that retries automatically and ignores the connection
failure — Doctrine DBAL reconnected and ran the following SQL statements on a new connection, as if nothing had
happened. That connection was outside the transaction: part of the message's data was stored while the rest was rolled
back, and stored again when the message was retried.

**Now:** Ecotone puts stability first and prevents this by default. Once the connection is lost inside Ecotone's
transaction, it refuses to reconnect until the message ends: the next statement fails with
`Ecotone\Api\Messaging\DatabaseTransactionLost`, and the message is rolled back and retried as a whole — by the instant
retries a transactional command bus and asynchronous endpoint have by default, or by the consumer's redelivery. A
connection that died while idle, before the message, is still reconnected when Ecotone begins its transaction.

The protection needs `Ecotone\Api\Dbal\TransactionReconnectProtectionMiddleware` on the Doctrine connection. Ecotone adds it to
every connection it builds — a `DbalConnectionFactory` from a DSN or connection parameters, a
`LaravelConnectionReference`, a `TempestConnectionReference` — and the Symfony bundle registers it on every DoctrineBundle
connection. A connection the application builds itself and hands to Ecotone (`DbalConnection::create($connection)`, a
manager registry outside Symfony) is refused before its first transaction, with a message naming the middleware to add.
`DbalConfiguration::withTransactionReconnectProtection()` decides how strict this is:

| `TransactionReconnectProtection` | Connection with the middleware | Connection without it |
|---|---|---|
| `REQUIRED` (default) | protected | refused before its first transaction |
| `WHEN_AVAILABLE` | protected | may reconnect inside the transaction, as before |
| `IGNORE` | may reconnect inside the transaction, as before | may reconnect inside the transaction, as before |

`DbalConfiguration::createForTesting()` uses `WHEN_AVAILABLE`, so a test can hand Ecotone a connection it built without
the middleware.

**How to adapt:** nothing on Laravel, Tempest, Symfony with DoctrineBundle, or a `DbalConnectionFactory` built from a DSN.
For a Doctrine connection you build yourself, add the middleware where you build it, as its last middleware:

```php
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\DriverManager;
use Ecotone\Api\Dbal\TransactionReconnectProtectionMiddleware;

$connection = DriverManager::getConnection($params, (new Configuration())->setMiddlewares([new TransactionReconnectProtectionMiddleware()]));
```

To keep Doctrine DBAL's reconnect instead, choose
`DbalConfiguration::createWithDefaults()->withTransactionReconnectProtection(TransactionReconnectProtection::WHEN_AVAILABLE)`
or `TransactionReconnectProtection::IGNORE`. With a transactional command bus whose instant retries are turned off, or
that lists its retry exceptions without `DatabaseTransactionLost::class`, a command that lost its connection now fails
with `DatabaseTransactionLost`. To let a handler reconnect and continue, run it without a database transaction:
`#[WithoutDatabaseTransaction]` on the handler, or `->withTransactionOnCommandBus(false)`,
`->withTransactionOnAsynchronousEndpoints(false)` or `->withTransactionOnConsoleCommands(false)`.

### Ecotone's transaction on a Laravel connection is Laravel's transaction

**Before:** Ecotone began its transaction on the PDO underneath the Laravel connection, so Laravel did not know about
it: `DB::transactionLevel()` stayed 0 inside a transactional handler, `DB::afterCommit()` (and `ShouldDispatchAfterCommit`
jobs, `afterCommit` listeners and model events) ran its callback at once, inside the transaction — also when the
message then rolled back — and an Eloquent query that hit a lost connection was reconnected and re-run by Laravel in
autocommit, outside Ecotone's transaction, and stored again when the message was retried.

**Now:** Ecotone begins, commits and rolls back through the Laravel connection. Inside a transactional handler
`DB::transactionLevel()` is 1, after commit callbacks run once Ecotone's transaction has committed and are dropped when
it rolls back, and Laravel does not retry a query in place: the lost connection fails the message, which is retried
whole. A callback that throws propagates its exception after the commit, as it does in `DB::transaction()`. A command
sent inside the application's own `DB::transaction()` joins it as a savepoint, and commits or rolls back with it.

**How to adapt:** nothing for most applications. A callback registered with `DB::afterCommit()` inside a handler that
relied on running immediately runs after the commit now: call it directly instead.

### Messages handled at once in one process keep their own headers, transaction and connection

**Before:** Ecotone kept the state of the message being handled (propagated headers, the open transaction, collected
messages, the active tenant, open spans, the database connection) once per process. A process that handles one
message at a time (php-fpm, a CLI consumer, Laravel Octane, a Swoole worker with `enable_coroutine` off) was
unaffected. With Swoole or OpenSwoole coroutines, or with fibers, messages handled at once shared it: an event
handler received another request's headers, and a request that answered successfully lost its rows when another
request sharing its transaction rolled back.

**Now:** every coroutine and every fiber is an execution with its own state. A database connection registered from a
DSN (`new DbalConnectionFactory($dsn)`) is a pool: every concurrent execution takes its own connection and returns it
when it ends, and one process opens at most `connection_pool_size` connections, 10 by default
(`new DbalConnectionFactory(['dsn' => $dsn, 'connection_pool_size' => 20])`). A coroutine waits up to five seconds
for a returned connection and then fails with `ConnectionPoolExhausted`; a fiber cannot wait and fails at once.
The wait is `connection_pool_wait_seconds` of the same array, 5 by default and 0 to fail at once
(`withConnectionPoolWaitSeconds()` on a `SymfonyConnectionReference`).
A consumer running on a coroutine is one execution for as long as it consumes, so it keeps its connection: the pool
has to be at least as large as the number of coroutines consuming in the process, plus the requests it handles at
once. A process handling one message at a time uses one connection, as before.

A consumer handles several messages at once with `ecotone:run <channel> --coroutines=8`, or with
`PollingMetadata::create('<channel>')->withCoroutines(8)` registered for it (the command option replaces the
configured number). More than one coroutine is part of Ecotone Enterprise: without a licence key
`PollingMetadata::withCoroutines(8)` is refused with a `LicensingException` when the application boots, and
`--coroutines=8` or `ExecutionPollingMetadata::withCoroutines(8)` when the consumer starts. Up to 2.0.0-beta.15 it
needed no licence: provide a licence key (https://ecotone.tech/pricing), or leave the option out and start more
processes of the consumer. Handling HTTP requests on Swoole or OpenSwoole coroutines, with a connection and a state
for each request, needs no licence.
A consumer on coroutines needs the `openswoole` or `swoole` extension and refuses to start without one; the runtime
hooks are enabled for the consumer when the application has not set any (OpenSwoole switches them off again when
the consumer ends, Swoole leaves them on, as each does after its own `run()`). The limits (`--handledMessageLimit`,
`--executionTimeLimit`, `--memoryLimit`) are those of every coroutine, so `--handledMessageLimit=100 --coroutines=8`
handles up to 800 messages. A failed message goes to the error channel as usual; when one coroutine's consumer stops
with an exception, the others stop and the consumer throws it. A `#[Scheduled]` endpoint is refused on coroutines,
and so is a consumer of a RabbitMQ stream, where a message finished out of turn would commit its position past one
still being handled, and a dynamic channel reading a Kafka topic, which takes turns between its channels so a
coroutine waiting for partitions of one topic stops reading the others; all are refused when the application boots
if the coroutines come from `PollingMetadata`.

The consumer of a Kafka channel and a `#[KafkaConsumer]` run on coroutines: every coroutine joins the consumer group
as a member of its own, so Kafka gives each coroutine its own partitions, and a partition's messages are still
handled one after another, in order, and committed by the one coroutine holding it. More coroutines than the topic's
partitions (across all processes of the consumer) leave the extra ones idle. A coroutine leaves the group when its
consumer stops, and the messages it handled are committed then.

**Before (2.0.0-beta.14, and a consumer run without coroutines):** the consumer waited for the broker to confirm
the commit of a handled message before it took the next one. On coroutines that wait stopped every coroutine of the
process for one round trip to the broker per message, so 64 coroutines handled about half of what 64 processes do.

**Now:** a consumer run on more than one coroutine sends the commit and takes its next message without waiting for
the broker's answer. A commit the broker refuses is logged as an error and sent again with the next commit. The
commits made when partitions are taken in a rebalance, when the consumer stops and before a message is released
still wait for the broker, so a consumer that stops normally handles no message twice. A process that is killed
(SIGKILL, out of memory) can have the messages it handled since the last confirmed commit delivered again: with a
handler taking 50 ms that is about one message per coroutine, with a handler that does no work it can be many. A
consumer without coroutines still waits for every commit, as does one on an rdkafka extension that cannot report the commit error of a partition (`TopicPartition::getErr()`).

**How to adapt:** nothing for a handler that is safe to run twice for the same message, which at-least-once delivery
already asks for. Where one more delivery after a crash is not acceptable, deduplicate in the handler, or run the
consumer without `--coroutines` in more processes.

Each coroutine keeps its own connections and
prefetched messages: when `queued.max.messages.kbytes` is not set, a consumer run on coroutines splits librdkafka's
default of 64 MB between them (at least 1 MB each); set it with `KafkaConsumerConfiguration::setConfiguration()` to
choose another size. `partition.assignment.strategy` set to `cooperative-sticky` hands over only the
partitions that move when a coroutine joins or leaves, instead of stopping every member; all members of a group need
the same strategy, so switch it with every process of the consumer stopped. A pool smaller than the coroutines of a consumer leaves the extra coroutines failing with
`ConnectionPoolExhausted` after the configured `connection_pool_wait_seconds` (five seconds by default), so set
`connection_pool_size` to at least the coroutines.

Every concurrent execution also has its own RabbitMQ connection, kept open when the execution ends and handed to the
next one. Their number is not limited: a process holds as many as it has had executions running at once, so keep the
coroutines per worker (`max_coroutine`) times the workers below what the broker accepts.

Every concurrent execution has its own Redis connection and its own SQS client as well, when the connection factory
is built from its settings (`new RedisConnectionFactory('redis://...')`, `new SqsConnectionFactory('sqs:?...')`). The
Redis connection is closed when the execution ends, and the SQS client is released with it. A factory given a client object (`new RedisConnectionFactory($redis)`,
`new SqsConnectionFactory($awsSqsClient)`) has one connection for the process and is refused with a
`ConfigurationException` inside a Swoole or OpenSwoole coroutine: pass the settings instead. SQS is also refused inside
an OpenSwoole coroutine while OpenSwoole's curl hook is enabled, because that hook rejects options the AWS SDK sets;
on Swoole built with `--enable-swoole-curl` coroutines wait on SQS requests.

A consumer of a Laravel queue channel or a Symfony Messenger channel is refused on coroutines, where the framework
keeps one connection for the process, and so is the consumer of the batch reports of an asynchronous projection
rebuild or backfill, which lose the run's optimistic write when handled at once: name a `batchCompletionChannelName`
of their own and run only `asyncChannelName` on coroutines. A coroutine message channel named as
`batchCompletionChannelName` (or as `asyncChannelName` without one) handles one message at a time when
`withCoroutines()` is left out, and the application refuses to boot when it states more than one. In a
Laravel or Tempest application with a `MultiTenantConfiguration`, a tenant activated while another message handled at
once has its tenant active is refused: the framework's default connection is one for the process.

With the `amqp` extension and a `heartbeat` configured, a connection that published nothing for two heartbeat
periods is opened again before the next publish made outside of a RabbitMQ transaction. The extension sends heartbeats only while it waits for the broker,
so the broker has closed such a connection by then, and a message published on it without publisher confirmations
could be lost without an error. Nothing changes without a heartbeat or with `php-amqplib`.

What a coroutine can wait on decides whether it helps:

- MySQL and MariaDB (`pdo_mysql`) and `php-amqplib` (`AmqpLibConnectionFactory`) are waited on: while one coroutine
  waits for the database or the broker, the others run.
- A PostgreSQL connection Ecotone opens itself (from a DSN, or as a copy) is refused with a `ConfigurationException`
  inside an OpenSwoole coroutine, and inside a Swoole coroutine unless Swoole 5.1 or newer is built with
  `--enable-swoole-pgsql` and `SWOOLE_HOOK_PDO_PGSQL` is among the enabled hooks; there coroutines wait on PostgreSQL
  as they do on MySQL. A PostgreSQL connection of a Doctrine `ManagerRegistry`, Laravel or Tempest is not
  checked and stops the process the same way. Such a runtime cannot wait on a
  PostgreSQL query, so a coroutine waiting for a row locked by another coroutine of the same process would stop that
  one too, and neither would finish.
- The `amqp` extension (`AmqpExtConnectionFactory`) and SQLite work, but each call stops every coroutine of the
  process until it returns. With SQLite a second writer waits inside the call for the first, which cannot go on
  meanwhile, and fails with `database is locked` when SQLite's busy timeout runs out. That holds for fibers as well,
  which shared one connection in 1.x and each have their own now: let one coroutine or fiber write at a time.
  On Swoole built with `--enable-swoole-sqlite` (`SWOOLE_HOOK_PDO_SQLITE`, part of `SWOOLE_HOOK_ALL`) a coroutine
  waits on SQLite like on MySQL: SQLite still lets one connection write at a time, so the writers take turns.
  `sqlite:///:memory:` is a separate empty database per connection.

OpenTelemetry keeps the span that is current per fiber, not per Swoole or OpenSwoole coroutine. Ecotone's own record
of open spans is per coroutine, but spans exported from coroutines running at once carry the wrong parent unless
the process installs a context storage that follows coroutines: `composer require open-telemetry/context-swoole` and,
once when the worker or the consumer starts,
`Context::setStorage(new SwooleContextStorage(new ContextStorage()))`. With it, messages handled at once on request
coroutines, on consumer coroutines and in coroutines a handler starts are each traced under their own trace.

A Symfony DBAL connection registered without a `ManagerRegistry` (`SymfonyConnectionReference::defaultConnection()`
or `createForConnection()`) stays the connection of the process, and every concurrent execution works on a copy
Ecotone opens from its parameters and configuration, at most 10 per process
(`->withConnectionPoolSize(20)` changes it). Code that holds Symfony's `Connection` service is not on that copy.

Any other connection the application or its framework built (a Doctrine `ManagerRegistry`, a Laravel or Tempest
connection) is still one connection for the process, and so is an existing `Doctrine\DBAL\Connection` unless it is
handed over with `Ecotone\Api\Dbal\DbalConnection::createWithCopiesForConcurrentExecutions($connection)`, which gives
every concurrent execution a copy as the Symfony reference does. When a second execution begins a transaction on such
a single connection while another execution holds one, Ecotone refuses with a `ConfigurationException` naming the ways
out, where it used to let the two share the transaction. That includes a fiber or coroutine a handler starts, which
in 1.x joined the handler's transaction when it sent a command.

A fiber or coroutine started inside a handler is an execution of its own. On a pooled connection it takes its own
connection, so it does not see what the handler has not committed, and what it stores stays when the handler rolls
back. A Swoole or OpenSwoole coroutine starts with a copy of the headers of the message being handled, so messages it
sends carry the tenant, the correlation id and the other propagated headers; it gets that copy while the coroutine
that started it is still running and still handling that message. A fiber does not: PHP does not tell which fiber
started another, so a fiber starts without propagated headers and, with multi-tenancy, without a tenant.

**How to adapt:** nothing when the process handles one message at a time. An OpenSwoole or Swoole HTTP server runs
every request in a coroutine unless `enable_coroutine` is false, also when the requests never overlap: with a
PostgreSQL DSN set `enable_coroutine` to false there, or move to MySQL or MariaDB. To handle several at once, register the
connection from a DSN (MySQL or MariaDB; PostgreSQL only on Swoole built with `--enable-swoole-pgsql`), read RabbitMQ with `AmqpLibConnectionFactory`, keep workers
times `connection_pool_size` below what the database accepts, and take the
connection in your own code with `#[CurrentConnection] Connection $connection` on the handler, not from a property.
Do the work that must share the handler's transaction in the handler itself, not in a fiber or coroutine it starts,
and pass a fiber the headers it needs explicitly (`metadata:` on the bus call).

On a Swoole or OpenSwoole server with `enable_coroutine` on, or a consumer run on coroutines, also:

- **A Redis or SQS client object passed to the connection factory**: pass the connection settings instead
  (`new RedisConnectionFactory('redis://host:6379')`, `new SqsConnectionFactory('sqs:?key=...&secret=...&region=...')`),
  or set `enable_coroutine` to false and run the consumers without `--coroutines`.
- **SQS on OpenSwoole**: run on Swoole, or switch OpenSwoole's curl hook off before the coroutines start
  (`OpenSwoole\Runtime::enableCoroutine(OpenSwoole\Runtime::HOOK_ALL & ~(OpenSwoole\Runtime::HOOK_CURL | OpenSwoole\Runtime::HOOK_NATIVE_CURL))`,
  or the same value as `hook_flags` of the server); every SQS request then stops the other coroutines while it waits.
- **A Laravel queue or Symfony Messenger channel**: run its consumer without `--coroutines` and start more processes,
  or move the handlers to a channel Ecotone connects to itself (DBAL from a DSN, RabbitMQ, Redis, SQS) and run that
  consumer on coroutines.
- **A Doctrine `ManagerRegistry` connection** (`SymfonyConnectionReference::defaultManagerRegistry()`,
  `ManagerRegistryProvider::create()`): it is one connection for the process, and its use by a second coroutine or
  fiber while another still runs is refused, also with database transactions switched off. Register the DBAL
  connection with `SymfonyConnectionReference::defaultConnection()`, keep Doctrine ORM on a connection per execution
  with `ManagerRegistryProvider::fromDsnAndConfig()`, or handle one message at a time. A fiber that has finished no
  longer counts as using the connection.
- **The consumer forwarding an outbox** (`OutboxForwardingMessageChannel`): run it without `--coroutines`, raise
  `withMaxForwardingBatchSize()` to move more in a run, and run the consumer of the target channel on coroutines.
- **A Laravel or Tempest application with a `MultiTenantConfiguration`**: set `enable_coroutine` to false and run the
  consumers without `--coroutines`; tenants on `DbalConnectionFactory` DSNs are handled at once.
- **An asynchronous projection rebuild or backfill**: name a `batchCompletionChannelName` of its own, run that
  consumer without `--coroutines` and only the `asyncChannelName` consumer with it. On coroutine message channels leave
  `withCoroutines()` out for the channel of the batch reports.

### A handler takes the database connection with `#[CurrentConnection]`

**Before:** a handler or console command could take a `Doctrine\DBAL\Connection` as a service
(`#[Reference] Connection $connection`, or `Connection $connection` resolved by its type). That is one fixed
connection, which was the connection of the message only as long as the process had a single one.

**Now:** a `Doctrine\DBAL\Connection` parameter of a handler or a console command without `#[CurrentConnection]` is
refused at bootstrap with a `ConfigurationException`. `#[CurrentConnection] Connection $connection`
(`Ecotone\Api\Dbal\Attribute\CurrentConnection`) injects the connection the message is handled on, the one its
transaction runs on, also when every coroutine or fiber has its own.

**How to adapt:** put `#[CurrentConnection]` on the parameter, in place of `#[Reference]` when it had one. In an
application with a `MultiTenantConfiguration`, `#[CurrentConnection]` without a name is the active tenant's
connection (§2b): a connection shared by all tenants is registered as a connection of its own and taken by its
reference name, `#[CurrentConnection('shared')]`. A connection registered under another name is `#[CurrentConnection('name')]`, where the name is the reference name of
its registration: the argument of `DbalConnectionReference`, the `$referenceName` passed to
`SymfonyConnectionReference::createForConnection()` or `LaravelConnectionReference::create()`, or the service id of
a `DbalConnectionFactory`. A connection Ecotone does not manage, such as a reporting database, is taken through the
constructor of the handler's class, which is not checked; so is any service holding a connection, and inside
coroutines or fibers pass such a service the handler's connection instead.

### `ecotone/dbal`, `ecotone/laravel` and `ecotone/tempest` require `doctrine/dbal` 4.2.3 or later

**Before:** they accepted any `doctrine/dbal` 4.x. Before 4.2.3, Doctrine raised a PostgreSQL connection the server
terminated (`terminating connection due to administrator command`, a database restart) as a plain `DriverException`
instead of `ConnectionLost`, so a consumer never reconnected and a send that lost its transaction's connection was
not recognised as such.

**Now:** `doctrine/dbal` `^4.2.3` is required, and the recovery after a database restart works on every version
Composer installs.

**How to adapt:** run `composer update doctrine/dbal` if your lock file holds a version below 4.2.3.

### `#[Partitioned]` with `#[ProjectionDeployment(manualKickOff: true)]` is refused at bootstrap

**Before:** a partitioned projection ignored `manualKickOff: true` without a word — each partition initialized and
projected on its first event, exactly as with no `#[ProjectionDeployment]` at all.

**Now:** bootstrap fails with `ConfigurationException`: `Projection 'order_list' combines #[Partitioned] with
#[ProjectionDeployment(manualKickOff: true)], but a partitioned projection initializes each partition on that
partition's first event, so it cannot wait to be kicked off and manualKickOff would be ignored. …`

**How to adapt:** remove `manualKickOff: true` (the projection behaves as it already did), or remove `#[Partitioned]`
to keep a global projection that waits for `ecotone:projection:init <name>`.

### Aggregate snapshots are invalidated when the aggregate folds other events

**Before:** A stored aggregate snapshot was loaded whenever one existed for the instance. Adding or removing an
`#[Apply]` left every stored snapshot loadable, so the aggregate came back folded by the old rules
and silently stayed that way until enough new events accumulated to overwrite it.

**Now:** Every snapshot is written beside a marker recording the fold it was taken with — the aggregate class and
its sorted `#[Apply]` event types — in a sibling collection `aggregate_snapshot_fold_shapes_<Class>`
of the same document store. On load, a marker that is missing or names another fold makes the snapshot stale: it is
logged as a warning and ignored, the aggregate is replayed from its events, and the next snapshot taken (when the
aggregate reaches its threshold) is written with its marker. Every snapshot Ecotone ignores is logged as a warning, no
longer as an error: the aggregate is loaded correctly from its events.

**What to expect on upgrade:** snapshots written by 1.x carry no marker, so each snapshotted aggregate instance is
replayed in full on each load until it reaches its next snapshot threshold. The snapshot
documents themselves are unchanged and need no migration. Applications that do not use
`withSnapshotsFor(...)` are unaffected.

### Expression failures name their place

**Before:** an expression that failed at runtime threw whatever the cause threw. A typo was a Symfony
`SyntaxError`, a misspelled service an `\InvalidArgumentException` from the container, a mapper that blew up its own
exception, and a `#[Fetch]` whose result did not fit the model a `ConfigurationException` reading
`#[Fetch] expression for DecisionModel App\CouponRedemptions did not resolve tag 'coupon'.` None of them said which
attribute, which parameter or which method the expression was written on, and none of them quoted the expression.

**Now:** every expression Ecotone evaluates has one failure boundary, and every failure that crosses it is an
`Ecotone\Messaging\Handler\ExpressionEvaluationException` — a **runtime** `MessagingException`, so a retry policy
and a `catch` can tell it apart from a boot problem. Its message follows one template:

```
<attribute> on <target> in <Class::method> failed. Expression: <expression>. <cause>
```

```
#[Fetch] on $coupon in App\OrderService::place failed. Expression: headers['couponCode']. DecisionModel App\CouponRedemptions did not resolve tag 'coupon'. The expression returned null. A single-tag model needs a scalar or Stringable value; declare the parameter nullable to let it contribute nothing.
```

```
#[Payload] on $total in App\OrderService::place failed. Expression: reference('pricing').total(payload). Reference pricing was not found in definitions
```

The original exception is kept as `$previous`, so nothing is lost. An expression whose own inner expression already
failed is not wrapped twice. A closure expression reports `Expression: closure`. A class- or method-level attribute
such as `#[AddHeader]` or `#[Deduplicated]` has no target, so it reads `#[AddHeader] in App\OrderService::place failed.`
The enricher and the expression transformer name the edited path and the input channel instead of a method —
`Enricher on payload path 'token' failed.`, `Transformer in endpoint 'orders.normalise' failed.`

This covers `#[Fetch]` (decision model tag values, aggregate-backed model identifiers and fetched aggregates),
`#[Payload(expression:)]` on handlers and gateways, `#[Header(expression:)]`, `#[Reference(expression:)]`,
`#[AddHeader]` and the attributes extending it (`#[Delayed]`, `#[Priority]`, `#[TimeToLive]`, `#[ContentType]`),
`#[Deduplicated]`, `#[DbalParameter]`, the expression transformer and the enricher's request payload and property
editors — string expressions and PHP 8.5 closures alike.

**Runtime or bootstrap.** `ExpressionEvaluationException` is thrown per message, for things only a message can
reveal: a syntax error in an expression that was never evaluated before, a service the container does not have, an
absent header, a mapper that throws, a result that does not fit the model. `ConfigurationException` stays what it
always was — a problem found while building the container, including a tag that cannot be resolved by convention
and every `#[DecisionModel]` / `#[DecisionBoundary]` guard.

**How to adapt:** nothing, unless you catch these by class. Three catches move:

| Was | Is now |
|---|---|
| `ConfigurationException` from a `#[Fetch]` tag value or identifier that did not resolve or normalise | `ExpressionEvaluationException` |
| `AggregateNotFoundException` from a `#[Fetch]`-ed aggregate whose expression resolved no identifier | `ExpressionEvaluationException` (a genuine not-found still throws `AggregateNotFoundException`) |
| `InvalidArgumentException` from a required header missing for an expression-backed `#[Header]` | `ExpressionEvaluationException` |

A handler *parameter* still surfaces through `MethodInvocationException` ("Cannot resolve parameter 'x' while
calling ..."), as every parameter converter always has; the expression failure is its `$previous` and its message is
quoted under `Reason:`.

**A `bool` is no longer a tag value.** `#[Fetch('true')]` silently produced the tag value `"1"` and `#[Fetch('false')]`
produced a confusing "value cannot be empty"; both are now rejected with
`Tag 'account' value must be a string, int, float or Stringable, got bool. Did you mean to compare instead of return?`
This applies to `#[EventTag]` values as well, for the same reason: a boolean tag value is always a mistake, usually a
comparison written where a value was meant.


### An expression result is converted to the handler parameter's type

**Before:** the result of a `#[Reference(expression:)]`, `#[Header(expression:)]` or `#[Payload(expression:)]` was
handed to the handler as the expression returned it. Only a plain `#[Header]` converted its value. A string returned
for an enum parameter, or an array returned for a value object, ended in PHP's `TypeError` at the handler call.

**Now:** a result the declared parameter type does not accept is converted to it, the same way a plain `#[Header]`
value is: scalars to enums out of the box, anything else through a registered `#[Converter]`. This holds for string
expressions and PHP 8.5 closures alike, on every handler and interceptor parameter.

```php
#[CommandHandler('invoice.issue')]
public function issue(
    #[Reference(QueryBus::class, "service.sendWithRouting('tenant.invoicing')")] TenantInvoicing $invoicing,
): void {
}

#[Converter]
public function toTenantInvoicing(array $invoicing): TenantInvoicing
{
    return new TenantInvoicing($invoicing['tenantId'], $invoicing['currency']);
}
```

A result nothing can convert is refused with an `ExpressionEvaluationException` that names the way out, in place of
the `TypeError`:

```
#[Reference] on $invoicing in App\InvoiceService::issue failed. Expression: service.invoicingData(). The expression returned an array with keys 'tenantId', 'currency', which cannot be passed as App\TenantInvoicing. Register a #[Converter] from array<string,string> to App\TenantInvoicing, return App\TenantInvoicing from the expression, or change the parameter type.
```

A converter that throws is reported the same way, as `Converting the expression result from string to
App\NotificationChannel failed: ...`. A `null` result for a parameter that does not allow null is refused too.

**What stays as it was:** a result the parameter type already accepts, a scalar result for a scalar parameter
(PHP still coerces `int` to `float`), an array or iterable result for an `array` / `iterable` parameter that nothing
converts, and a `Generator`, which is never inspected.

**How to adapt:** nothing in most applications. Two cases can change a handler that worked:

- **A narrower docblock on an `array` or `iterable` parameter.** `@param Invoicing[] $invoicings` on an expression-backed
  parameter that receives raw arrays now converts them when a converter for that collection is registered (the JMS
  converter module handles every collection). Correct the docblock to what the handler expects, or put
  `#[IgnoreDocblockTypeHint]` on the method.
- **A `catch (TypeError)` around a handler call** for a mismatched expression result. It is now an
  `ExpressionEvaluationException`, the `$previous` of the `MethodInvocationException`.

### `DocumentStore` writes name the version they replace, and document-store aggregates are version-checked

**Before:** `DocumentStore::updateDocument()` and `DocumentStore::upsertDocument()` took the collection, the id and
the document, and replaced whatever was stored. Two writers that read the same document both succeeded, and the one
that wrote last silently discarded the other's change. The document-store aggregate repository and the in-memory
repository `EcotoneLite::bootstrapFlowTesting()` uses behaved the same way: a command carrying a stale
`#[TargetVersion]`, or two handlers saving one aggregate at once, overwrote each other.

**Now:** every document has a version. `addDocument()` stores it at version 1, and each write moves it by one.
`updateDocument()` and `upsertDocument()` take a **required** fourth parameter, `int $expectedVersion` — the version
the caller read — and refuse the write with `Ecotone\Api\Messaging\ConcurrencyException` when the document has
moved since. `0` means "must not be stored yet". `DocumentStore::getDocumentVersion()` returns the current version,
`0` for a document that is not stored. A write that should replace whatever is stored says so explicitly:

```php
use Ecotone\Api\Gateway\DocumentStore;

$version = $documentStore->getDocumentVersion('baskets', $userId);
$basket = $documentStore->getDocument('baskets', $userId);
$documentStore->updateDocument('baskets', $userId, $basket->withProduct($productId), $version);

$documentStore->upsertDocument('wallet_balances', $walletId, $balance, DocumentStore::LAST_WRITE_WINS);
```

The parameter is required rather than optional so that no call can skip the check without saying so:
an application that calls these methods fails loudly at the call site after upgrading, instead of keeping 1.x
semantics silently. `addDocument()` is unchanged — adding already means the document must not exist.

**State-based aggregates:** an aggregate or saga saved through the document-store repository
(`DbalConfiguration::withDocumentStore(enableDocumentStoreStateStoredRepository: true)`), or through the in-memory
repository of a flow test, is now checked against the version it was loaded at:

- **With `#[Version]` on the aggregate**, a save from a stale load — another handler saved it in between, or the
  command's `#[TargetVersion]` names an older version — is refused with a `ConcurrencyException` naming the aggregate,
  the version it was loaded at and the version it is at now.
- **Without `#[Version]`, a document-store aggregate is last-write-wins**, exactly as in 1.x: there is no version to
  compare, so two concurrent saves still overwrite each other. Add `#[Version]` to the aggregate to turn the check on:

  ```php
  use Ecotone\Api\Attribute\Aggregate;
  use Ecotone\Api\Attribute\Version;

  #[Aggregate]
  final class Basket
  {
      #[Version]
      private int $version = 0;
  }
  ```

- **Creating an aggregate under an id that is already stored is refused**, with or without `#[Version]`. In 1.x the
  document-store and in-memory repositories silently replaced the stored aggregate. A flow test that creates the same
  aggregate twice now fails with a `ConcurrencyException`.
- **A Tempest-model aggregate or saga with `#[Version]` is refused at bootstrap.** **Before:** Tempest persisted the
  version, but its database API does not report whether a guarded update matched a row
  (`UpdateQueryBuilder::execute()` returns `?PrimaryKey`, `Database::execute()` returns `void`), so a conflict could
  not be observed and a stale save silently overwrote a newer one while the class promised a check. **Now:** a
  state-based aggregate or saga that uses `Tempest\Database\IsDatabaseModel` and declares `#[Version]` is a
  `ConfigurationException` when Ecotone boots, naming the class, the version property, why the check cannot work and
  the three ways out. **How to adapt:** remove `#[Version]` and accept last write wins, which is what such a model got
  until now; or stop making the class a Tempest model and store it through the DBAL document-store repository
  (`DbalConfiguration::withDocumentStore(enableDocumentStoreStateStoredRepository: true)`), where `#[Version]` is
  checked; or make it an `#[EventSourcingAggregate]`. A Tempest model without `#[Version]` is unchanged.
- **An Eloquent aggregate with `#[Version]` is version-checked.** **Before:** `#[Version]` on an Eloquent model was
  accepted and had no effect: Ecotone wrote the declared PHP property, which Eloquent never saves, read it back as `0`
  on every load, and concurrent saves overwrote each other — so applications registered a `#[Repository]` of their own
  running `UPDATE … WHERE id = ? AND version = ?`. **Now:** Ecotone's Eloquent repository keeps the `#[Version]`
  property in a column of the same name: `findBy()` sets the property from the column, the first save inserts the row
  at version 1, and every later save — through the command bus or through a `#[Repository]` interface — moves the
  column from the version it loaded to the next one with `UPDATE … WHERE <key> = ? AND <version column> = ?`, then
  lets Eloquent's own `save()` write the changed attributes. Both run in one transaction on the model's connection (a
  savepoint inside yours), so a failed save leaves the version where it was. A save whose loaded version is no longer
  stored, and a create under an id that is already stored, throw
  `Ecotone\Api\Messaging\ConcurrencyException::forStaleAggregate()`, as every other backend does; a create that
  collides on another unique column raises Laravel's `UniqueConstraintViolationException` unchanged. A save that a
  `saving`, `creating` or `updating` listener cancels by returning `false` is refused with
  `Ecotone\Api\Laravel\EloquentSaveCancelled` instead of being reported as handled. With
  `#[Version(autoIncrease: false)]` the application moves the version itself: the guarded update compares the version
  the model was loaded with and stores the one the handler set, and a save that does not increase it is refused with
  `Ecotone\Api\Laravel\EloquentVersionNotIncreased`. **How to adapt:** add an integer
  column named after the `#[Version]` property — `$table->integer('version')` on a new table,
  `$table->integer('version')->default(0)` on a table that already has rows, which then start at version 0. Keep it
  non-null: a `NULL` version matches no guarded update, so that row would refuse every save. A repository of your own
  written only to get the check can be removed. An Eloquent model without `#[Version]` is unchanged: last write wins,
  and a duplicate id raises Laravel's own `UniqueConstraintViolationException`.

A conflict is a technical failure, not a business answer. Retry it by reloading: the command bus and asynchronous
endpoints retry by default when `DbalConfiguration` runs them in a database transaction ([§9](#9-changed-defaults));
without one, send the command again or configure
`InstantRetryConfiguration::createWithDefaults()->withCommandBusRetry(true, 3, [ConcurrencyException::class])`. A command
sent inside a transaction that is already open is not retried by Ecotone: retry the work that opened the transaction. A save made earlier in the same transaction — a command sent from inside the
handler whose own handler saves the same aggregate — fails on every retry; decide both in one handler instead.

**The document store table gains a `version` column.** A table created by Ecotone 1.x is refused on the first write
(and on `getDocumentVersion()`) with a `ConfigurationException` naming the statement to run:

```sql
ALTER TABLE ecotone_document_store ADD COLUMN version INTEGER NOT NULL DEFAULT 1;
```

It is safe to run on a populated table, on PostgreSQL, MySQL, MariaDB and SQLite alike: the default puts every stored
document at version 1, which is what `getDocumentVersion()` then reports and what the next write expects. Reads —
`getDocument()`, `findDocument()`, `getAllDocuments()`, `countDocuments()` — work on the 1.x table before the column is
added. Tables created by 2.0 already have it.

**Unchanged, and stated here because the conformance suite measured it: on MySQL and MariaDB a document id compares
under the database's collation.** Ecotone creates the table without a collation of its own, so `collection` and
`document_id` inherit the database default — `utf8mb4_0900_ai_ci` on MySQL 8.0, `utf8mb4_uca1400_ai_ci` on MariaDB
11.4 — which ignores case and accents. Ids such as `order-a` and `ORDER-A`, or `cafe` and `café`, are then one
document: adding the second is refused with a `DocumentException`, and `findDocument('orders', 'ORDER-A')` returns
`order-a`. MariaDB also ignores trailing spaces. PostgreSQL, SQLite and the in-memory document store keep them apart.
If your ids must stay distinct, convert both columns to a binary collation yourself:

```sql
ALTER TABLE ecotone_document_store
    MODIFY collection VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
    MODIFY document_id VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL;
```

Neither engine can change a key column's collation in place, so the statement copies the table, and writes to it wait
until it finishes. Afterwards a lookup has to use the id exactly as it was stored. Ecotone does not run it for you.

**The DBAL event store checks `AppendCondition::forAggregate()`.** It used to rely only on its unique index on
aggregate type, id and version, so an append under a stale expected version whose new event carried a version not yet
recorded went through. It now reads the aggregate's current version first, as the in-memory event store always did,
and refuses with the same `ConcurrencyException`. Event-sourced aggregates saved through Ecotone already carried
consecutive versions, so for them nothing changes; an application appending through `EventStore::appendTo()` with a
hand-built `AppendCondition::forAggregate()` may now see the refusal it was always meant to get.

**How to adapt:**

1. Run the `ALTER TABLE` above on every database holding an `ecotone_document_store` table — before deploying 2.0.
2. At every `updateDocument()` / `upsertDocument()` call, pass the version you read with `getDocumentVersion()`, or
   `DocumentStore::LAST_WRITE_WINS` where the document is a cache, a projection row or anything else with a single
   writer.
3. Add `#[Version]` to each document-store aggregate or saga that is changed concurrently.
4. Fix flow tests that create one aggregate id twice.

### An aggregate with several identifiers is stored under all of them, and an event-sourced one is refused

This concerns only classes with more than one identifier (`#[Identifier]` or `#[IdentifierMethod]`, inherited ones and those
from a trait included). A class with one identifier keeps its document id, headers and keys as they were.

**Before:** The document store and the in-memory repository of a flow test used the identifiers differently. The document
store kept an aggregate under its **last** identifier only, so `['warehouseId' => 'w1', 'productId' => 'p1']` and
`['warehouseId' => 'w2', 'productId' => 'p1']` were one document, and the second overwrote or was refused by the first.
Eloquent and Tempest also looked a model up by the last identifier only. An event-sourced aggregate with several
identifiers was accepted at bootstrap although its events are stored under one aggregate id.

**Now:**

- **An `#[EventSourcingAggregate]` or `#[EventSourcingSaga]` with several identifiers is refused at bootstrap**, whichever
  repository stores it, your own included, with a `ConfigurationException` (code 30089) naming the class and its identifiers.
- **A state-stored aggregate or saga is stored under all its identifiers.** The document id is a JSON object of every
  identifier in the order the class declares them, its own and its traits' properties first, then those of its parents, then
  `#[IdentifierMethod]` names: `{"warehouseId":"w1","productId":"p1"}`. Every value is written as a string. The order in
  which a message, `aggregate.id` or `#[Fetch]` gives them does not matter. `aggregate.id` given as an array also reaches an
  aggregate of another service or of a composable unit now, where it arrived as text and was taken for the first identifier.
- **A document id longer than 255 characters is refused** before anything is written (code 50059). With DCB enabled the
  aggregate's counter tag has the same limit and refuses first (code 40033).
- **A missing or `null` identifier among several is refused** when the aggregate is loaded or saved (code 30090). `0`, `"0"` and an
  empty text count as values among several identifiers, where saving refused them before. The in-memory repository accepted `null`
  before. It also accepted a list without names, `['w1', 'p1']`, as did the document store:
  name every identifier, `['warehouseId' => 'w1', 'productId' => 'p1']`.
- **`EventCriteria::aggregate()` takes several identifiers in any order**, also of an aggregate only another service registers. It refuses
  one left out (code 30090), a name the class does not declare (code 40037) and a class that cannot be loaded (code 40036), where the
  boundary guarded nothing before or, for the class, a `ReflectionException` was thrown. Only one of several identifiers, as a plain
  value or an array with one entry, is refused with code 30090 too, for an aggregate the application registers. For an aggregate
  class the application does not register, a single value is not checked against several identifiers, so the decision is not
  guarded unless every identifier is given by its name.
  An aggregate with one identifier given an empty array (code 30011) or several values (code 30034) is refused as well.
- **An Eloquent or Tempest model with several identifiers is refused** (codes 70007 and 72004), at bootstrap when the application has
  no state-stored `#[Repository]` of its own, otherwise when a command, query or save reaches the repository of Eloquent or Tempest. A
  model your own `#[Repository]` stores works as before. Doctrine ORM entities with a composite key work as before.
- **The `_aggregate_id` header of an event recorded by such an aggregate is that JSON text**, with slashes and letters outside
  ASCII written as they are: `{"venue":"hall/Łódź","number":"7"}`. A handler in the same process received an array before. After
  a channel it received `{"venue":"hall\/\u0141\u00f3d\u017a","number":7}`, or no header when no JSON converter was registered.
  The Kafka record key of these events becomes that JSON text too.
- **`#[PartitionDeadLetter]` keys of such an aggregate are its class name, a colon and that JSON text**, for the commands it
  handles and for the events it records. The key of a command joined the values with a comma in the order they were
  given, so `('a,b', 'c')` and `('a', 'b,c')` held each other back, and one aggregate addressed in another order was not held
  behind its failed message.

**How to adapt:**

1. **Event-sourced:** keep one `#[Identifier]` made of all the values, assign it in the `#[Apply]` method of the first event,
   and keep the values as plain properties. If its state can be stored instead, make it an `#[Aggregate]` or `#[Saga]`.

   ```php
   #[EventSourcingAggregate]
   final class StockItem
   {
       #[Identifier]
       private string $stockItemId;      // "w1:p1"
       private string $warehouseId;
       private string $productId;
   }
   ```

2. **Document store:** a document stored under the last identifier is **not found any more**, and Ecotone neither reads the
   old id nor moves the document: a command to an existing aggregate fails with `AggregateNotFoundException`, and creating it stores
   a second document. Write such documents again under the new id before you rely on them: read each one from the collection
   `aggregates_<class name>` through `DocumentStore`, add it under the new id and delete the old one. Where two aggregates
   shared their last identifier, only one of them was kept.
3. **During the deployment** processes of the old version do not find the documents of the new one, nor the other way round.
   Stop the consumers and requests that change these aggregates while you deploy.
4. **Later changes:** renaming or reordering `#[Identifier]` properties of such a class changes its document id. Treat it as a
   data migration.
5. **Eloquent and Tempest:** make the primary key of the model its only identifier and leave the other values as plain
   attributes, or store the aggregate elsewhere or with your own `#[Repository]`.
6. **A handler reading `_aggregate_id`** of such an aggregate receives a string: decode it with `json_decode($aggregateId, true)`. An
   event that waited in a channel during the upgrade still carries the earlier text and is handled; its partition key stays
   the earlier one.
7. **`#[PartitionDeadLetter]`:** replay or delete the messages held for such aggregates before you deploy. A replayed command
   calculates its key again, so after the upgrade a command held under the old key is handled when you replay it, but it does not
   release the next one of that key: replay them one by one, each `replay()` takes the oldest. Until then a new command or
   event of the same aggregate is not held behind them and is handled first.

### Projection state is saved under a version check, not a row lock

**Before:** a projection run loaded its partition's position with `SELECT ... FOR UPDATE` (except on SQLite), so a
second run of the same partition waited for the first. **Now:** the run loads the position without a lock and saves it
with `UPDATE ... WHERE version = ?`. When another run of the same partition saved first, the save matches no row and
the run fails with `ConcurrencyException` ("Projection 'x' (partition: global) was loaded at version 3, but another
run of the same partition saved it first. ..."), and its transaction rolls back, so nothing it projected is kept. For a
synchronous projection the run is the command's transaction, so the command fails; for an asynchronous one, the
message. Both are retried by default where a database transaction wraps them, and an asynchronous projection always
([§9](#9-changed-defaults)), so the retry projects from the position the other run stored. A projection that sends
mail or calls another service from its handlers can do so twice when a run is retried: only what it writes inside the
transaction is rolled back.

**How to adapt:**
- The `ecotone_projection_state` table gains a `version` column. A table created by an earlier 2.0 beta is refused on
  the first projection run (as is one created by 1.x `ProjectionV2`) with a `ConfigurationException` naming the statement:
  `ALTER TABLE ecotone_projection_state ADD COLUMN version INTEGER NOT NULL DEFAULT 0;` It is safe to run on a
  populated table; every partition keeps its position.
- Without a database transaction around the command bus, a synchronous projection's conflict reaches the caller; enable
  `InstantRetryConfiguration::createWithDefaults()->withCommandBusRetry(true, 3, [ConcurrencyException::class])` or send
  the command again.
- A `#[StateStorage]` class implementing `ProjectionStateStorage`: `loadPartition()` no longer takes `bool $lock`, and
  `savePartition()` saves only when the stored `ProjectionPartitionState::$version` is the one the state was loaded at,
  storing the next one, and throws `ConcurrencyException::forStaleProjection()` otherwise.

### Framework headers that never leave the process are renamed to `ecotone_{module}_{feature}_{action}`

**Before:** the headers Ecotone adds for its own use inside one process were named in five styles —
`ecotone.modelling.called_aggregate_class`, `projection.partitionKey`, `dbal_acknowledge`, `replyChannel`,
`ecotone.dbal.business_method.sql`. **Now:** each is lower snake_case under the reserved `ecotone_` prefix. None of
these headers is written to a queue, the outbox, the dead letter table or the event store, so no stored or in-flight
message carries one, and nothing needs migrating. Code that reads them through their constant is unaffected.

| Constant | 1.x value | 2.0 value |
|---|---|---|
| `MessageHeaders::REPLY_CHANNEL` | `replyChannel` | `ecotone_messaging_reply_channel` |
| `MessageHeaders::REPLY_CONTENT_TYPE` | `replyContentType` | `ecotone_messaging_reply_content_type` |
| `MessageHeaders::CONSUMER_ACK_HEADER_LOCATION` | `consumerAcknowledgeCallbackHeader` | `ecotone_messaging_consumer_acknowledge_header` |
| `MessageHeaders::CONSUMER_POLLING_METADATA` | `consumerPollingMetadata` | `ecotone_messaging_consumer_polling_metadata` |
| `KafkaHeader::ACKNOWLEDGE_HEADER_NAME` | `kafka_acknowledge` | `ecotone_kafka_consumer_acknowledge` |
| the DBAL, Enqueue (AMQP, SQS, Redis), Laravel queue and in-memory acknowledge headers | `dbal_acknowledge`, `enqueue_acknowledge`, `ecotone.laravel.acknowledge`, `ecotone.in_memory_queue.ack`, `ecotone.in_memory_shared.ack` | `ecotone_dbal_consumer_acknowledge`, `ecotone_enqueue_consumer_acknowledge`, `ecotone_laravel_consumer_acknowledge`, `ecotone_in_memory_queue_consumer_acknowledge`, `ecotone_in_memory_shared_consumer_acknowledge` |
| the headers `#[ProjectionState]` and `#[ProjectionName]` read | `projection.state`, `projection.name` | `ecotone_projection_state`, `ecotone_projection_name` |
| the other projection execution headers | `projection.event_name`, `projection.live`, `projection.partitionKey`, `projection.canInitialize`, `projection.manual_initialization`, `projection.shouldReset` | `ecotone_projection_event_name`, `ecotone_projection_live`, `ecotone_projection_partition_key`, `ecotone_projection_can_initialize`, `ecotone_projection_manual_initialization`, `ecotone_projection_should_reset` |
| a console command's parameters, as headers | `ecotone.oneTimeCommand.{parameter}` | `ecotone_console_one_time_command_{parameter}` |
| aggregate, decision model, DBAL business method, document store, dead letter gateway and serializer plumbing | `ecotone.modelling.*`, `ecotone.modeling.test_setup.*`, `ecotone.eventSourcing.tagging.*`, `ecotone.dbal.business_method.*`, `ecotone.dbal.documentStore.*`, `ecotone.dbal.deadletter.limit` / `.offset`, `ecotone.serializer.*`, `ecotone.consoleCommand.name` | the same names as `ecotone_modelling_*`, `ecotone_modelling_test_setup_*`, `ecotone_event_sourcing_tagging_*`, `ecotone_dbal_business_method_*`, `ecotone_dbal_document_store_*`, `ecotone_dbal_deadletter_limit` / `_offset`, `ecotone_serializer_*`, `ecotone_console_command_name` |

`MessageHeaders::CHANNEL_SEND_RETRY_NUMBER` and `MessageHeaders::TEMPORARY_SPAN_CONTEXT_HEADER` are removed: nothing
set either header.

Headers that do leave the process keep their names: `id`, `timestamp`, `correlationId`, `parentId`,
`polledChannelName`, `inboundRequestChannel`, `routingSlip`, `ecotone.distributed.*`, `aggregate.id`,
`ecotone_retry_number`, and the dead letter's `exception-*` headers.

**How to adapt:** only code that wrote one of the old values as a string literal changes — a `#[Header('replyChannel')]`,
a `#[Header('projection.name')]` in place of `#[ProjectionName]`, or an expression such as
`headers['ecotone.oneTimeCommand.userId']`. Use the constant, or the 2.0 value from the table.

### Renamed parameters and methods that have no entry of their own

**Before:** each name in the left column worked in 1.x. **Now:** each is renamed with no alias, or changed as
described. A call that uses an old name fails loudly — PHP's `Unknown named parameter $…` for a named argument,
`Call to undefined method …` for a method — and none of the renames changes what the call does.

| 1.x | 2.0 |
|---|---|
| `CommandHandler::getIdentifierMapping()`, `EventHandler::getIdentifierMapping()` (read by code that inspects the attribute instance, such as a custom module) | `getAggregateIdentifierMapping()` |
| `class OrderStream extends Stream` — `#[Stream]` could be extended | `Ecotone\Api\EventSourcing\Stream` is `final`; a subclass fails to load with PHP's `Class … cannot extend final class Ecotone\Api\EventSourcing\Stream`. Write `#[Stream('orders')]` where the subclass was used |
| `Duration::minutes(seconds: 5)` — the parameter was misnamed and always meant minutes | `Duration::minutes(minutes: 5)`; positional `Duration::minutes(5)` is unchanged |
| `EventSourcedRepository::findBy($aggregateClassName, $identifiers, fromAggregateVersion: 3)` | `findBy(…, fromVersion: 3)`; an implementing class keeps working whatever it names the parameter |
| `DbalDeadLetterBuilder::createList()`, `createShow()`, `createCount()`, `createDelete()`, `createDeleteAll()`, `createReply()`, `createReplyAll()` — each `($referenceName, $connectionReferenceName)` | `createList($referenceName)` and so on, with `createReplay()` / `createReplayAll()` for the last two (§15). The connection is no longer an argument: the builder addresses the dead letter registered under `$referenceName`, which carries its own connection. PHP ignores a surplus positional argument, so a 1.x positional call still runs and its connection argument is dropped; a named `connectionReferenceName:` fails |
| `DbalDeadLetterBuilder::createStore($connectionReferenceName)` | `createStore($referenceName, $inputChannelName)`; a 1.x one-argument call fails with PHP's `Too few arguments` |
| `DistributedBus::sendMessage($targetServiceName, targetChannelName: 'ticket.create', …)` | `sendMessage($targetServiceName, routingKey: 'ticket.create', …)`, the name every other `DistributedBus` method gives its routing argument; positional calls are unchanged. `sendMessage()` is `@internal` in 2.0 (see *`DistributedBus::sendMessage()` is for Ecotone's own use* below) |

**How to adapt:** rename the call. `DbalDeadLetterBuilder`'s factories are the dead letter module's own plumbing; an
application reaches the dead letter through `DeadLetterGateway`, and through the builder only for its channel-name
constants and `getChannelName()`, which are unchanged — except `REPLAY_CHANNEL` and `REPLAY_ALL_CHANNEL`, whose values
end in `replay` and `replayAll` (§15).

### `DistributedBus::sendMessage()` is for Ecotone's own use

**Before:** `DistributedBus::sendMessage()` was listed next to `sendCommand()` and `publishEvent()` as a way for one
service to talk to another.

**Now:** it is marked `@internal`. Ecotone uses it itself (Ecotone Pulse asks a service for its snapshot and its traces
through it, see *A service answers Ecotone Pulse over the Distributed Bus*). Marking it `@internal` changes neither
its signature nor its behaviour (the rename of its routing argument is the row in *Renamed parameters and methods that
have no entry of their own* above), and an application that still calls it does so at its own risk: it may change in
any release without an upgrade note.

**How to adapt:** send a command with `sendCommand()` or `convertAndSendCommand()` to a `#[Distributed]`
`#[CommandHandler]`, and let the receiving service answer by publishing an event with `publishEvent()` or
`convertAndPublishEvent()` that a `#[Distributed]` `#[EventHandler]` of the sender subscribes to, instead of a
`replyRoutingKey`.

### A tracer provider that cannot flush no longer breaks the first bus call
### Getters that only returned a property are `public readonly` properties

**Before:** these `Api` classes exposed a value through a method whose body was only `return $this->property;`.
**Now:** the method is removed and the property it returned is `public readonly`, under the name it already had —
read `$attribute->property` instead of calling the method. Writing to it fails with PHP's
`Cannot modify readonly property`; that includes `EventHandler::$listenTo` and `TargetIdentifier::$identifierName`,
which were already public and writable. A call to a removed method fails with PHP's `Call to undefined method`.

| Class | 1.x | 2.0 |
|---|---|---|
| `Ecotone\Api\Dbal\Attribute\DbalParameter` | `getConvertToMediaType()`, `isIgnored()` | `$convertToMediaType`, `$ignored` |
| `Ecotone\Api\Dbal\Attribute\DbalQuery` | `getFetchMode()` | `$fetchMode` |
| `Ecotone\Api\Attribute\AddHeader` and its subclasses `Delayed`, `TimeToLive`, `Priority`, `ContentType` | `getHeaderValue()` | `$headerValue` |
| `Ecotone\Api\Attribute\Asynchronous` | `getAsynchronousExecution()` | `$asynchronousExecution` |
| `Ecotone\Api\Attribute\ConsoleCommand` | `getDescription()` | `$description` |
| `Ecotone\Api\Attribute\Deduplicated` | `getDeduplicationHeaderName()`, `getTrackingName()` | `$deduplicationHeaderName`, `$trackingName` |
| `Ecotone\Api\Attribute\Distributed` | `getDistributionReference()` | `$distributionReference` |
| `Ecotone\Api\Attribute\Environment` | `getNames()` | `$names` |
| `Ecotone\Api\Attribute\EventHandler` | `getListenTo()` | `$listenTo` |
| `Ecotone\Api\Attribute\EventSourcingAggregate`, `EventSourcingSaga` | `hasInternalEventRecorder()` | `$withInternalEventRecorder` |
| `Ecotone\Api\Attribute\IdentifierMethod` | `getIdentifierPropertyName()` | `$identifierPropertyName` |
| `Ecotone\Api\Attribute\InternalHandler` and its subclasses `OnConsumerStop`, `OnTenantActivation`, `OnTenantDeactivation` | `isChangingHeaders()`, `isRequiresReply()` | `$changingHeaders`, `$requiresReply` |
| `Ecotone\Api\Attribute\MessageGateway`, `BusinessMethod` | `getRequestChannel()`, `getReplyTimeoutInMilliseconds()` | `$requestChannel`, `$replyTimeoutInMilliseconds` |
| `Ecotone\Api\Attribute\PropagateHeaders` | `doPropagation()` | `$doPropagation` |
| `Ecotone\Api\Attribute\RelatedAggregate` | `getClassName()` | `$className` |
| `Ecotone\Api\Attribute\Revision` | `getRevision()` | `$revision` |
| `Ecotone\Api\Attribute\Router` | `isResolutionRequired()` | `$isResolutionRequired` |
| `Ecotone\Api\Attribute\Scheduled` | `getRequestChannelName()` | `$requestChannelName` |
| `Ecotone\Api\Attribute\TargetIdentifier` | `getIdentifierName()` | `$identifierName` |
| `Ecotone\Api\Attribute\Version` | `isAutoIncreased()` | `$autoIncrease` |
| `Ecotone\Api\EventSourcing\Event` — what `EventStore::load()` returns | `getEventName()`, `getMetadata()` | `$eventName`, `$metadata` |
| `Ecotone\Api\EventSourcing\EventCriteria` | `tags()`, `eventTypes()`, `tagSequenceLowerBound()` | `$tags`, `$eventTypes`, `$tagSequenceLowerBound` |
| `Ecotone\Api\EventSourcing\DynamicConsistencyBoundaryConfiguration` | `filterOnlyTagNames()`, `snapshottedModelClasses()`, `classesWithoutCounterTag()` | `$filterOnlyTagNames`, `$snapshottedModelClasses`, `$classesWithoutCounterTag` |
| `Ecotone\Api\Lite\Test\FlowTestSupport` | `getMessagingTestSupport()` | `$testSupportGateway` |
| `Ecotone\Api\Console\InMemoryConsoleProgressBar` | `getMaxSteps()` | `$maxSteps` |
| `Ecotone\Api\Messaging\ErrorContext` | `getFailedTimestamp()`, `getStackTrace()`, `getFile()`, `getLine()` | `$failedTimestamp`, `$stackTrace`, `$file`, `$line` |
| `Ecotone\Api\Logging\LoggingLevel` | `isFullMessageLog()` | `$logFullMessage` |
| `Ecotone\Api\ExtensionObject\MediaType` | `getSubtype()`, `getParameters()` | `$subtype`, `$parameters` |
| `Ecotone\Api\ExtensionObject\ConnectionReference` and every connection reference extending it | `getConnectionName()` | `$connectionName` |
| `Ecotone\Api\ExtensionObject\CombinedMessageChannel` | `getCombinedChannels()` | `$combinedChannels` |
| `Ecotone\Api\ExtensionObject\ErrorHandlerConfiguration` | `getDeadLetterQueueChannel()`, `getDelayedRetryTemplate()` | `$deadLetterChannel`, `$delayedRetryTemplate` |
| `Ecotone\Api\ExtensionObject\InstantRetryConfiguration` | `isEnabledForCommandBus()`, `getCommandBusRetryTimes()`, `getCommandBuExceptions()`, `isEnabledForAsynchronousEndpoints()`, `getAsynchronousRetryTimes()`, `getAsynchronousExceptions()` | `$isEnabledForCommandBus`, `$commandBusRetryTimes`, `$commandBuExceptions`, `$isEnabledForAsynchronousEndpoints`, `$asynchronousRetryTimes`, `$asynchronousExceptions` |
| `Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder` | `isAutoAcked()` | `$isAutoAcked` |
| `Ecotone\Api\Amqp\AmqpBinding` | `toEnqueueBinding()` | `$enqueueBinding` |
| `Ecotone\Api\Amqp\AmqpStreamChannelBuilder` | `getMessageGroupId()` | `$messageGroupId` |
| `Ecotone\Api\Dbal\ExtensionObject\DatabaseSetupManagerRegistry` | `getAllManagers()` | `$managersByConnectionReferenceName` |
| `Ecotone\Api\Dbal\ExtensionObject\MultiTenantConfiguration` | `getTenantHeaderName()`, `getTenantToConnectionMapping()`, `getDefaultConnectionName()` | `$tenantHeaderName`, `$tenantToConnectionMapping`, `$defaultConnectionName` |
| `Ecotone\Api\Kafka\KafkaBrokerConfiguration` | `getBootstrapServers()`, `isSetupForTesting()` | `$bootstrapServers`, `$setupForTesting` |
| `Ecotone\Api\Kafka\KafkaConsumer` | `getGroupId()`, `getCommitIntervalInMessages()` | `$groupId`, `$commitIntervalInMessages` |
| `Ecotone\Api\Kafka\KafkaPublisherConfiguration` | `getBrokerConfigurationReference()`, `getDefaultTopicName()` | `$brokerConfigurationReference`, `$defaultTopicName` |
| `Ecotone\Api\Laravel\LaravelConnectionReference` | `getLaravelConnectionName()` | `$laravelConnectionName` |
| `Ecotone\Api\EventSourcing\EventSourcingConfiguration` | `getEventStoreReferenceName()` | gone: the event store is always `Ecotone\Api\EventSourcing\EventStore` |
| `Ecotone\Api\Tempest\TempestConnectionReference` | `getConfigTag()` | `$configTag` |
| `Ecotone\Api\ExtensionObject\ChannelInitializationConfiguration` | `isAutomaticChannelInitializationEnabled()` | `$automaticChannelInitialization` |
| `Ecotone\Api\EventSourcing\MetadataMatcher` | `data()` | `$data` |
| `Ecotone\Api\Messaging\BatchMessage` | `getEntries()` | `$entries` |
| `Ecotone\Api\ExtensionObject\DistributedServiceMap` | `getCommandMapping()`, `getDistributedBusAnnotations()` | `$commandMapping`, `$distributedBusAnnotations` |
| `Ecotone\Api\DataProtection\DataProtectionConfiguration` | `keys()` | `$keys` |
| `Ecotone\Api\ExtensionObject\TestConfiguration` | `isFailingOnCommandHandlerNotFound()`, `isFailingOnQueryHandlerNotFound()` (merged into one flag, see §7), `getPollableChannelMediaTypeConversion()`, `getChannelToConvertOn()`, `getSpiedChannels()`, `isSettingUpDatabaseTablesOnBootstrap()` | `$failOnNotFoundHandler`, `$pollableChannelMediaTypeConversion`, `$channelToConvertOn`, `$spiedChannelNames`, `$databaseTablesSetUpOnBootstrap` |
| `Ecotone\Api\ExtensionObject\ExecutionPollingMetadata` | `getCron()`, `getHandledMessageLimit()`, `getMemoryLimitInMegabytes()`, `getExecutionTimeLimitInMilliseconds()`, `getStopOnError()`, `getFinishWhenNoMessages()`, `getExecutionAmountLimit()` | `$cron`, `$handledMessageLimit`, `$memoryLimitInMegabytes`, `$executionTimeLimitInMilliseconds`, `$stopOnError`, `$finishWhenNoMessages`, `$executionAmountLimit` |
| `Ecotone\Api\ExtensionObject\ServiceConfiguration` | `getServiceName()`, `getEnvironment()`, `getNamespaces()`, `getCacheDirectoryPath()`, `getLoadedCatalog()`, `failFast()`, `isFailingFast()`, `getLicenceKey()`, `getConnectionRetryTemplate()`, `getExtensionObjects()`, `getDefaultMemoryLimitInMegabytes()`, `getDefaultErrorChannel()`, `getDefaultSerializationMediaType()`, `getPollableEndpointAnnotations()` | `$serviceName`, `$environment`, `$namespaces`, `$cacheDirectoryPath`, `$loadCatalog`, `$failFast` (both methods), `$licenceKey`, `$connectionRetryTemplate`, `$extensionObjects`, `$defaultMemoryLimitInMegabytes`, `$defaultErrorChannel`, `$defaultSerializationMediaType`, `$pollableEndpointAnnotations` |
| `Ecotone\Api\ExtensionObject\PollingMetadata` | `getCron()`, `getHandledMessageLimit()`, `getMemoryLimitInMegabytes()`, `getExecutionTimeLimitInMilliseconds()`, `getExecutionAmountLimit()`, `getConnectionRetryTemplate()`, `isErrorChannelEnabled()`, `isStoppedOnError()`, `isWithSignalInterceptors()`, `getMaxMessagePerPoll()`, `getTriggerReferenceName()`, `getTaskExecutorName()`, `getFixedRateInMilliseconds()`, `getInitialDelayInMilliseconds()`, `finishWhenNoMessages()`, `getFixedRateExpression()`, `getCronExpression()`, `getPolledChannelName()` | `$cron`, `$handledMessageLimit`, `$memoryLimitInMegabytes`, `$executionTimeLimitInMilliseconds`, `$executionAmountLimit`, `$connectionRetryTemplate`, `$isErrorChannelEnabled`, `$stopOnError`, `$withSignalInterceptors`, `$maxMessagePerPoll`, `$triggerReferenceName`, `$taskExecutorName`, `$fixedRateInMilliseconds`, `$initialDelayInMilliseconds`, `$finishWhenNoMessages`, `$fixedRateExpression`, `$cronExpression`, `$polledChannelName` |
| `Ecotone\Api\Dbal\ExtensionObject\DbalConfiguration` | `isDoctrineORMRepositoriesEnabled()`, `getDoctrineORMRepositoryConnectionReference()`, `getDoctrineORMClasses()`, `isDeduplicatedEnabled()`, `minimumTimeToRemoveMessageFromDeduplication()`, `deduplicationRemovalBatchSize()`, `isDeadLetterEnabled()`, `isTransactionOnAsynchronousEndpoints()`, `isTransactionOnCommandBus()`, `isTransactionOnConsoleCommands()`, `getDefaultConnectionReferenceNames()`, `isClearObjectManagerOnAsynchronousEndpoints()`, `isClearAndFlushObjectManagerOnCommandBus()`, `isClearAndFlushObjectManagerOnProjectionBatch()`, `isFlushingDuringPersisting()`, `isEnableDbalDocumentStore()`, `getDbalDocumentStoreReference()`, `getDocumentStoreConnectionReference()`, `isEnableDocumentStoreStateStoredRepository()`, `getDocumentStoreRelatedAggregates()`, `getDisabledTransactionsOnAsynchronousEndpointNames()`, `isConsumerPositionTrackingEnabled()`, `getConsumerPositionTrackingConnectionReference()` | `$enableDoctrineORMRepositories`, `$doctrineORMRepositoryConnectionReference`, `$doctrineORMClasses`, `$deduplicatedEnabled`, `$minimumTimeToRemoveMessageInMilliseconds`, `$deduplicationRemovalBatchSize`, `$deadLetterEnabled`, `$transactionOnAsynchronousEndpoints`, `$transactionOnCommandBus`, `$transactionOnConsoleCommands`, `$defaultConnectionReferenceNames`, `$clearObjectManagerOnAsynchronousEndpoints`, `$clearAndFlushObjectManagerOnCommandBus`, `$clearAndFlushObjectManagerOnProjectionBatch`, `$flushDuringPersisting`, `$enableDbalDocumentStore`, `$dbalDocumentStoreReference`, `$documentStoreConnectionReference`, `$enableDocumentStoreStateStoredRepository`, `$documentStoreRelatedAggregates`, `$disableTransactionsOnAsynchronousEndpointNames`, `$consumerPositionTrackingEnabled`, `$consumerPositionTrackingConnectionReference` |

**How to adapt:** only code that reads these objects is affected — a custom module, an interceptor that inspects the
attribute instance, or a test. Replace each call with the property in the right column. Constructing these objects is unchanged.

### Four `ServiceConfiguration` methods return a copy instead of changing the instance

**Before:** `ServiceConfiguration` mixed two kinds of `with*()`. Nine returned a changed copy and left the instance
alone; four — `withConnectionRetryTemplate()`, `withLicenceKey()`, `withEnabledModulePackageNames()` and
`withConsumerMemoryLimit()` — changed the instance they were called on and returned it. So a call written as a
statement, `$configuration->withLicenceKey('...');`, kept its change for those four and silently lost it for the
other nine.

**Now:** all thirteen return a changed copy, and the instance they are called on is never changed — its properties
are `readonly`. A statement-form call to one of the four above still runs, but its value is silently lost: the
licence key, the enabled module packages, the consumer memory limit or the connection retry template you set never
reaches the configuration Ecotone uses.

**How to adapt:** assign the result, as the other `with*()` methods always required — chain the calls, or
`$configuration = $configuration->withConsumerMemoryLimit(512);`. Configuration returned from a `#[ServiceContext]` method
as a chained expression is unaffected. (`withLicenceKey()` and `withEnabledModulePackageNames()` have since left
`ServiceConfiguration` for the framework configuration and the `EcotoneLite` parameters, §12.)

### `ServiceConfiguration`, `DbalConfiguration` and `DataProtectionConfiguration` are `final`

**Before:** the three classes were open to extension, and a subclass could add state beside the configuration's own
or override a `with*()` method.

**Now:** all three are `final`, and their constructors are `private` behind the named factories
(`ServiceConfiguration::createWithDefaults()`, `DbalConfiguration::createWithDefaults()`,
`DbalConfiguration::createForTesting()` and `DataProtectionConfiguration::create()`). Extending one is a fatal error
at compile time. Their `with*()` methods return `new self(...)` rather than `new static(...)`, so a copy is always
the class itself.

**How to adapt:** nothing, unless you extended one. A subclass that only added configuration calls becomes a
`#[ServiceContext]` method returning the chained configuration. A subclass that added state of its own becomes a
separate extension object, registered beside the configuration rather than inside it.

### `JMSConverterConfiguration` returns a copy from every `with*()` and is `final`

**Before:** `withNamingStrategy()`, `withDefaultNullSerialization()` and `withDefaultEnumSupport()` changed the
instance they were called on and returned it, so `$configuration->withDefaultNullSerialization(false);` written as a
statement kept its change. The class was open to extension, and its settings were read through `getNamingStrategy()`,
`getDefaultNullSerialization()` and `isEnumSupportEnabled()`.

**Now:** each `with*()` returns a changed copy and leaves the instance alone — its properties are `readonly` — and the
class is `final`. A statement-form call still runs, but its value never reaches the configuration Ecotone uses. The
three getters are gone: the settings are `public readonly` properties under their own names, `namingStrategy`,
`defaultNullSerialization`, `enableEnumSupport` and `metadataCacheFreshnessCheck`.

**How to adapt:** assign the result or chain the calls,
`$configuration = $configuration->withDefaultNullSerialization(false);`. Configuration returned from a
`#[ServiceContext]` method as a chained expression is unaffected. A subclass becomes a `#[ServiceContext]` method
returning the chained configuration. Replace `getNamingStrategy()` with `->namingStrategy`,
`getDefaultNullSerialization()` with `->defaultNullSerialization` and `isEnumSupportEnabled()` with `->enableEnumSupport`.

### `DynamicMessageChannelBuilder` returns a copy from every `with*()`

**Before:** `withInternalChannels()`, `withCustomSendingStrategy()`, `withHeaderSendingStrategy()` and
`withCustomReceivingStrategy()` changed the builder they were called on and returned it, so
`$channel->withInternalChannels([...]);` written as a statement kept its change.

**Now:** each returns a changed copy and leaves the builder alone — its properties are `readonly`. A statement-form
call still runs, but its value never reaches the channel Ecotone registers. The channels and channel names the builder
receives from are `public readonly` properties, `internalMessageChannels` and `receivingChannelNames`.

**How to adapt:** assign the result or chain the calls,
`$channel = $channel->withInternalChannels([...]);`. A builder returned from a `#[ServiceContext]` method as a chained
expression is unaffected.

### JMS re-reads a changed class outside production

**Before:** the JMS metadata cache under Ecotone's cache directory (`.../ecotone/jms/metadata`) was written once and
never checked against the class it describes. When a class gained a property, deserialization kept the old shape —
the new property stayed uninitialized, and reading it failed with "Typed property ... must not be accessed before
initialization" — until the directory was deleted by hand.

**Now:** outside production the cache compares each entry with the files of its class and of every trait the class
uses, and re-reads a class whose file changed after the entry was written. The comparison is by modification time, so
a deployment that keeps the files' older timestamps (`rsync -a`, a Docker `COPY`, an archive) still needs Ecotone's
cache cleared. Production — the `prod` or `production` environment (Symfony's `kernel.environment`, Laravel's
`APP_ENV`, `EcotoneLite`'s `environment:`) — keeps trusting the cache as before, so a deployment still clears Ecotone's
cache. Any other environment name checks freshness, `staging` included. `EcotoneLite`'s `environment:` defaults to
`dev`, so a Lite deployment that never passed it now checks freshness in production too: a `filemtime` per class and
trait file each process reads metadata for, repeated by `doctrine/annotations`' cached reader when that package is
installed.

**How to adapt:** nothing. To keep the old behaviour in such a deployment, pass `environment: 'prod'` to `EcotoneLite`.
To decide it yourself in any environment, return
`JMSConverterConfiguration::createWithDefaults()->withMetadataCacheFreshnessCheck(true)` (or `false`) from a
`#[ServiceContext]` method.

### A second `JMSConverterConfiguration` is refused at bootstrap

**Before:** when two `JMSConverterConfiguration` objects were registered — two `#[ServiceContext]` methods, or two
entries in `EcotoneLite`'s `extensionObjects` — the last one found silently replaced the other.

**Now:** bootstrap fails with a `ConfigurationException` that describes both configurations.

**How to adapt:** keep one `#[ServiceContext]` method returning `JMSConverterConfiguration::createWithDefaults()` and
move every `with*()` call onto it.

### `AmqpQueue` and `AmqpExchange` name their mutators `set*()`

**Before:** both classes named nine mutators `with*()` — `withArgument()`, `withDurability()`,
`withAutoDeletion()`, `withExclusivity()`, `withDeadLetterExchangeTarget()` and
`withDeadLetterForDefaultExchange()` — although each one **changes the instance** and returns
`$this`. The name said a copy; the method mutated. Ecotone's own delay strategy relied on that:
`$queue->withArgument('x-message-ttl', $delay);` as a bare statement.

**Now:** each is `set*()`, under the same behaviour — it still mutates and still returns `$this`,
so chained calls are unchanged. `AmqpQueue::createWith('orders')->setDurability(true)` reads as
what it does.

**How to adapt:** rename the call. A call to the old name fails with PHP's `Call to undefined
method`, so nothing changes silently. This is the opposite trade from
`PollingMetadata` above, where the methods returned a copy and the `set*()` name lied in the
other direction; both now say what they do. Note these two classes were deliberately **not** made
immutable: converting them would have made a statement-form call a silent no-op, with no error
PHP can raise before 8.5's `#[\NoDiscard]`.

### `PollingMetadata`'s `set*()` methods are `with*()`

**Before:** `PollingMetadata` named its nineteen copy methods `set*()` — `setCron()`, `setHandledMessageLimit()`,
`setStopOnError()` and the rest — although each returned a changed copy and left the instance alone. A name that
reads as a mutator invites `$metadata->setStopOnError(false);` as a statement, which silently lost the change.
**Now:** each is named `with*()`, as every other copy method in the `Api` is, and the `set*()` names are gone with
no alias; calling one fails with PHP's `Call to undefined method`. What each method does is unchanged.

| 1.x | 2.0 |
|---|---|
| `setStopOnError()` | `withStopOnError()` |
| `setCron()` | `withCron()` |
| `setErrorChannelName()` | `withErrorChannelName()` |
| `setMaxMessagePerPoll()` | `withMaxMessagePerPoll()` |
| `setTriggerReferenceName()` | `withTriggerReferenceName()` |
| `setTaskExecutorName()` | `withTaskExecutorName()` |
| `setEnabledErrorChannel()` | `withEnabledErrorChannel()` |
| `setFixedRateInMilliseconds()` | `withFixedRateInMilliseconds()` |
| `setInitialDelayInMilliseconds()` | `withInitialDelayInMilliseconds()` |
| `setConnectionRetryTemplate()` | `withConnectionRetryTemplate()` |
| `setExecutionTimeLimitInMilliseconds()` | `withExecutionTimeLimitInMilliseconds()` |
| `setHandledMessageLimit()` | `withHandledMessageLimit()` |
| `setMemoryLimitInMegaBytes()` | `withMemoryLimitInMegaBytes()` |
| `setSignalInterceptors()` | `withSignalInterceptors()` |
| `setExecutionAmountLimit()` | `withExecutionAmountLimit()` |
| `setFinishWhenNoMessages()` | `withFinishWhenNoMessages()` |
| `setPolledChannelName()` | `withPolledChannelName()` |
| `setFixedRateExpression()` | `withFixedRateExpression()` |
| `setCronExpression()` | `withCronExpression()` |

**How to adapt:** rename the call. A `set*()` call written as a statement was already losing its change in 1.x; assign
the `with*()` result instead.

### Forced trace flushing refuses a tracer provider that cannot flush

**Before:** with the `tracing` package loaded, `TracerProviderInterface` bound to an API-level provider such as
OpenTelemetry's `NoopTracerProvider` let the application boot, and the first command, query or distributed bus call
died with `Call to undefined method OpenTelemetry\API\Trace\NoopTracerProvider::forceFlush()`, after its handler
had run.

**Now:** the forced flush, which `TracingConfiguration` turns on by default for bus calls and asynchronous messages,
flushes only a provider that can — an SDK one. Any other provider handles messages normally and is not flushed.

**How to adapt:** nothing. An in-memory or noop provider, which is what a test set-up binds, now works with the
forced flush left on. Bind an SDK tracer provider (`OpenTelemetry\SDK\Trace\TracerProvider`) when you want spans
actually flushed.

### Tracing is part of Core, and OpenTelemetry is one of its exporters

**Before:** every span was produced by the `ecotone/open-telemetry` package: `TracerInterceptor` around the buses and
handlers, `TracingChannelInterceptor` on every pollable channel, and `AddSpanEventLogger` turning log lines into span
events. The trace context travelled between processes as a JSON `ecotoneTracingCarrier` header, the parent of a
synchronous span came from OpenTelemetry's ambient context, and without that package there was no trace at all.

**Now:** Core produces the spans. `Ecotone\Api\Tracing` holds the model — `Span`, `SpanKind`, `SpanStatus`,
`SpanEvent` — plus the `SpanRecorder` seam and an `InMemorySpanRecorder`; `TracingConfiguration::createWithDefaults()
->withSpanRecorder($referenceName)` names the recorders that receive every ended span. The trace context travels as
the W3C `traceparent` and `tracestate` headers (`MessageHeaders::TRACEPARENT`, `MessageHeaders::TRACESTATE`), which
are framework headers: they are not copied into the next message as user metadata, are not reported as span
attributes, and a root span continues the trace a message already carries, so a command sent with a `traceparent`
header from an HTTP request becomes a child of that request's span. Span kinds, the message attributes and the
`exception` event are unchanged. Span names follow the OpenTelemetry messaging convention, `{operation} {target}`,
short and in lower case, with the detail in attributes: a bus call is `send command`, `send event`, `send query` or
`send distributed`; a channel send is `send <channel>` and its consumption `receive <channel>`; a handler is
`process <Class::method>` with the short class name, the fully qualified one in `code.function.name`; a projection
run is `process <projection>`. Three spans are added. Every route the event bus resolves is a PRODUCER span,
`route <endpointId>` or `route <projection>`, between the `send event` span and the handler it leads to, synchronous
or asynchronous, so a trace shows which handlers an event was dispatched to and a failing synchronous handler fails
its route. An event-driven projection run is a CONSUMER span. And every span carries the OpenTelemetry messaging
attributes: `messaging.system` is `ecotone`, `messaging.operation.type` is `send` for buses, routes and channel sends
and `process` for handlers, consumers and projections, `messaging.destination.name` names the route or channel, and
`ecotone.endpoint.id` or `ecotone.projection.name` name the handler; the names are constants on
`Ecotone\Api\Tracing\SpanAttribute`. Every scalar user header of the message is a span attribute as well, unless
`TracingConfiguration::createWithDefaults()->withSpanAttributesFromHeaders('tenant', 'orderId')` names the ones to
report, which an application holding tokens or personal data in headers should do; a header whose name starts with
`ecotone.`, `messaging.` or `code.` is never reported, so a message cannot forge the attributes the framework sets.
A flow entered through an application's own `#[MessageGateway]` or `#[OrchestratorGateway]` is traced from that
call, `send <requestChannel>` or `send orchestrator`, so an orchestrator's steps share one trace. The tracing interceptors are registered only when a recorder is configured or a
tracing package hands over its `Tracer`, so an application without tracing pays nothing. `ecotone/open-telemetry`
becomes an implementation of that `Tracer`: it starts live SDK spans with the same ids Core reports, keeps the
forced flush and the Dynamic Consistency Boundary spans, and records nothing when a flow test is given no
`TracerProviderInterface`, in which case Core's own tracer serves the configured recorders. Its configuration moved
to `Ecotone\Api\OpenTelemetry\OpenTelemetryConfiguration`; its tracing level, which could never be set, is gone. The level is now chosen in Core with `TracingConfiguration::withLevel()`: `TracingLevel::Application` (the default) traces messages and handlers, and 1.x's framework level is `TracingConfiguration::createWithDefaults()->withLevel(TracingLevel::Framework)`, which also traces every step Ecotone runs.
`MessageHeaders::TEMPORARY_SPAN_CONTEXT_HEADER`, which nothing set, is removed.

**How to adapt:** rename dashboards and alerts keyed on the 1.x span names: `Command Bus` is `send command`,
`Event Bus` is `send event`, `Query Bus` is `send query`, `Sending to Channel: orders` is `send orders`,
`Receiving from channel: orders` is `receive orders`, `Command Handler: App\OrderService::place` is
`process OrderService::place`, and `Projection: orders` is `process orders`. A trace tree asserted in a test gains
the `route` level under `send event`; give the handler an explicit `endpointId` to make that span's name stable. Rename `Ecotone\OpenTelemetry\Configuration\TracingConfiguration` to
`Ecotone\Api\OpenTelemetry\OpenTelemetryConfiguration`; `withForceFlushOnBusExecution()` and
`withForceFlushOnAsynchronousMessageHandled()` keep their names. A consumer outside Ecotone that read the
`ecotoneTracingCarrier` header reads `traceparent` instead, which any OpenTelemetry propagator already does. To
assert on spans in a flow test without the OpenTelemetry SDK, register an `InMemorySpanRecorder` as a service and
name it in `TracingConfiguration`:

```php
$recorder = new InMemorySpanRecorder();
$ecotone = EcotoneLite::bootstrapFlowTesting(
    [OrderService::class],
    [new OrderService(), InMemorySpanRecorder::class => $recorder],
    [TracingConfiguration::createWithDefaults()->withSpanRecorder(InMemorySpanRecorder::class)],
);
$ecotone->sendCommand(new PlaceOrder('1'));
$recorder->recordedSpans(); // Span[] with traceId, spanId, parentSpanId, name, kind, status, attributes, events
```

### One handler invocation produces one process span

**Before:** with 1.x OpenTelemetry tracing, a method carrying handler attributes of more than one kind
(command, query, event or internal) produced nested handler spans for each invocation, one per kind, because each
kind registered its own interceptor.

**Now:** one invocation produces one `process <Class::method>` span, with the endpoint id of the handler that ran.
Each kind's endpoint still handles its own messages separately.

**How to adapt:** update trace-count assertions, dashboards or alerts that counted every nested handler span of
one invocation to expect one process span. No handler attribute change is required.

### Flow tracking answers "has it completed yet?" (Enterprise, `ecotone/dbal`)

**Before:** an application that wrote through a command and then read through an asynchronous projection had no way
to know when the projection had caught up: it polled its own read model, or guessed with a delay. Spans existed only
in an external collector, after the fact.

**Now:** registering `Ecotone\Api\Dbal\Tracing\FlowTrackingConfiguration::createWithDefaults()` from a
`#[ServiceContext]` method tracks every flow that arrives with a `traceparent` or a `tracingId` header: the handlers,
routes, channels and projections it reaches, synchronously or asynchronously, across processes.
`withEveryFlowTracked(true)` tracks every flow a message starts, with or without such a header. What it tracks is kept in one table, `ecotone_tracing`,
created by `ecotone:migration:database:setup`; a flow test given no connection keeps it in memory.
Two features are on by default and each can be turned off while the flows are still tracked:

- **`TracingGateway`** has three methods. `isCompletedFor($tracingId)` tells whether the flow is complete, and
  `isCompletedFor($tracingId, $destination)` whether one `endpointId`, projection name or class is.
  `isCompletedWithin($tracingId, $timeout, $destination = null)` polls until that holds and returns `true`, or
  returns `false` once the timeout passed; it never throws for a flow that is late. `fetchFlow($tracingId)` returns
  a `Flow` with `isCompleted`, `pending` (the handlers and channels still waited for), `reached` (the destinations
  the flow was sent to or processed by) and `steps` (its stored spans, in the order they started), or `null` for a
  flow nobody recorded, so a `false` is explained by reading the flow rather than by an exception.
  A destination is complete once it processed every message the flow sent it and nothing still pending upstream of
  it could send it another: only work its own handling caused, through a new message, may still be pending. A
  message it forwards unchanged, through an output channel, is waited for too, since it carries the same message id
  as an event's copy queued for a sibling handler. A class stands for everything in it the flow can reach: a
  `#[Projection]` class for its projection, any other class for every handler method in it, endpoint id or not, so
  `isCompletedWithin($tracingId, $timeout, UsersListProjection::class)` needs no name to be repeated, and the class
  completes once every one of its handlers the flow reached ran. A class with no handler or projection is refused at
  once. Waiting blocks the calling process while it polls, so a timeout above 15 minutes is refused, pointing to
  `#[OnFlowStepCompleted]`: a flow that takes longer is reacted to as its steps commit, not waited for.
  `withTracingGateway(false)` turns it off; the gateway stays injectable and every call names that setting.
- **Notifications**: a method with `#[OnFlowStepCompleted]` receives a `FlowStepCompleted` for every step of the
  flow whose unit of work committed, a bus call, a handler run, a route, a message sent or received, with the step's
  span in `$event->step`. To react to the whole flow, or to one destination, the subscriber asks
  `TracingGateway::isCompletedFor()`: it is called after its unit of work committed, so the part of the flow that
  commits last always sees the flow complete. When two parts commit at the same moment, both can see it complete, so
  a reaction to completion is delivered at least once. `withNotifications(false)` turns notifications off, and an
  application that still declares the attribute is refused at bootstrap.

The flow is named by the **`tracingId`** header, `MessageHeaders::TRACING_ID`: a UUID or 32 hexadecimal characters
the application chooses and sends with the command, then passes to `TracingGateway`. Ecotone turns it into the W3C
`traceparent` of the first span, so a command that already carries a `traceparent`, as one from an instrumented HTTP
request does, is tracked by that trace id instead; a message carrying both is refused, because it is not clear which
one names the flow, and a `tracingId` in neither format is refused naming the expected one. A `tracingId` names where
a flow starts, so one passed to a bus or gateway called from inside a handler is refused, naming the flow the call
already belongs to. A handler reads the id of
the flow it runs in from `Ecotone\Api\Tracing\CurrentTrace::tracingId()`.

A flow starts at a command, event or query bus call, a distributed bus send, an application or orchestrator gateway
call, or a consumer receiving a message that carries no trace, such as one from an application without tracing or a
scheduled poll; a flow that starts without a `traceparent` or `tracingId` header is tracked only with
`withEveryFlowTracked(true)`. A flow is complete once the work that started it ended, every route it sent has an ended handler, and every message
it sent to a channel was consumed from that channel, so an asynchronous command, event or projection keeps the flow
pending until its consumer processed that exact message. A destination counts messages by id, so a redelivery
satisfies its own delivery only, and a message keeps the delivery it started as through dynamic channels, the
high-throughput outbox and a dead-letter replay. A flow handed more work after completing, as when a request sends
two commands under one `tracingId`, is pending again until that work is done. A message sent to another service through the
`DistributedBus` is handed off: this service's store never sees it consumed, so a call that names a destination,
`isCompletedFor($tracingId, $destination)` or `isCompletedWithin($tracingId, $timeout, $destination)`, does not wait for it.
Across a hand-off the destination counts as reached on the **first processed reply**: a flow that sent several distributed
requests under one `tracingId` is true for the class that receives the replies as soon as one reply was processed, whether the
service that answered tracks its flows or not and whether the reply was consumed by `run()` or `ecotone:run`. A caller that needs
every reply sends each request with its own `tracingId` and awaits each one. A call without a destination,
`isCompletedFor($tracingId)`, is unchanged: a trace that sent a distributed message never completes in this store. `isCompletedFor()` and
`isCompletedWithin()` refuse a `#[Polling]` projection by name, because a polled run is not part of the flow that appended its
events.

Everything is written inside the transaction of the unit of work it describes, a bus call or an asynchronous
consumption: the spans buffered during the work, and the span that wraps it as it stands at that moment. Whether a
flow is complete is never stored: it is decided from the committed spans each time it is asked. An asynchronous projection, which commits once per batch, is recorded inside each
batch's transaction, and is marked processed in the batch that finds it caught up. A path run with no transaction at
all, an event bus call from a controller or a command bus with `withTransactionOnCommandBus(false)`, has none to be
inside and writes when its work ends. Nothing is written after the commit or after a rollback, so a database that goes down
right after a commit cannot fail a consumer or a command whose work already committed, and an outage inside the
transaction rolls back with the work and leaves the message to be retried. A unit of work whose failure propagates
to its caller stores nothing; its failure is visible in OpenTelemetry. A consumed message whose failure is handed to
the error channel (a delayed retry, the dead letter, a custom error handler) is recorded as failed steps once the
error channel took it: the receive span, every failed step and the steps above them, with their exception, visible in
`TracingGateway::fetchFlow()->steps`, together with what the error channel sent, such as the delayed retry. They are
written in a short transaction of their own, on the connection and tenant the attempt ran on, like the dead letter
itself, and a failure of that write is logged, never thrown, because the message is already taken care of. The flow
stays pending, so a retry or a replay that succeeds can still complete it. An instant retry that succeeds records no
failed step. Notifications are published from memory once the transaction committed, at
most once: a subscriber that throws does not fail the work that committed, is logged, and is not called again. Each
notification is delivered in a trace of its own, marked `ecotone=excluded` in the W3C `tracestate`, so whatever a
subscriber sends, synchronously or through an asynchronous channel, is neither stored nor notified and can never reopen
the flow it was told about; OpenTelemetry still exports it, as its own trace. A subscriber runs synchronously, as that delivery
happens; `#[Asynchronous]` on it is refused at bootstrap, so work meant for the background is a command it sends to an
`#[Asynchronous]` handler. A subscriber whose first parameter is not `FlowStepCompleted`, and a
`FlowTrackingConfiguration` registered twice, are refused at bootstrap too. Each step is its own row, keyed by its
trace and span id, so parts of one flow committing at the same moment never write the same row and never wait for
each other, on PostgreSQL, MySQL and MariaDB alike.

By default only flows sent with a `tracingId` or a `traceparent` are tracked, carrying that choice across channels in
the W3C `tracestate` as `ecotone=carried` next to any other vendor's entry, so ordinary traffic costs nothing;
`withEveryFlowTracked(true)` tracks every flow. The header is read where a flow starts: a bus, gateway or Distributed Bus
call. Ecotone stamps a `traceparent` on the outgoing messages of flows nobody asked to track too, and marks them
`ecotone=untracked`, so a consumer tells its own untracked traffic from a request to trace. A consumer continues a
flow when the message carries `ecotone=carried`, and starts one when the message carries a `traceparent` with no
`ecotone=` entry in its `tracestate`: that message comes from outside Ecotone's tracing, from an OpenTelemetry-only
service or an application without tracing, and its `traceparent` is a request to trace. A message marked
`ecotone=untracked` starts no flow in a consumer; to record it, send the flow with a `tracingId` or a `traceparent` from
the service that starts it, or use `withEveryFlowTracked(true)` in the consumer. `withRetention()` sets how long `ecotone:tracing:remove-expired-traces` keeps a flow, counted from its
first step, seven days by default, completed or not. Nothing runs the command for you: schedule it, from cron or the framework's scheduler, or the tables keep every
flow. It removes expired flows in batches of 1000, each batch's spans in one short transaction, until
none is left, so a large backlog never holds one long lock; `withRemovalBatchSize()` changes the size. A multi-tenant application tracks each flow in the database of its tenant, inside the tenant's transaction, so a
flow is never complete before the tenant's data committed. `TracingGateway` is then asked with the tenant,
`$tracingGateway->isCompletedWithin($tracingId, $timeout, metadata: ['tenant' => 'tenant_a'])`, and a call without one is refused
naming that metadata; the retention command runs once per tenant,
`ecotone:tracing:remove-expired-traces --header=tenant:tenant_a`.

```php
#[ServiceContext]
public function flowTracking(): FlowTrackingConfiguration
{
    return FlowTrackingConfiguration::createWithDefaults();
}

$tracingId = Uuid::v7()->toRfc4122();
$commandBus->sendWithRouting('order.place', $order, metadata: [MessageHeaders::TRACING_ID => $tracingId]);
if (! $tracingGateway->isCompletedWithin($tracingId, Duration::seconds(5), 'orders_list')) {
    $pending = $tracingGateway->fetchFlow($tracingId)->pending;
}

final class OrdersWebsocket
{
    #[OnFlowStepCompleted]
    public function push(FlowStepCompleted $event, TracingGateway $tracingGateway): void
    {
        if ($tracingGateway->isCompletedFor($event->step->traceId, 'orders_list')) {
        }
    }
}
```

**How to adapt:** nothing is required. To use it, register `FlowTrackingConfiguration`, run the setup command for its
table, and give each handler you want to ask about an explicit `endpointId`. Coming from an earlier 2.0 beta, upgrade every process that
reads or writes the same flow tracking table together: a process of the earlier beta does not know the steps of a
failed attempt (marked `ecotone.trace.failed_attempt`, `SpanAttribute::TRACE_FAILED_ATTEMPT`) and counts the failed
receive and process as a delivery that was handled, so it can answer `isCompletedFor()` with `true` for a flow whose
message is still waiting in the dead letter.

### A service answers Ecotone Pulse over the Distributed Bus (Enterprise)

**Before:** there was no way for a tool outside the application to ask it what it runs: versions, handlers, the
message flow, or how it is wired to other services.

**Now:** registering `Ecotone\Api\Pulse\PulseConfiguration::createWithDefaults(pulseServiceName: 'ecotone_pulse')` from a
`#[ServiceContext]` method makes the service answer the routing key `ecotone.pulse.snapshot`. The Pulse service sends
`DistributedBus::sendMessage($service, 'ecotone.pulse.snapshot', '{}', MediaType::APPLICATION_JSON, replyRoutingKey:
'ecotone.pulse.snapshot_received')` (an `@internal` method, for Ecotone's own use) and receives one JSON reply: `schemaVersion`, `serviceName`, `takenAt`, an
`overview` (Ecotone and PHP versions, framework, licence), the `flowGraph`, the distributed `topology` of the
`DistributedServiceMap`s and the `channels` the service consumes: a list of `{name, kind}` with kind `async` for a
pollable channel an `#[Asynchronous]` handler consumes and `queue` for a pollable channel no handler is bound to (the
channels a Service Map only sends to are left out), which is what Pulse offers as a dead letter replay target. The channel and
the Distributed Bus the service answers Pulse through are the framework's own plumbing, so they are left out of the
flow graph: of `getMessageFlowGraph()`, `ecotone:flow:dump`, the stored flow versions and the MCP catalogue. The reply also
lists the digest of every section in `digests`; a request sent as `{"known": {"flowGraph": "<digest>"}}` leaves out
each named section whose digest still matches, so a caller that keeps the sections asks again without receiving what
did not change. Only requests from the configured Pulse service are served; any other source fails the
handler with a message naming the expected service. The application needs an Enterprise licence and a service name, otherwise
bootstrap is refused; registering `PulseConfiguration` twice is refused as well. The reply mapping to the Pulse service
is implied: replies go to a channel named after the Pulse service, or to the one chosen with
`PulseConfiguration::createWithDefaults(...)->withReplyChannel('pulse_replies')`, and no `DistributedServiceMap` is
needed for it. The reply channel is registered for you with the builder class and connection of the request channel (the
channel named after the service, or `->withRequestChannel('...')`), for Amqp, Dbal, Redis and Sqs channels; queue names,
topics and tables are not copied. For Amqp and Sqs it is registered with `withRequiredExistingDestination()` (see
below): the Pulse service creates its reply queue, so a service that replies before it exists fails the reply instead of
creating a queue nobody consumes. A reply channel you register yourself wins. When the request channel is not registered,
or is a Kafka channel, bootstrap is refused with a message naming `withRequestChannel` and the builder to register
(for example `AmqpBackedMessageChannelBuilder::create('ecotone_pulse')`). A `DistributedServiceMap`
that maps the Pulse service still works and wins; one that maps it to a different channel than `withReplyChannel` is
refused, naming both.

**How to adapt:** nothing is required. To use it, register `PulseConfiguration` next to the request channel the service already consumes. An existing `DistributedServiceMap` mapping to the Pulse service can stay or be removed.

The snapshot of a service that has the Dbal package carries a `deadLetter` section, `{"enabled": true|false}`, next to `deadLetters` (which is still present only when dead letters are enabled), so a consumer of the snapshot tells "dead letter storage is enabled and empty" from "not configured". The field is additive: a snapshot without it is read by whether `deadLetters` is present, as before.

The snapshot also carries a `packages` list: one `{name, composerPackage, version, features}` per Ecotone package the
service has installed, a package that needs no table included, where each feature is `{name, enabled, settings,
handlers, hint, configuration}`. Each table in the `setup` section names its `package`, and `overview.licence` is
`{enterprise, expiresAt, testing}`, where `expiresAt` is the licence's expiry as an ATOM date (it was always `null`
before) and `testing` is `true` on Ecotone's testing licence. A `consumers` list names every consumer the
service can run, `{name, kind, handlers, features}`, where `kind` is `polling` or `inbound` and each feature is `{name, value,
scope, handler}` with `scope` either `global` or `consumer-level config`. The snapshot is `schemaVersion` `2`, and Pulse rejects a reply of another schema version with a message naming
both, so Pulse and its services are upgraded together.

With the DBAL dead letter enabled, the snapshot gains a `deadLetters` section: the `total`, the `groups` by message name
and exception class, and the 100 `recent` dead letters newest first. Each recent dead letter has its message id, name,
`failedAt`, exception class and message, stack trace and payload (both cut at 4096 bytes with a `... [truncated]`
marker), content type, original channel and `headers`: every header of the message except the stored stack trace,
each as text cut at 1 KB (`true`/`false` for a boolean); a header the dead letter could not store, such as an array or
an object, is not there to show. The
headers include the application's own metadata, so whatever an application puts in a header is shown to Pulse users.

The name is the distributed routing key; else the routing key the message was sent with (see §1); else the
`__TypeId__`, when it is a class or a type alias, for messages that never went through a bus.

Pulse acts on dead letters with the routing keys `ecotone.pulse.dead_letter.replay` (optionally with a `targetChannel`)
and `ecotone.pulse.dead_letter.delete`, sending `{"messageIds": [...]}` or `{"filter": {"messageName": ...,
"exceptionClass": ..., "failedFrom": ..., "failedTo": ...}}`, and receives the `deadLetters` and `channels` sections as the
reply, marked `partial: true` with their `digests`.

A filter applies to every stored dead letter and matches the name shown in the snapshot. `failedFrom` and `failedTo` are
inclusive at whole-second precision, and `failedFrom` later than `failedTo` is refused, as is an empty filter. A dead
letter removed while a filtered action runs is skipped. A service without a dead letter refuses the action with how to
enable it.

With flow tracking (`FlowTrackingConfiguration`), the snapshot gains a `tracing` section, absent without flow tracking:
`storage` (`dbal` or `in_memory`), `retention` in seconds, `statsWindow` (1000) and `flowTypes`, up to 100, most runs
first. A flow type has `runs` (every retained run), `windowRuns` (the most recent runs, at most `statsWindow`),
`runsWithErrors`, `p50Ms`, `p95Ms`, `maxMs` (all three over those `windowRuns`: the duration of the span the flow
entered this service with) and `lastStartedAt`. Reading the section costs one index-only count per snapshot and one
read of at most `statsWindow` entries per flow type.

Flow types are case-sensitive on every engine (on MySQL and MariaDB the column is `utf8mb4_bin`).

A flow type is the routing name the flow entered this service through: the routing key of a command, event or query
sent to its bus, the class name when it was sent by class, and, for a flow that arrived through a channel or from
another service, the name of the first message its handling sent (bus sends before channel sends, then the earliest,
then alphabetical), else the channel name. The same business flow therefore has a different flow type in each
service; it is joined across services by its trace id.

Every span whose parent this service did not record is an entry of its own, with its own flow type and status: two
commands an HTTP request traced by OpenTelemetry sends are two runs, each of its flow type, and a failure counts only
against the entry its chain of parents leads to. Traces stored before this change keep one entry per trace.

`runsWithErrors` counts the runs in which an error was recorded in this service's part of the flow: a step that failed
inside a unit of work that still completed, for instance an exception a handler caught, one recorded by a later step,
or the failed attempt of a consumed message the error channel took. A message that failed and then succeeded on a
delayed retry or a replay ends with its flow completed and still counted in `runsWithErrors`: the errors of its failed
attempts stay recorded. A unit of work whose failure propagated to its caller is rolled back with everything it
recorded, so it leaves no span and is never counted. Every `recent` dead letter carries its `traceId` (the trace id of
the message's `traceparent`, else its `tracingId`; `null` for a message that carried none), the id the trace query
takes.

Pulse reads the traces on demand, with the `@internal` `DistributedBus::sendMessage($service, $routingKey, $payload,
MediaType::APPLICATION_JSON, metadata: ['ecotone_pulse_query_id' => $queryId], replyRoutingKey:
'ecotone.pulse.query_result_received')`. The query id must be sent, and is returned in the payload and, as a user
header, with the reply. `ecotone.pulse.traces.list` takes `{"flowType": "create.ticket", "page": 1, "perPage": 25}`
(`page` from 1, `perPage` from 1 to 25) and replies `queryId`, `flowType`, `page`, `perPage`, `total` and `traces`,
newest first, each with `traceId`, `entrySpanId` (the span the entry starts at, which tells two entries of one trace
apart), `startedAt`, `durationMs`, `status` (`ok` or `error`, as `runsWithErrors` counts) and `rootEndpoint`; a flow
type nobody ran is an empty list. `entrySpanId` is additive: a reply from an older service has none. `ecotone.pulse.traces.trace` takes `{"traceId": "..."}`
and replies `queryId`, `traceId`, `totalSpans`, `truncated` and the first 1000 `spans` this service kept, each parent
before its children, with `spanId`, `parentSpanId`, `name`, `kind`, `status`, `statusDescription`, `startedAt`,
`endedAt`, `attributes` and `events`; text is cut at 4096 bytes. Both queries are served to the Pulse service only,
and every request under the `ecotone.pulse.` routing prefix is kept out of flow tracking.

A service with a `MultiTenantConfiguration` is monitored per tenant, and Pulse needs no tenant configuration for it. A
snapshot request without the tenant header returns the tenant-independent sections (`overview`, `flowGraph`,
`topology`, `channels`, `deadLetter`, `tracing.storage`) plus `tenancy: {header, tenants}`, the tenant header name and
the tenants of the mapping; `deadLetters` and `tracing.flowTypes` are left out instead of failing. A request with the
tenant header (`metadata: ['tenant' => 'tenant_a']`) returns `schemaVersion`, `serviceName`, `takenAt`, `tenant` and
the sections of that tenant only, and the dead letter replay and delete actions and the trace queries with the header
act on the database of that tenant and echo `tenant` in their reply. A tenant the service does not advertise is
refused, because the connection of an unmapped tenant falls back to the default one. A snapshot of a single-tenant service has no
`tenancy` key and is unchanged. Bootstrap is refused when the Pulse request or reply channel is a DBAL channel on the
multi-tenant connection reference, naming the ways out: a dedicated non-tenant `DbalConnection` reference for the Pulse
channels, or a broker transport; MultiTenantConfigurations that name different tenant headers are refused as well.

The `projections` section is tenant-scoped as well: a request without the tenant header leaves it out, and a request with the header reports the projections from the event store of that tenant. DBAL channels on the multi-tenant connection are listed in the tenant-less `channels` without a depth (all fields `null`, no `probeError`) and measured in the `channels` of each tenant's reply; channels of other transports are measured in the tenant-less reply only. The dead letter replay and delete by `failureId` act on the requested tenant only.

**How to adapt:** nothing is required for a single-tenant service. A multi-tenant service that sends Pulse over a DBAL channel on its multi-tenant connection moves the Pulse channels to a connection that is not multi-tenant, for example `DbalBackedMessageChannelBuilder::create('orders', 'pulse_connection')`. Pulse can narrow the tenants it asks for with `PULSE_SERVICES=orders{tenants=tenant_a,tenant_b}`.

A trace crosses services under one trace id. The first span a service stores for a message it received from another
service, `receive <channel>`, has as `parentSpanId` the `spanId` of the `send <channel>` span of the sending service,
for a distributed command and for a distributed event alike, one per subscribing service; a handler that consumes
asynchronously continues from its own `send` span in the receiving service. Pulse nests a service's spans under the
sender's by that link.

A spans table created by an earlier 2.0 beta lacks the `flow_type` and `flow_status` columns the section and the
queries need. The first write or read that meets it fails with a `ConfigurationException` naming the statements below.

**How to adapt:** add the columns and the index for your database, replacing `ecotone_tracing` with your table name.
Flows stored by the beta have no flow type, so they are not listed and are removed when their retention passes.

PostgreSQL and SQLite:

```sql
ALTER TABLE ecotone_tracing ADD COLUMN flow_type VARCHAR(255) DEFAULT NULL;
ALTER TABLE ecotone_tracing ADD COLUMN flow_status VARCHAR(16) DEFAULT NULL;
CREATE INDEX ecotone_tracing_flow_type_started_at_idx ON ecotone_tracing (flow_type, started_at);
```

MySQL and MariaDB:

```sql
ALTER TABLE ecotone_tracing
    ADD COLUMN flow_type VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL,
    ADD COLUMN flow_status VARCHAR(16) DEFAULT NULL,
    ADD INDEX ecotone_tracing_flow_type_started_at_idx (flow_type, started_at);
```

Or drop the table, as tracked flows are only kept for the retention, and create it again:
`DROP TABLE ecotone_tracing;` followed by `ecotone:migration:database:setup --initialize --feature=tracing`.

### Ecotone Pulse tracks the projection rebuilds it starts in a new table (Enterprise)

**Before:** a projection was rebuilt from the console (`ecotone:projection:rebuild`) or `ProjectionOperations`, and nothing recorded that a rebuild had been requested or how far it had got.

**Now:** a service with `PulseConfiguration` answers `ecotone.pulse.projections.rebuild` (payload `{"projection": "orders"}`, with the `tracingId` header Pulse sends on every action) and `ecotone.pulse.trackings.list` (payload `{"since": "<ISO 8601 time>", "category": "ecotone-pulse", "type": "projection-rebuild", "reference": "orders", "limit": 100}`, `since` required, `limit` at most 100). In the transaction of the request, the service inserts one row into the new `ecotone_pulse_tracking` table: the tracing id, the category `ecotone-pulse`, the type `projection-rebuild`, the projection name as the reference, the active tenant (`NULL` without multi-tenancy) and the start time. The row is written once and never updated. The rebuild then runs under the request's tracing id: through the projection's `#[ProjectionRebuild(asyncChannelName: ...)]` channel when it has one, otherwise inside the request, and a failure of that synchronous rebuild fails the request and leaves no row. The reply to a rebuild or backfill carries the `projections` and `gathering` sections, marked `partial: true` with their `digests`.

An asynchronous rebuild or backfill runs as one gathering group under the endpoint id `<projection>.rebuild` or `<projection>.backfill`, listed by `GatheredGroups` and `ecotone:gathering:list`, and each batch is traced as a `process partition batch <projection>` span. The trackings query reads an asynchronous run from its group: `running` (batches done out of the batch count, with the batch numbers not done yet), `done` (with its duration), `failed` (a batch in the dead letter, listed with its dead-letter message id), `discarded` (its group was discarded) or `released` (released by hand with batches missing); a batch whose record waits in the dead letter is listed under `batchesWaitingToBeRecorded`. It also lists asynchronous runs started from the console; a synchronous run is `done`, since its row exists only when it succeeded. Newest first and capped at 100. The projections of the Pulse snapshot report `rebuildAsyncChannel`, `backfillAsyncChannel`, `rebuildBatchCompletionChannel` and `backfillBatchCompletionChannel`. An `asyncChannelName` or `batchCompletionChannelName` that is not registered as a message channel is refused at bootstrap. The batches of an asynchronous run keep the metadata of the request that started it, so a rebuild started for a tenant of a multi-tenant application runs in that tenant.

The table is created by the migration setup feature `pulse_tracking` only, in the database flow tracking stores to (with in-memory flow tracking, the tracking is in memory too). A service whose table is missing fails the rebuild request with a `ConfigurationException` naming the command.

**How to adapt:** create the table with `ecotone:migration:database:setup --initialize` (or `--feature=pulse_tracking`), or `$messagingSystem->getServiceFromContainer(\Ecotone\Api\Dbal\ExtensionObject\DatabaseSetupManager::class)->initialize('pulse_tracking')`, or generate the SQL for your own migrations with `getCreateSqlStatementsForFeatures(['pulse_tracking'])`. Expect one more span, `process partition batch <projection>`, in the trace of a backfill or a rebuild, and for an asynchronous one the gathering tables (`--feature=gathering`) and a `send`/`receive` pair per batch for its completion. Pulse reads rebuilds back from the service for the last `PULSE_TRACKING_DAYS` days (default 7), so a restart of Pulse loses nothing.

### The Ecotone Pulse image keeps its state in PostgreSQL and runs coroutines on Swoole (Enterprise)

**Before:** the Pulse image kept its state (snapshots, answers, heartbeats) in a SQLite file at
`PULSE_INTERNAL_DATABASE_PATH`, and `PULSE_RUNTIME=swoole` ran on the OpenSwoole extension.

**Now:** the image starts its own PostgreSQL inside the container and keeps the state there, in memory (`/dev/shm`),
for the life of the container. `PULSE_RUNTIME=swoole` runs on the Swoole extension, which the image ships.
`PULSE_INTERNAL_DATABASE_PATH` is no longer read.

**How to adapt:**

- Remove `PULSE_INTERNAL_DATABASE_PATH` and any volume mounted for the SQLite file. Nothing is migrated: the state is
  a cache, and Pulse asks the services again after a start.
- Give the container shared memory for the database: `shm_size: 512m` in Compose (`--shm-size=512m` with
  `docker run`). With less than 256 MB free in `/dev/shm` Pulse keeps the database on the container's disk and says
  so at start.
- To keep the state across restarts, set `PULSE_INTERNAL_DATABASE_DSN` (or
  `PULSE_INTERNAL_DATABASE_DSN_FILE`) to a PostgreSQL database of your own, `pgsql://user:secret@host:5432/pulse`.
  Only PostgreSQL is accepted.
- An image built from your own Dockerfile with OpenSwoole is refused at start with `PULSE_RUNTIME=swoole`: use the
  published image, or build Swoole with `--enable-swoole-pgsql` as `apps/Pulse/Dockerfile` does.

### The dead letter table gains three columns for held partition keys (Enterprise, `ecotone/dbal`)

**Before:** `ecotone_error_messages` had four columns: `message_id`, `failed_at`, `payload` and `headers`.

**Now:** the table Ecotone creates also has the nullable columns `partition_tracking_name`, `partition_key` and
`partition_position`, and one index over them. They are written and read only when partition keys are held in the dead
letter with `#[PartitionDeadLetter]`: the messages of a partition key whose message failed follow it into the dead
letter and are replayed in the order they failed.

A table created by Ecotone 1.x or an earlier 2.0 beta keeps working without the columns: the dead letter stores,
lists, replays and deletes as before. `ecotone:migration:database:setup` does not add them, because it leaves a table
that already exists as it is. Once partition keys are held, the first failed message of a partitioned handler, and
each listing or showing of the dead letters such a table holds, fails with a `ConfigurationException` naming the
statements below.

**How to adapt:** nothing, unless you hold partition keys in the dead letter. Before you switch that on, add the
columns and the index for your database, replacing `ecotone_error_messages` with your table name. The statements are
safe to run on a table that holds dead letters.

PostgreSQL and SQLite:

```sql
ALTER TABLE ecotone_error_messages ADD COLUMN partition_tracking_name VARCHAR(255) DEFAULT NULL;
ALTER TABLE ecotone_error_messages ADD COLUMN partition_key VARCHAR(255) DEFAULT NULL;
ALTER TABLE ecotone_error_messages ADD COLUMN partition_position BIGINT DEFAULT NULL;
CREATE INDEX ecotone_error_messages_partition_idx ON ecotone_error_messages (partition_tracking_name, partition_key, partition_position);
```

MySQL and MariaDB:

```sql
ALTER TABLE ecotone_error_messages
    ADD COLUMN partition_tracking_name VARCHAR(255) DEFAULT NULL,
    ADD COLUMN partition_key VARCHAR(255) DEFAULT NULL,
    ADD COLUMN partition_position BIGINT DEFAULT NULL,
    ADD INDEX ecotone_error_messages_partition_idx (partition_tracking_name, partition_key, partition_position);
```

### The message queue table gains an index for delayed messages, and Pulse lists them (`ecotone/dbal`)

**Before:** the `enqueue` table had one index a read of delayed messages could not use, because it starts with
`priority`. Ecotone Pulse showed how many messages of a DBAL channel are scheduled, and not which ones.

**Now:** the table Ecotone creates also has the index `enqueue_queue_delayed_until_idx` over `(queue, delayed_until)`.
No column changed and nothing is written differently. A service with `PulseConfiguration` (Enterprise) answers
`ecotone.pulse.channels.delayed` (payload `{"channel": "orders", "search": "order-123", "page": 1, "perPage": 25}`,
`search` optional, `perPage` at most 25) with the delayed messages of that DBAL channel, soonest first: for each its
message id, name, the time it is delayed until (`delayedUntil`), its headers and its payload cut at 4 KB. `search` is matched as text,
ignoring case, anywhere in the headers and the payload; on SQLite the case of letters outside ASCII has to match. Pulse lists them at
`/services/{service}/channels/{channel}/delayed`, linked from the scheduled count of the channel, and only reads them.

A table created by Ecotone 1.x or an earlier 2.0 beta keeps working without the index: messages are sent, delayed and
consumed as before, and the list and its search answer the same, by reading the whole table instead of the delayed
messages of one channel. `ecotone:migration:database:setup` does not add the index, because it leaves a table that
already exists as it is.

**How to adapt:** nothing is required. To keep the list and the channel depth of Pulse fast on a table that holds many
messages, add the index, replacing `enqueue` with your table name. It changes no row. On PostgreSQL a plain
`CREATE INDEX` blocks sends to the table while it builds, so on a table that holds many messages run
`CREATE INDEX CONCURRENTLY`, outside a transaction; MySQL and MariaDB build it without blocking writes.

```sql
CREATE INDEX enqueue_queue_delayed_until_idx ON enqueue (queue, delayed_until);
```

### A channel can refuse to create its destination on send: `withRequiredExistingDestination()`

**Before:** an AMQP channel declared its queue on every first send, an SQS channel created its queue on send, and a Kafka
topic was created by the broker when it allowed it. A destination whose name was overridden (the `queueName` of
`AmqpBackedMessageChannelBuilder::create()`, the `topicName` of `KafkaMessageChannelBuilder::create()`) and mistyped on the
sending side was created quietly and the messages went into a queue nobody consumes.

**Now:** `AmqpBackedMessageChannelBuilder`, `SqsBackedMessageChannelBuilder` and `KafkaMessageChannelBuilder` have
`withRequiredExistingDestination()`, for a service that only sends to a channel another service consumes. It governs
sending only: a consumer of the same channel still declares its own queue. The channel never declares or creates the
destination, and checks that it exists before every send: a passive queue declare on AMQP (on its own short-lived context,
because RabbitMQ closes the channel that asks about a missing queue), a queue URL lookup on SQS, and on Kafka a read of the
topic list of the broker metadata (an unfiltered list, because asking the broker about one topic can make it create the
topic, so the check would not be independent of `auto.create.topics.enable`; it is one metadata round trip per send, which
is the price of detecting a topic deleted after the first send without keeping state in the channel). A missing
destination throws `Ecotone\Api\Messaging\DestinationDoesNotExistException` with the channel name, the actual destination
after the overrides, the connection, and the ways out: run the consumer of the channel, create the destination yourself,
fix the name, or remove the option. It is a runtime failure, not a `ConfigurationException`, so the consumer's instant
retries and error handling treat it like any failure of the handler; nothing is sent and the destination is not created,
so a later send succeeds once it exists. A Kafka broker that cannot be reached for the check raises a
`MessagingException` naming the channel instead of the raw `RdKafka\Exception`. The default of every builder is unchanged.

```php
AmqpBackedMessageChannelBuilder::create('orders', queueName: 'orders_v2')->withRequiredExistingDestination();
```

Redis and DBAL channel builders have no such method, on purpose: a Redis list does not exist while it is empty, and a DBAL queue is a
value in the shared `enqueue` table, so neither has a reliable "this destination exists" signal and Ecotone does not fake one.
Name those channels explicitly and check them yourself.

Pulse uses it for every channel it sends to on a service's broker (AMQP, SQS, Kafka) and for the reply channel a service
derives for it. A service whose channel does not exist is shown as "Channel missing" with the destination, distinct from
Unreachable, and is asked again once the 60 seconds after which a snapshot stops counting as fresh have passed, or when Refresh is pressed. Pulse's own reply channel is still declared by Pulse, when it consumes it.

**How to adapt:** nothing is required. A service that replies to Pulse over AMQP or SQS needs Pulse to have started
consuming its reply channel first; until then the reply fails with the exception above, goes through the service's instant retries and error handling like any failure of a handler, and the request is processed again once Pulse's queue exists.

### A state-based aggregate or saga can be a readonly class returning its next state

**Before:** an action method of an `#[Aggregate]` or `#[Saga]` changed `$this`. One returning an object of its own class
had it saved as a second, new aggregate next to the loaded one, so it failed with `ConcurrencyException`;
`return $this` on an aggregate with a `#[Version]` property reset its version to 1. A `readonly` aggregate with a
`#[Version]` property could not be saved.

**Now:** an action method declaring `self`, `static` or its class on a `readonly` class returns the next state, which
replaces the loaded aggregate in one save checked against the loaded version. Ecotone writes the version itself. Events
are recorded with the new `Ecotone\Api\Modelling\WithImmutableEvents` trait, whose `recordThat()` returns a new object;
they are published after the save and never stored with the state. The state is not the reply of the command: the command
bus returns `null`, as for a `void` handler.

```php
#[Aggregate]
final readonly class Order
{
    use WithImmutableEvents;

    public function __construct(#[Identifier] public string $orderId, public bool $shipped = false, #[Version] public int $version = 0)
    {
    }

    #[CommandHandler]
    public function ship(ShipOrder $command): self
    {
        return (new self($this->orderId, shipped: true))->recordThat(new OrderWasShipped($this->orderId));
    }
}
```

`recordThat()` leaves `$this` as it was, so an ignored result loses the event. PHP 8.5 warns about it (`#[\NoDiscard]`), and a
PHPStan version that knows the attribute reports it on every PHP version:

```php
$this->recordThat(new OrderWasShipped($this->orderId)); // lost: the object carrying the event is thrown away
return new self($this->orderId, shipped: true);

return (new self($this->orderId, shipped: true))->recordThat(new OrderWasShipped($this->orderId)); // published
```

PHPStan reports the trait's property as an uninitialized readonly property, and an older PHPStan on PHP below 8.5 reports
`NoDiscard` as a missing attribute class. With `phpstan/extension-installer` the configuration shipped with
`ecotone/ecotone` silences both reports; without it, add
`vendor/ecotone/ecotone/phpstan-extension.neon` to the `includes` of your `phpstan.neon`.

Refused at bootstrap with a `ConfigurationException`, for `#[Aggregate]` and `#[Saga]` (event-sourced ones are
unchanged), when a non-static `#[CommandHandler]` or `#[EventHandler]` returns its own class and:

- the class is not `readonly`, also when the method only does `return $this`;
- the return type is nullable or a union;
- the handler has an `outputChannelName` or `#[Splitter]`, or shares its message with a static factory that has an
  `outputChannelName`;
- the class has its own `#[AggregateEvents]` method instead of, or beside, `WithImmutableEvents`;
- the aggregate is stored with Doctrine ORM, Eloquent or Tempest, which save the object they loaded.

A returned state with another identifier, and an object of the own class returned from a method that does not declare
it (for example `: object`), are refused when the message is handled. So is an `#[Around]` interceptor that calls
`proceed()` without returning its result, because the next state would be lost; one that does not call `proceed()` keeps
the state. An entity Doctrine ORM maps outside its class
(XML) is refused on save. That refusal, an `InvalidArgumentException`, also replaces Doctrine's
`EntityIdentityCollisionException` when a second aggregate is created with an identifier the entity manager already holds.

**How to adapt:** change an action method returning `$this` or `self` on a mutable aggregate or saga to return `void`, or
make the class `readonly` and return the next state. An action that returned another aggregate of its own class now
records an event, or sends a command handled by the static factory. Static factories returning `self`, `void` actions and
actions returning another class are not affected, also when they declare a parent class shared with the aggregate they
return. A handler inherited from a parent class that declares `self` there returns the next state of the class inheriting it.

### Splitter stacked on a handler

**Before:** In 1.x a method carrying a handler attribute and `#[Splitter(inputChannelName: ...)]` registered two
independent endpoints: the handler and the standalone splitter.

**Now:** `#[Splitter]` next to `#[CommandHandler]`, `#[EventHandler]` or `#[InternalHandler]` splits the handler's
returned elements to its `outputChannelName`. Only `gatherChannelName` may be set on the stacked splitter;
`inputChannelName`, `endpointId`, `outputChannelName` and `requiredInterceptorNames` on it are refused at bootstrap.
Stacking it on `#[QueryHandler]`, projection methods, header-changing methods (`#[ChangingHeaders]` or
`changingHeaders: true`), aggregate or saga factories, or factory/action pairs sharing a route is refused too.
Event-sourced actions whose returned events Ecotone records are refused; use `#[AggregateEvents]` to record events
and return an independent iterable instead. Every handler attribute needs `outputChannelName` and an iterable
return declaration. Gathering also requires an explicit `endpointId` on every handler attribute. Each refusal
names the method and the ways out.

**How to adapt:** Move the standalone `#[Splitter]` to its own method to preserve the two independent endpoints;
that method may delegate to the original handler method. To adopt splitting the handler result instead, use bare
`#[Splitter]` and configure the output on the handler attribute.

### Split, work, gather (Enterprise)

**Before:** Split parts could be processed independently, but coordinating their results required application
storage and completion logic.

**Now:** A splitter may name `gatherChannelName` and target an ordinary asynchronous handler marked
`#[Gathered]`. The handler receives typed `GatheredParts` once the parts are accounted for, or when an optional
timeout/manual-release trigger is consumed. Failed parts remain missing until successful replay. DBAL groups
are durable; closed groups retain late-arrival notes until cleanup. Pulse adds a Gathering view and release /
discard operations. Existing splitters without a gather channel retain their behaviour.

**How to adapt:** No change is needed for existing split flows. To adopt gathering, add the gather channel,
`#[Gathered]` and `#[Asynchronous]`, receive `Ecotone\Api\Messaging\GatheredParts`, configure its asynchronous
channel, install `ecotone/dbal`, enable `ModulePackageList::DBAL_PACKAGE` in EcotoneLite's `enabledModules` or
`'dbal'` in `enabledModulePackageNames`, configure its connection, and run
`ecotone:migration:database:setup --initialize --feature=gathering` before the first message (or generate SQL for
your own migrations with `--sql --feature=gathering`). Bootstrap without test configuration refuses gathering
without the DBAL module, including framework kernels running in a test environment;
`EcotoneLite::bootstrapFlowTesting()` still supports in-memory gathering without DBAL.
Run the gathered handler's consumer to process empty splits and release requests too. See
[Split, Work, Gather](https://docs.ecotone.tech/modelling/business-workflows/split-work-gather) for timeout, replay, nesting, retention and operations.

Groups are listed by the gathered handler's `endpointId`, which must be explicit and stable:
`GatheredGroups::listOpenGroups(endpointId)` / `listClosedGroups(endpointId)` and
`ecotone:gathering:list <endpointId> [--closed]`, the same listing as collected batches.
Each listed group carries the `correlationId` of the message that opened it, so a group can be found from a log line
or a failed message of its flow.
`GatheredGroups::requestRelease(groupId)` queues a manual release and returns no value; the group stays open
until its gathered handler's consumer processes the trigger. Console and Pulse show `release requested`.
A release or discard asked by Pulse is answered with the `gathering` section, marked `partial: true`.

Several consumers recording reports for one group can conflict. A lost optimistic write throws
`ConcurrencyException`, and the default instant retries of an asynchronous endpoint running in a database
transaction handle it, each attempt in a new transaction; after them it follows the configured error channel,
delayed retries and dead letter. An endpoint without that transaction gets no default retry.

Upgrade every consumer participating in a gathered flow before enabling `gatherChannelName`. Older workers
acknowledge completed parts without reporting them to gathering, so mixed-version gathered flows remain incomplete.
The feature reserves `ecotone_gathering_*` message headers, `ecotone:gathering:*` console commands, and
`ecotone.gathering.*` / `ecotone.pulse.gathering.*` channels. With an Enterprise licence, a plain splitter refuses
a message carrying a gathering group header: give that nested splitter its own gather channel, or start a separate
flow through a command/event bus hop.

### Collect ordinary messages into a batch (Enterprise)

**Before:** Ordinary asynchronous service handlers ran once per message.

**Now:** Opt-in `#[Collected]` handlers receive a typed batch when it reaches its size limit or its first message
reaches the waiting limit. Unmarked handlers retain their behavior. Batches are kept in the gathering tables, one
open batch per endpoint and key, and a message already recorded for an endpoint is not recorded twice. Conflicts
throw `ConcurrencyException` and use the default retries, as for gathering.

**How to adapt:** No application change is required unless enabling collecting. Follow
[the guide](https://docs.ecotone.tech/modelling/business-workflows/collect-messages-into-a-batch): use explicit subscriptions and stable endpoint ids, configure DBAL and an
Enterprise licence, and run `ecotone:migration:database:setup --initialize --feature=gathering` before the first
message.

The feature reserves `ecotone.collecting.*` container service identifiers. Batches are listed with
`ecotone:gathering:list <endpointId>` and share `ecotone:gathering:release`, `discard` and `cleanup`. Upgrade every
consumer before adding the marker: an older consumer invokes the handler with one ordinary payload and cannot supply
the collected batch object.


### Store the message flow as versions and compare them (Enterprise)

**Before:** an application had no description of its message flow to keep, so what a release changed in it was
found by reading the code.

**Now:** registering `Ecotone\Api\Messaging\Flow\FlowVersionsConfiguration::createWithLocation(__DIR__ .
'/../flow-versions')` from a `#[ServiceContext]` method gives the application a directory of flow versions.
`ecotone:flow:store <label>` writes the current graph there as `<label>.json`, with nodes, edges and attributes
sorted, so the same code always stores the same graph (only `storedAt`, kept in UTC, differs); `--replace` stores a
label again. `ecotone:flow:versions` lists them from the earliest stored. `ecotone:flow:compare` reports the added,
removed and changed nodes and edges between the version stored most recently (or
`--from`) and the current code (or the stored version `--to`), as text, `--format=json` or `--format=mermaid` with the
changes coloured; `--failOnChange` makes it fail when anything differs. Channels, the Distributed Bus and queries with
their handlers are left out of the report, which says how many changes it left out (a last line `Not listed: ...` as
text, the key `notListed` as JSON, a node `notListed` in the Mermaid flowchart); `--showChannels` and `--showQueries`
list them, so `--showChannels --showQueries` reports every change, and `--failOnChange` fails on a change in them
whether or not they are listed. A handler on
an asynchronous channel carries `asynchronousChannels` while channels are left out, so moving it to another channel
shows as a changed handler. `MessageFlowGraph::compareTo()` returns the whole comparison as a `FlowComparison` in code. A node is matched by its id and an edge by its kind, ends and target.

An explicit `endpointId`, for example `#[CommandHandler(endpointId: 'order.place')]`, gives a handler the node id
`handler:{endpointId}` and a scheduled method `scheduled:{endpointId}`. Keeping that id when renaming the class or
method shows one changed node with unchanged arrows. Several handler attributes with different explicit endpoint
ids produce separate nodes on the same method. Without an explicit endpoint id, a rename shows one removal and
one addition. Adding or changing an endpoint id also shows one removal and one addition in the first comparison.

A service that also registers `PulseConfiguration` answers `ecotone.pulse.flow_versions.list` (replying `queryId`,
`configured` and `versions`, each with `label`, `storedAt`, `nodes` and `edges`) and
`ecotone.pulse.flow_versions.version` (taking `{"label": "1.4.0"}` and replying `queryId`, `label`, `storedAt` and
`graph`), to the Pulse service only; Pulse draws two versions as one graph from them and stores nothing itself.

**How to adapt:** nothing is required. To use it, register the configuration with an absolute path (a relative one, a
stream address such as `s3://`, a
second configuration, or a configuration without an Enterprise licence is refused at bootstrap), commit the directory
with the application so the deployed service can list it, and store a version on each release. The framework derives
the graph, so a later Ecotone that reads more of the flow reports changes the application did not make: store a new
version after upgrading Ecotone. A version stored by an earlier 2.0 beta may hold events a handler never emitted (a
value returned by a closure in a parameter attribute such as `#[Fetch]`, an object built for the constructor or
static factory of a returned event, an exception a helper returns to be thrown, a command passed straight to another
handler method of the same class, the `Event` wrapper around an event emitted with metadata); they are no longer read
as emitted, so the first comparison reports them as removed, and `ecotone:flow:dump`, `getMessageFlowGraph()` and the
MCP catalogue no longer list them. A file stored by a newer Ecotone than the one reading it is refused naming the upgrade. Without the
configuration the three commands refuse to run and name it, and `ecotone:flow:dump` still works.


### A coroutine message channel refuses a delay or priority it cannot read before the command is stored (Enterprise)

**Before:** a message sent to a coroutine message channel (`CoroutineMessageChannelBuilder`) while a command ran was
held until the command had committed, and its `deliveryDelay` was read only then. A delay that is no number, for example
`'abc'`, failed at that point with a `TypeError`: the command was stored, its caller got an error, and the messages
sent after the refused one were lost. The text of a number, for example `'500'`, and `true` failed the same way,
although other channels accept them. The text `''` and `'-abc'`, `NAN` and a delay too large for the clock were taken
as no delay or as a wrong one.

**Now:** the headers are read when the message is sent, before the commit. A value the channel cannot take fails the
command as a whole with an `InvalidMessageHeaderException` (code `20097`, `MessagingErrorCode::HeaderValueOfWrongType`):
nothing is stored, none of its messages is sent, and the instant retry does not repeat it. The same holds for an asynchronous handler, a business interface and
a console command that sends. A message sent outside of them gets the same exception. The exception names the channel,
the header and the kind of value, never the value itself.

| Header | Accepted | Refused |
|---|---|---|
| `deliveryDelay` | an integer or a float of milliseconds, the text of a number (`'500'`, `'1000.0'`), a boolean (`true` is 1 ms), a `Duration`, a `DateTimeInterface` | other text, also `''` and `'-abc'`, an array, any other object, `NAN`, an infinite number, and a delay or date more than about 292000 years ahead |
| `priority` | everything it accepted before | an object, `NAN`, an infinite float, a float outside of 64 bits |

`null`, `false`, a negative number and a date in the past still mean no delay, however large the number and however far
back the date. A date is still compared with the clock when the message is sent on after the commit.

A header set by a channel interceptor that runs only when the message is sent on, after the commit, is read there. Every
`#[ChannelInterceptor]` and `#[Presend]` with a precedence below 2001 does, the default precedence included. A delay or
priority it sets that cannot be read fails with the same exception `20097`, but the command is stored by then: only that
message fails, as the next section describes.

A `BatchMessage`, which this channel never took, is now refused before the commit too. It has a code of its own,
`20096` (`MessagingErrorCode::CoroutineChannelTakesNoBatchMessage`), a `ConfigurationException` in place of the
`LicensingException` `12008` that asked for a licence.

**How to adapt:** nothing for a delay given as a number, a `Duration` or a date. Where metadata from outside, such as a
request parameter, ends up in `deliveryDelay`, turn it into an integer or a `Duration` first, and leave the header out
when there is no delay: an empty text no longer counts as none.

Where a channel interceptor sets the header, pass it in the metadata of the send instead, or give the interceptor a
precedence above 2001. It then runs once, before the message is held and the command commits:

```php
#[ChannelInterceptor('async', changeHeaders: true, precedence: 2010)]
public function delay(#[Header('requestedDelay')] string $requestedDelay): array
{
    return [MessageHeaders::DELIVERY_DELAY => $requestedDelay];
}
```

Send the entries of a `BatchMessage` one by one:

```php
foreach ($batchMessage->entries as $entry) {
    $commandBus->sendWithRouting('<routing key>', $entry['payload'], metadata: $entry['headers']);
}
```

### A failure after the commit is no failure of the command that sent to a coroutine message channel (Enterprise)

**Before:** messages to a coroutine message channel are sent on after the command that sent them has committed. When one
of these sends failed, for example in a `#[ChannelInterceptor]` of the channel, the command failed with it although it was
stored, and the instant retry ran it again: up to four times stored, the messages in front of the failed one handled up to
four times, those behind it never.

**Now:** the command, asynchronous handler, business interface or console command has succeeded by then. Its caller gets
the result, it is not run again, and a consumed message is acknowledged. Each message is sent on its own, so the messages
behind a failed one are sent. The failed one, as it was held, goes to the first of these that is configured:

1. the error channel of the channel: `PollableChannelConfiguration::createWithDefaults('async')->withErrorChannel('failures')`
2. the error channel of every channel: `GlobalPollableChannelConfiguration::createWithDefaults()->withErrorChannel('failures')`
3. the default error channel: `ServiceConfiguration::createWithDefaults()->withDefaultErrorChannel('failures')`
4. the log: one line at error level with the ids of the message, the channel, and class, code, file and line of the
   failure. It holds no payload, no text of the exception and no header but those of `withHeadersInLogContext()`.

A message that is only logged is lost. It is logged as well when its error channel fails or does not exist. The error
channel of the consumer of the channel (`PollingMetadata`) and `#[ErrorChannel]` on a handler or a bus are for failures of
the handler and are not used here.

Where the interceptor fails after the channel has taken the message, the message is handled once and goes to no error
channel. One line at error level says that it is handled and which failure came after it.

Each interceptor of the channel now runs once for a message. One with a precedence above 2001 runs before the commit,
where its failure still fails the command and sends nothing; it ran a second time after the commit before. It is not told
how the send ended.

**How to adapt:** where you relied on the error of the command, let the interceptor check before the commit:

```php
#[ChannelInterceptor('async', precedence: 2010)]
public function check(PlaceOrder $order): void
```

Configure one of the error channels above, connected to a dead letter, to keep the messages that fail after the commit.

A message that fails there is not tried again with a delay. Where an `ErrorHandlerConfiguration` retries the error channel,
the message goes to its dead letter at once: the delayed retry would hand it to the handler past the interceptor that
refused it.

Wherever such a message is received next, every interceptor of the channel with a precedence below 2001 runs once more, all
of them before the handler, outside its transaction and instant retries:

- At a replay from the dead letter, the message is then handled before the replay call returns.
- On an asynchronous error channel, a queue as well as a coroutine channel, the consumer runs them and then the handler of
  the message. An error channel with an asynchronous handler of its own gets the message as it is.

If an interceptor fails again, the message is not handled and goes where it goes when its handler fails: to the error
channel of the consumer (`PollingMetadata`), else to the default one, and with a dead letter there back to it. `replayAll`
goes on with the next message. Without such an error channel the replay fails and the message stays in the dead letter. A
coroutine channel that is its own error channel logs the message as lost, or fails the replay; a queue keeps it.

If the handler fails, the message returns to the dead letter as before, and its next replay does not run the interceptors.

The message is recognised by the header `ecotone.coroutine_message_channel.not_sent`, which holds the names of the channels
it did not pass. Ecotone sets and removes it and passes it through a queue whatever its header mapping; a value in the
metadata of a caller is ignored. When a named channel is no longer registered as a coroutine channel, the message fails with
code `20098` and is not handled: register the channel again, or name a target channel in the replay. Replay these messages
before you remove the last coroutine channel of the application, because nothing looks at the header without one.

Some replays do not run the interceptors, as before:

- of a message that went to the dead letter before the upgrade,
- to a target channel named in the replay,
- of a message the send retries of the channel gave to the error channel, because an interceptor with a precedence below 0
  failed.

**Before you upgrade:** check the dead letter and the waiting delayed retries for commands that sent to a coroutine channel
and failed with the exception of one of its interceptors. They can be stored already: a replay or retry stores them again
and sends all their messages again. Handle what is missing and delete them.

**While you upgrade:** replay the messages that failed after the commit, and consume their asynchronous error channel, only
when every node runs the new version. An older node does not know the header and hands them to the handler without running
the interceptors.

A `deliveryDelay` on the message is not waited for at a replay, as before.

### The log line of a message a coroutine message channel lost holds no header values (Enterprise)

**Before:** a message whose handler failed on a coroutine message channel without an error channel was logged with every
header and its value, in the context key `headers`: tokens and personal data in the metadata ended up in the log. The text
of the line read ``Coroutine message channel `async` dropped a message after endpoint `order.notify.endpoint` failed.``

**Now:** the text reads "lost a message after endpoint" in place of "dropped a message after endpoint". The context key
`header_names` holds the names of the headers in place of `headers`. `message_id`, `correlation_id` and `parent_id` have
keys of their own. `channel`, `endpoint_id` and `exception` are as before.

**How to adapt:** in an alert or a log query that matches the text, replace "dropped a message after endpoint" with "lost a
message after endpoint". Where a log query reads a value from `headers`, name that header. It is then a
context key of its own, here `tenant`:

```php
ServiceConfiguration::createWithDefaults()->withHeadersInLogContext(['tenant'])
```

### The failure log of a message consumer names the message and leaves its payload out

**Before:** when a message failed in a consumer, the critical log line had the whole payload under the context key `payload`,
beside `exception`. It did not say which message failed, or where.

**Now:** the line has the same level and the same text, and these context keys in place of `payload`:

| Key | Value |
|---|---|
| `exception` | the exception, as before |
| `message_id`, `correlation_id`, `parent_id` | the ids of the message |
| the headers of `withHeadersInLogContext()` | each under its own name |
| `channel` | the message channel the message was consumed from |
| `endpoint_id` | the endpoint id of the consumer |
| `message_type` | the type the message was stored with, or the class of its payload; left out when there is none |
| `routing_key` | the routing key it was sent with, when `message_type` is missing or is not a class |

What `#[LogBefore]`, `#[LogAfter]` and `#[LogError]` log is unchanged: they keep the payload.

**How to adapt:** rebuild the compiled container when deploying. If you read payloads in the failure log, switch them on. The key `payload` is then there as before, next to
the new ones:

```php
#[ServiceContext]
public function serviceConfiguration(): ServiceConfiguration
{
    return ServiceConfiguration::createWithDefaults()->withPayloadInFailureLogs();
}
```

### Message errors no longer quote the message

**Before:** a delivery, splitting or message construction error could include the whole message.
Pulse could repeat a rejected request body, and header validation could repeat the value.

**Now:** these errors identify messages by ID, describe the expected request or name the offending header.
The database channel reports a negative time to
live without its value. This applies even when `withPayloadInFailureLogs()` is enabled.

**How to adapt:** use the message ID to locate the failed message. Match exceptions by their codes instead of
parsing the old text.

### JMS conversion errors describe the failure without quoting the rejected value

**Before:** the exception text and the previous exception could both include the value JMS rejected.
A runtime or invalid argument exception thrown by an application converter was wrapped as a conversion failure.
An unknown backing value for an enum could escape the default JMS handler as a `ValueError`.

**Now:** the JMS converter reports the source and target types and the kind of failure. It includes the property
path and expected type when JMS supplies them, or the line and column of malformed XML. The original JMS exception
is left out of the chain. Exceptions from application converters pass through the JMS converter unchanged.
The default enum handler now reports an unknown backing value as a `ConversionException` with code
`JMSConverterErrorCode::ConversionFailed` (22506).

**How to adapt:** use the reported position to check the input against the target type. If you catch conversion
errors around a serializer gateway, also handle exceptions your own converters throw. Keep sensitive values out of
those exceptions. If you caught `ValueError` for invalid enum input, catch
`Ecotone\Messaging\Conversion\ConversionException` and check for code 22506. Other conversion failures share this code.

### A delay, priority, time to live or content type sent with the message wins over the handler's attribute

**Before:** `#[Delayed]` and `#[TimeToLive]` took `shouldReplaceExistingHeader`, `true` by default, and `#[Priority]`
had no such argument: the value on the handler replaced a delay, time to live or priority the sender passed in the
message's metadata. `#[ContentType]` took `replaceIfExists`, `false` by default.

**Now:** all four take `overrideValueFromMetadata`, `false` by default: a value the sender passes in the metadata is
kept, and the attribute applies when the sender passed none. `shouldReplaceExistingHeader()` is removed from the
attributes; read the public `overrideValueFromMetadata` property.

**How to adapt:** a handler that must keep its own value whatever the sender passes says so:
`#[Delayed(1000, overrideValueFromMetadata: true)]`, likewise for `#[TimeToLive]` and `#[Priority]`. Rename
`shouldReplaceExistingHeader:` and `replaceIfExists:` to `overrideValueFromMetadata:`; a `#[Delayed]` or
`#[TimeToLive]` that passed `shouldReplaceExistingHeader: false` drops the argument.

### `#[Delayed]` and `#[TimeToLive]` are refused on a channel that cannot honour them

**Before:** nothing checked at bootstrap whether a handler's channel can delay or expire messages. `#[Delayed]` on a
channel that does not delay messages (Kafka, an SQS FIFO queue, an in-memory queue created with `delayable: false`, an
in-memory streaming channel from `SimpleMessageChannelBuilder::createStreamingChannel()`, a custom channel passed to
`SimpleMessageChannelBuilder::create()` that is not delayable),
a fixed delay above SQS's 15 minutes, and `#[TimeToLive]` on an SQS, Kafka, RabbitMQ stream, Laravel Queue or Symfony Messenger channel
were either ignored or failed when the message was sent.

**Now:** each is a `ConfigurationException` at bootstrap naming the handler, its endpoint and the channel. A delay or
time to live computed from an `expression:`, or passed by the sender in the metadata, is known only when the message
is sent and is not checked. An in-memory queue channel is not checked for `#[TimeToLive]`, so a flow test can stand
in for the production channel.

On combined channels (`#[Asynchronous(['outbox', 'orders'])]` or a `CombinedMessageChannel`) the first channel is the
one that delays or expires the message: the delay is applied there once, and the time to live counts only while the
message waits there, not after it is forwarded. So only the first channel is checked: a first channel that cannot
honour the attribute is refused, whatever the later ones can do, and a later channel does not need to support it.

**How to adapt:** remove the attribute, lower a fixed SQS delay to 15 minutes or less, or move the handler to a
channel that delays or expires messages (DBAL, AMQP, Redis).

### `#[Priority]` on an asynchronous handler orders the messages waiting in a DBAL, in-memory or coroutine channel

**Before:** `#[Priority]` ordered only the handlers of one message that run synchronously. On an asynchronous handler
it set the `priority` header and nothing else: a DBAL channel and an in-memory queue channel handled messages in the
order they were sent, and a coroutine message channel refused the attribute at bootstrap.

**Now:** a DBAL channel (`DbalBackedMessageChannelBuilder`), an in-memory queue channel
(`SimpleMessageChannelBuilder::createQueueChannel()`, delayable or not) and a coroutine message channel
(`CoroutineMessageChannelBuilder`) hand over the waiting message with the highest priority first, and messages of the
same priority in the order they were sent. A message without a priority counts as `1`, the same as `#[Priority]`
without a number, so `#[Priority(5)]` goes ahead of it and `#[Priority(0)]` behind it. A `priority` passed by the
sender in the metadata orders the message the same way. A delayed message takes its place by priority once it is due.

On combined channels (`#[Asynchronous(['outbox', 'orders'])]`, a `CombinedMessageChannel` or an
`OutboxForwardingMessageChannel`) the first channel orders the messages: a DBAL outbox forwards the message with the
highest priority first, whatever the later channel is (Kafka, SQS, RabbitMQ). The later channel receives them in that
order and orders them again only if it honours priority itself.

The other channels (RabbitMQ, SQS, Redis, Kafka, Laravel Queue, Symfony Messenger) still carry the `priority` header
without ordering by it.

The `ecotone_enqueue` table is unchanged, so no migration is needed. Rows written before the upgrade count as
priority `1`.

**How to adapt:** an application that already has `#[Priority]` on asynchronous handlers, or sends a `priority`
header, sees those messages overtake the ones waiting in a DBAL or in-memory channel after the upgrade. Remove the
attribute or the header where the order of sending has to be kept. A flow test that asserted the order of sending for
such messages on an in-memory channel asserts the priority order instead.

### An error message of a failed send keeps the headers the channel's mapping leaves out

**Before:** `withHeaderMapping()` on a channel names the headers it sends. When the send itself failed, the message went
to the channel's error channel with only those headers: the others were gone, `parentId` too, and the correlation id was
a new one. The dead letter could not be traced back to what caused it. The error channel of a failed send is the one set
with `withErrorChannel()` on `PollableChannelConfiguration` for one channel, or on `GlobalPollableChannelConfiguration`
for every channel without a configuration of its own.

**Now:** the error message carries the headers the message had when it reached the channel, the ones the mapping leaves
out included. The message id, `correlationId` and `parentId` are the original ones. The payload is the converted one,
with its content type. What is sent to the broker is unchanged: every send, every send retry and every replay from the
dead letter carries only the mapped headers.

**Delayed retries behind a failed send now end.** With `ErrorHandlerConfiguration` handling the error channel of a
channel with a mapping, the mapping left `ecotone_retry_number` out of the error message. Each failed send counted as the
first, so a message whose send kept failing was retried without end. Now it goes to the dead letter after the configured
retries, or, without a dead letter channel, to the final failure strategy of the endpoint.

**A header you left out of the mapping because it must not leave the process now stands in the error message, and so in
the `ecotone_error_messages` table of the dead letter.** The same goes for every other place your error channel writes to.

- An error channel that is itself a channel to a broker or a database applies its own mapping, `*` by default. An
  in-memory queue channel does not map error messages; they stay in the process.
- A left-out header whose value cannot be converted or stored (its converter throws, a resource, `INF` or `NAN`) is
  dropped alone. One line in the log names it, without its value, and the failed message is kept.
- The lines about the failed send are logged without the left-out headers. A header you name in
  `ServiceConfiguration::withHeadersInLogContext()` is logged by what handles the error channel, such as delayed
  retries, as it is before the send; remove it in front of the error channel, as below, to avoid that.
- With `ecotone/data-protection`, a left-out header that is sensitive on that channel is encrypted in the error message.
  If its value is not a scalar, it cannot be encrypted: it is left out of the error message, and one line in the log names
  the header and the channel.
- An outbox with a mapping of its own stores only what that mapping lets through, so a failed forwarding cannot bring the
  rest back. To have a header in the error message and not on the target, let it through on the outbox and leave it out
  on the target channel.

**How to adapt:** to keep a header out of the dead letter, send the failed messages through a handler that removes it:

```php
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
```

If the error channel is set for all channels, put the same handler in front of it there:
`GlobalPollableChannelConfiguration::createWithDefaults()->withErrorChannel('failed_orders')`. The handler then gets the
failed messages of every channel without a `PollableChannelConfiguration` of its own.

An error channel that is a channel to a broker leaves the header out with its own `withHeaderMapping()`.

If you use delayed retries behind a channel with a mapping, check that its dead letter is read, or, without one, that the
final failure strategy of the endpoint is the one you want.

### The Kafka partition key of an error message comes from the headers the channel's mapping lets through

**Before:** when an error channel was a Kafka channel with `withHeaderMapping()`, the partition key, which is
the key of the Kafka record, was taken from the headers before the mapping: `KafkaHeader::KAFKA_TARGET_PARTITION_KEY_HEADER_NAME`, `ecotone.modelling.aggregate.id` or
`_aggregate_id`, although the mapping left them out. Their value left the process as the key. An error message whose
`ecotone.modelling.aggregate.id` could not be read was refused, and the failed message was lost.

**Now:** a key header the mapping lets through is the partition key, otherwise the message id is, as for an ordinary message
on that channel. The exception is a `BatchMessage` that a handler returns to the channel: as before, the key of its
messages can still come from a key header the mapping leaves out. The new rule holds for every error message, of a failed
handler as well as of a failed send. An error message whose `ecotone.modelling.aggregate.id` cannot be read is sent with
its message id as the key, and one line in the log names the header without its value. A channel without a mapping keeps
its keys, and a Kafka `MessagePublisher` is unchanged.

**How to adapt:** if the error messages of one aggregate or customer have to stay on one partition, let the key header
through:

```php
KafkaMessageChannelBuilder::create('failed_orders')
    ->withHeaderMapping('tenant,_aggregate_id,routingSlip,contentType,__TypeId__,ecotone_retry_number');
```

### `#[WithoutDatabaseTransaction]` no longer switches deduplication off; `#[WithoutDeduplication]` does

**Before:** a handler marked `#[WithoutDatabaseTransaction]` was never deduplicated, `#[Deduplicated]` included, so
the same message delivered twice was handled twice.

**Now:** the two are separate. A handler without a database transaction is still deduplicated: its message is recorded
as handled after the handler succeeds, instead of in the handler's transaction. `#[WithoutDeduplication]`
(`Ecotone\Api\Attribute\WithoutDeduplication`), on the handler method or its class, is what switches deduplication off
for an asynchronous handler. A handler with both `#[Deduplicated]` and `#[WithoutDeduplication]` is refused at
bootstrap, and so is `#[WithoutDeduplication]` on a handler that is not `#[Asynchronous]`, on a class with no
asynchronous handler, and on a method that handles no message.

**How to adapt:** add `#[WithoutDeduplication]` beside `#[WithoutDatabaseTransaction]` on an asynchronous handler that
must handle a message every time it is delivered. Without it, such a handler starts writing to
`ecotone_deduplication`, so the table has to exist (`ecotone:migration:database:setup --initialize`, §8).

### A command sent inside a transaction your application opened is not retried instantly

**Before:** inside a transaction Ecotone had opened, a failed command was not retried by the command bus. Inside one
your application opened, or inside the transaction of a projection's batch, it was:

- **Doctrine** (`Connection::transactional()`, `beginTransaction()`), **a command sent by a projection**, and Laravel
  with the transaction of the command bus switched off: the command was run again on top of what the failed attempt had
  stored. A command that failed once reported success with its rows and messages stored twice, and a `#[Deduplicated]`
  command was skipped by the retry and reported success without having been handled.
- **Laravel** (`DB::transaction()`) with the transaction of the command bus, the default: the command ran in a savepoint
  of your transaction, and a failed attempt was rolled back to it. The retry was right for an ordinary exception and for
  a deadlock on PostgreSQL: everything was stored once. A deadlock on MySQL or MariaDB ends the whole transaction, so what your
  application had stored before the command was lost while the command reported success. A serialization failure on
  PostgreSQL failed again on every attempt.
- **Tempest**: with the transaction of the command bus, the default, the command was refused when Ecotone began its own
  transaction (`There is already an active transaction`), and still is. Without it, as with Doctrine.

**Now:** when Ecotone detects a transaction that is already open, the command runs once and its exception
reaches the caller. This applies to the default retry policy, explicit `InstantRetryConfiguration::withCommandBusRetry(true)`
and `#[InstantRetry]` on a custom command bus. Ecotone checks the connections it uses, including connections other
than the one the handler writes to. A consumer started inside a recognised transaction also attempts its message
once. A consumer started outside one keeps its retry policy.

With one database per tenant, a direct command checks its tenant's connection, or the default connection if the
command has no tenant. An open transaction on a different tenant's connection still lets the bus retry that command.

An outer command that sees an open transaction keeps that context for its nested calls. Suppose an application
opens a transaction on the default connection and sends a command without a tenant. Its handler uses
`#[WithoutDatabaseTransaction]` and sends a command for a tenant. Previously the bus could retry the inner command
on the tenant's connection. Now the inner command runs once. If it throws, let the exception leave the outer
transaction before retrying the operation. In this example the failed tenant write rolls back and the exception
also rolls back the outer write. The two connections still commit independently.

A command that a projection sends from its event handler runs inside the transaction of the projection's batch, so it is
attempted once too. When it fails, the projection fails and its batch is rolled back; the next trigger of the projection,
or the retry of its asynchronous channel, handles the batch again.

When a command fails that would have been retried without the open transaction, Ecotone logs it once, at the level
`info`, with its exception and the way out.

Use the registered connection to open the transaction. Raw SQL (`BEGIN`), a transaction started directly on
the PDO object below Doctrine or Laravel, a custom connection factory or a connection Ecotone does not use can
leave Ecotone unaware of the transaction. A failed command can still be retried in that case.

Ecotone ignores a registration it cannot resolve. If a resolved connection factory fails to report transaction
status, Ecotone logs an error and disables instant retries for that dispatch. Check the factory or Doctrine
registry. The next dispatch checks transaction status again.

**How to adapt:** if one command does all the work, let Ecotone manage its transaction and retries. When the
application owns the transaction, let the exception escape. Retry the entire transaction after rollback for
transient failures.

- In Laravel, `DB::transaction($callback, attempts: 3)` retries deadlocks and serialization failures. For other
  transient failures, put the retry around `DB::transaction($callback)` and limit it to those failures.
- In Symfony and Doctrine, catch the exception outside `$connection->transactional($callback)`. Rethrow it
  after the last attempt. If `EntityManager::wrapInTransaction()` closes the entity manager on failure, call
  `ManagerRegistry::resetManager()` before retrying.
- In Tempest, disable the nested command bus transaction with `#[WithoutDatabaseTransaction]` on the handler
  or `DbalConfiguration::createWithDefaults()->withTransactionOnCommandBus(false)`. Tempest refuses a second
  transaction even if you retry the outer one.

A test that runs inside a transaction of its test case, such as Laravel's `RefreshDatabase` or `DatabaseTransactions`,
sees a failing command attempted once; a test that asserts the retry uses `DatabaseMigrations` or `DatabaseTruncation`.
A Symfony test with `dama/doctrine-test-bundle` keeps the retry: the bundle opens its transaction below the Doctrine
connection, and the transaction of the command becomes a savepoint that is rolled back before the next attempt.

### A tagged Tempest connection opens on first use

**Before:** resolving the connection factory opened a database connection for a tagged configuration if the
container had no connection for that tag. Invalid credentials could fail at that point.

**Now:** checking for an open transaction leaves an unused connection closed. Ecotone opens it when it first
needs the database. A connection error can therefore surface on first use.

**How to adapt:** if you depend on startup validation, call `connect()` on the tagged Tempest connection during
your startup check. Otherwise, handle connection failures when the application first uses that database.

### Resending a failed `#[Deduplicated]` command inside a transaction

**Let the exception leave the transaction.** Retry the whole operation after rollback only for transient failures.
In a shared Doctrine DBAL transaction, the database rolls back the deduplication record with the handler's writes. If you catch the failure
and commit instead, you can commit an incomplete order and its deduplication record. A resend with the same key skips the handler
while that record exists. Check for partial writes before replaying a command whose failure you caught and committed.

Laravel normally rolls a failed command back to a savepoint when the command bus manages its own transaction.
When Laravel or Tempest owns the transaction and the bus runs without one, the key may only be recorded
after success. Resending before rollback can repeat a partial write even with `#[Deduplicated]`.
A failed SQL statement on PostgreSQL requires rollback. A MySQL or MariaDB deadlock ends the whole transaction.

**Rolling upgrades.** Both versions read the same deduplication records. Older processes can still retry inside
an open transaction. To prevent that during deployment, pause affected traffic, drain in-flight transactions,
update every command sender and restart long-running workers before resuming traffic. If you used an intermediate
build that deletes records on failure, stop those writers before sharing the table. They can delete another
writer's record after a rollback. Reconcile affected payments with your payment provider before replaying them.

### A converter declared for a more specific type wins over one declared for a type it implements

**Before:** with two `#[Converter]` methods able to convert a value - one declared for the class, one for an interface
or parent of it - the one registered first was used, so the result depended on the order classes were discovered in.

**Now:** a `#[Converter]` method declared for a class is tried before one declared for an interface or parent of that
class, whatever order they were discovered in. Registration order decides only
between converters that are equally specific.

**How to adapt:** nothing, unless the application relied on the more general converter being picked; such an
application removes the specific one.

### Console commands renamed

| Before | Now |
|---|---|
| `ecotone:deadletter:replayAll` | `ecotone:deadletter:replay-all` |
| `ecotone:gathering:cleanup` | `ecotone:gathering:remove-expired-groups` |

The gateway method behind the gathering command is renamed with it: `GatheredGroups::cleanupClosedGroups()` is now
`GatheredGroups::removeExpiredGroups()`.

**How to adapt:** rename the commands in deployment scripts and schedulers, and the `GatheredGroups` call where an
application makes it. `DeadLetterGateway::replayAll()` is unchanged.

### More types an application names moved into `Api`

`RejectMessageException`, `MessageBuilder` and `InMemoryDocumentStore` moved to `Ecotone\Api\Messaging`;
`PollableChannelConfiguration`, `GlobalPollableChannelConfiguration` and `BaseEventSourcingConfiguration` to
`Ecotone\Api\ExtensionObject`; `AmqpConfiguration`, `AmqpMessageConsumerConfiguration` and `AmqpTransaction` to
`Ecotone\Api\Amqp`; `KafkaConsumerConfiguration` to `Ecotone\Api\Kafka`; `RedisMessageConsumerConfiguration` to
`Ecotone\Api\Redis`; `SqsMessageConsumerConfiguration` to `Ecotone\Api\Sqs`; `OTelTracer` to
`Ecotone\Api\OpenTelemetry`; `MultiTenantConnectionFactory` to `Ecotone\Api\Dbal`. Every row is in `upgrade/namespace-map-2.0.csv`.

`PollableChannelConfiguration::create()` and `GlobalPollableChannelConfiguration::create()` take the
`RetryTemplateBuilder` itself: **Before** `PollableChannelConfiguration::create('orders', RetryTemplateBuilder::fixedBackOff(100)->build())`,
**Now** `PollableChannelConfiguration::create('orders', RetryTemplateBuilder::fixedBackOff(100))`.

`AmqpConfiguration`, `PollableChannelConfiguration` and `GlobalPollableChannelConfiguration` expose their settings as
readonly properties in place of getters (`$configuration->transactionOnCommandBus`, `->channelName`, `->retryTemplate`,
`->collectorEnabled`, `->errorChannelName`, `->defaultConnectionReferenceNames`). `#[AmqpTransaction]` takes its
connection reference names as a constructor argument: `#[AmqpTransaction(['other_connection'])]`.
`MessageBuilder::build()` is declared to return `Ecotone\Api\Messaging\Message`.

`#[NotUniqueHandler]` is removed; nothing read it. **How to adapt:** replace the imports from the map, drop
`->build()` from the two `create()` calls, read the properties where an application called the getters, and delete
`#[NotUniqueHandler]`.

### Gap tracking of global-stream projections is configurable

A projection reading a global stream skips a missing position (an append still in its transaction), keeps it, and
projects the event when it is committed later. **Before:** the position was kept until it was 5000 behind the newest
projected event or 60 seconds old, both fixed, so an event appended in a transaction open for longer than a minute
was never projected. **Now:** it is kept for 8 hours, still at most 5000 positions behind, and both limits are set
with `EventSourcingConfiguration::createWithDefaults()->withGapTracking(maxPositionsBehind: 5000, cutOffAfter: Duration::hours(8))`.
**How to adapt:** nothing. An application that appends in long transactions on a stream receiving more than 5000
events meanwhile raises `maxPositionsBehind`.

### A projection reads its streams on their own connection

**Before:** with the default stream on another connection (`StreamConfiguration::forDefault('events_connection')`), or
one stream configured there (`StreamConfiguration::create('orders')->withConnection('events_connection')`), events were stored on
that connection, but Ecotone looked for them on the default one. A `#[Partitioned]` or `#[FromTaggedStream]` projection
listed its partitions there, so a trigger, `ecotone:projection:backfill` and `ecotone:projection:rebuild` found none
and handled nothing, or failed with a missing-table error. A global projection read its events there.
**Now:** partitions are listed, and events are read, on the connection the stream is stored on. A global projection
over streams of several connections reads each on its own, also when they are different database platforms. The
missing-table error names the connection that was read. With everything on the default connection nothing changes, and
a multi-tenant connection still reads the database of the active tenant. The projection state stays on the default
connection.
**How to adapt:** nothing, when every stream is on the default connection. Otherwise:

- Run `ecotone:projection:backfill` or `ecotone:projection:rebuild` for a `#[Partitioned]` or `#[FromTaggedStream]`
  projection whose earlier backfill or rebuild found no partitions.
- Rebuild a global projection that already ran over a stream on another connection
  (`ecotone:projection:rebuild <name>`). Its stored position counts the events of the table on the default connection.
  When that table exists, the position belongs to other events, and continuing from it can leave events out without an
  error. Ecotone cannot detect this. Stop every consumer of the previous version first, and rebuild only then: the old
  and the new version keep the position of such a projection in the same row but count different tables, so they must
  not run it side by side, not even during a rolling deployment.
- If you kept a copy of the stream or tag tables on the default connection to work around this, Ecotone no longer
  reads the copy. Stop filling it, rebuild every global projection that read it, and drop it when nothing else in your
  application uses it. A partitioned projection keeps its positions, which count the versions of one aggregate.
- A global projection that reads one table under two reference names of the same database needs no change. Ecotone
  compares the first event of tables with the same name. When it is the same event, the table is read once, as before. A
  second table that is a full copy of the first one, starting with the same event, is also taken for the same table, so
  events added only to the copy are not read, as before. One limit concerns a projection that is
  not asynchronous and runs in the transaction of the command that stores the first event of that table (in some cases
  only with transactions open on both connections): an event can be left out or handled twice, also one that is already
  committed. Run `ecotone:projection:rebuild <name>` once that first event is committed to repair it. One reference name
  for each database avoids it.

### A projection over a multi-tenant connection that is not the default one is refused

**Before:** tenants registered under a reference name of their own
(`MultiTenantConfiguration::create('tenant', [...], 'tenants')`) could store events per tenant, while the state of a
projection was kept on the default connection, which all tenants share. The position reached in one tenant was taken
for the next one, and events of that tenant were left out without an error: always for a projection without
`#[Partitioned]`, and for a partitioned one where two tenants had the same partition, such as an equal aggregate id or
tag value. A partitioned projection whose ids are unique over all tenants handled every event.
**Now:** Ecotone refuses every such projection at bootstrap (error code 42517), also a `#[Partitioned]` one whose ids
are unique over all tenants. The message names the projection, the stream or tag and the connection of the tenants. One of
several streams on that connection is enough, and it is the stream named in the attribute that counts, also when a
`#[StreamSource]` of the application reads the events. For `#[FromTaggedStream]`, the named connection counts.
Without one, the tag is read on the connection of the default stream. The same guard applies to
an `EventStreamingChannelAdapter`. In an application with a `#[StateStorage]` class, the refusal comes at the first run
of a projection that no such class takes; a projection it takes is not refused. Neither is a projection over a
connection that is not multi-tenant, nor anything when the tenants are registered as the default connection.
**How to adapt:** make the tenants the default connection, so that events and state are both kept per tenant:

1. Leave the reference name out of `MultiTenantConfiguration`, and remove it from every `StreamConfiguration`
   and `#[FromTaggedStream]` that names it. If the default stream is on a different connection, explicitly name
   `DbalConnectionFactory::class` on the streams and tag reads that should use the tenant connection.
2. Register the connection that is the default one now under a name of its own instead, and name it in everything that
   is to stay there (the table below):

   | Application | Registration |
   |---|---|
   | EcotoneLite | a service `'shared_connection' => new DbalConnectionFactory($dsn)` |
   | Symfony | `SymfonyConnectionReference::createForConnection($connectionName, 'shared_connection')`, with Doctrine ORM `createForManagerRegistry($connectionName, referenceName: 'shared_connection')` |
   | Laravel | `LaravelConnectionReference::create($connectionName, 'shared_connection')` |
   | Tempest | `TempestConnectionReference::create($configTag, 'shared_connection')` |

3. Run `ecotone:migration:database:setup --initialize` once; it covers every tenant, without `--header`. Then run
   `ecotone:projection:init <name>` and `ecotone:projection:rebuild <name>` once for each tenant, with
   `--header=tenant:<tenant>`, for each projection over the events of the tenants. Partitioned projections need the
   rebuild too: their positions do not move to the new connection.

What Ecotone keeps on the default connection moves to the database of each tenant with it, where it starts empty,
unless it names the other connection:

| What | Stays in the shared database with |
|---|---|
| document store, and the consumer positions kept in it | `DbalConfiguration::withDocumentStore(connectionReference: 'shared_connection')` |
| dead letter | `DbalConfiguration::withDeadLetter(true, 'shared_connection')` |
| deduplication | `DbalConfiguration::withDeduplication(connectionReference: 'shared_connection')` |
| DBAL channels and publishers | `DbalBackedMessageChannelBuilder::create('orders', 'shared_connection')`, `DbalMessagePublisherConfiguration::create(..., connectionReference: 'shared_connection')` |
| Doctrine ORM repositories | `DbalConfiguration::withDoctrineORMRepositories(true, connectionReferenceName: 'shared_connection')` |
| `#[DbalQuery]`, `#[DbalWrite]`, `#[CurrentConnection]` | the connection name as the argument of the attribute |
| a `#[Stream]` that is not split by tenant | `#[Stream('name', connectionReferenceName: 'shared_connection')]` |
| gathered messages, traces and trackings of Pulse, keys of data subjects | `'shared_connection'` as the first name in `withDefaultConnectionReferenceNames()`, as below |

Transactions are opened on the default connection, so after the change what a handler writes to `shared_connection` is
outside the transaction of its message. Name both connections to have one on each. The dead letter and deduplication
then need their connection named:

```php
DbalConfiguration::createWithDefaults()
    ->withDefaultConnectionReferenceNames(['shared_connection', DbalConnectionReference::DEFAULT])
    ->withDocumentStore(connectionReference: 'shared_connection')
    ->withDeadLetter(true, 'shared_connection')
    ->withDeduplication(connectionReference: 'shared_connection');
```

A message without the tenant header now fails ("Lack of context about tenant"), also when its handler uses the shared
database only, because its transaction is opened on the connection of a tenant too. Send such messages with the header.
`MultiTenantConfiguration::createWithDefaultConnection()` helps only for a handler with `#[WithoutDatabaseTransaction]`.

Two things stay behind in the shared database, and Ecotone does not remove them: the rows of these projections in
`ecotone_projection_state`, and the tables a projection created there for itself. Delete them when nothing reads them
any more. A projection that goes on writing to one table for all tenants must remove only the rows of the active tenant
in its `#[ProjectionReset]`, because the rebuild runs once in every tenant.

Two readers run on a poller, which has no tenant. A `#[Polling]` projection over the events of tenants runs only when it
is triggered with a tenant, such as by `ecotone:projection:backfill <name> --header=tenant:<tenant>`; without
`#[Polling]` the events of each tenant run it. An `EventStreamingChannelAdapter` cannot read events that are split by
tenant: store the events it is to send on a connection that is not multi-tenant.

### A stream is configured once, with `StreamConfiguration`

A stream is in one table of one database, but two attributes could say two different things about it, and the last one
won without an error. `StreamConfiguration`, returned from a `#[ServiceContext]` method, is the one place now:

```php
#[ServiceContext]
public function streams(): array
{
    return [
        StreamConfiguration::forDefault('events_connection', 'shop_events'),    // ecotone_event_stream: connection and table
        StreamConfiguration::create('orders')->withConnection('orders_connection'),
        StreamConfiguration::createdByEcotone1('App\Domain\Invoice'),           // the table _<sha1> of Ecotone 1.x
    ];
}
```

**Who has to check before the first start:** an application whose event store is on another connection than the default one
and that has a `#[Stream]` without a connection. Such a stream was on the **default** connection; now it is on the
connection of the **default stream**. Ecotone tells it in three places: `ecotone:migration:database:setup` lists these
streams, it refuses to create an empty table for a stream whose table is on the default connection (error code 40542), and the
error of a missing stream table names `StreamConfiguration`. **None of them reaches an application that creates its tables
by hand and has a table of that name on both connections: it reads the other table without an error.** So, for each
`#[Stream]` and `#[EmitToStream]` without a connection, look which of the two connections has the events
(`SELECT COUNT(*) FROM <stream>` on both), and configure the stream there before the first start:
`StreamConfiguration::create('<stream>')->withConnection('<connection>')`.

| Before | Now | Who still sets it |
|---|---|---|
| `#[Stream('orders', connectionReferenceName: 'orders_connection')]`, the same on `#[EmitToStream]` | `#[Stream('orders')]` and `StreamConfiguration::create('orders')->withConnection('orders_connection')` | is refused at bootstrap (40541) |
| `#[Stream(legacyStreamName: 'App\Order')]`, the same on `#[EmitToStream]` | `#[Stream('App\Order')]` and `StreamConfiguration::createdByEcotone1('App\Order')` | is refused at bootstrap (40541) |
| `EventSourcingConfiguration::create('events_connection')` | `StreamConfiguration::forDefault('events_connection')` | is refused at bootstrap (40539) |
| `EventSourcingConfiguration::withDefaultEventStreamTableName('shop_events')` | `StreamConfiguration::forDefault(tableName: 'shop_events')` | is refused at bootstrap (40552) |

Two different streams targeting one table on the same connection are refused at startup (40548), because either would
read the other's events. Give the default stream a distinct table with `StreamConfiguration::forDefault(tableName: 'shop_events')`
or choose another connection for the named stream. The same table name on two different connections is supported.
A 1.x stream on the default stream connection can still be read by its original name and its hashed table name.
Declare the original name with `StreamConfiguration::createdByEcotone1()` and leave the hashed name without a
separate configuration.

If the 1.x stream lives on another connection, such as `sales`, use its original name for every reader and writer
and configure it with `StreamConfiguration::createdByEcotone1('App\Order')->withConnection('sales')`. A bare hash
would read from the default stream connection, and configuring the hash on `sales` as a second stream triggers 40548.
Before resuming projections, check both databases for events and check the stream names in stored projection positions.
If a position under the hash cannot be reused under the original name, rebuild that projection from the verified history.

Each refusal shows the configuration to write, with the values found. Two configurations of one stream are refused
(40537), and so is the default stream configured by its name (40538). A configuration declares its stream, so a stream that
only `EventStore::appendTo()` names needs no `#[Stream]` beside it.
**How to adapt:** replace what the table names. An empty default table name is refused with 40549. Everything `EventSourcingConfiguration` decided with its connection follows
`StreamConfiguration::forDefault()`: every stream without a connection of its own, and the counters of state-based
aggregates. An application with every stream on the default connection, in its own table, changes nothing.

**Update error handlers and monitoring.**
For `#[Stream]` without a name (40503) or with an empty name (40504), catch `ConfigurationException` in place of
`InvalidArgumentException`. Remove references to these retired cases of `DbalEventSourcingErrorCode`:

- `LegacyStreamRenamed` (40510) and `EmitToStreamNamingTwoStreams` (40528). An obsolete attribute setting now gives
  40541. Keep the 1.x stream name and use `StreamConfiguration::createdByEcotone1()` for its table.
- `EmittedStreamDeclaredInTwoPlaces` (40532) and `EmitToDefaultStreamStoredElsewhere` (40534). Several writers can
  name the same stream. A duplicate configuration gives 40537. Configuring the reserved default name with
  `create()` gives 40538. Use `forDefault()` instead.

### The event store has one name

**Before:** `EventSourcingConfiguration::create(eventStoreReferenceName: 'orders_store')` registered the event store under a
name of its own, and `#[FromStream]`, `#[FromAggregateStream]` and `#[FromTaggedStream]` took an `eventStoreReferenceName`.
The attributes did not follow it: a projection naming another event store read the events of the default one, or none,
without an error.
**Now:** there is one event store, always injected as `Ecotone\Api\EventSourcing\EventStore`, and every projection reads it.
Naming one is refused at bootstrap, also by position: with error code 40550 on an attribute, 40551 on the configuration.
**How to adapt:** remove the argument. An application that injects its event store under its own name injects `EventStore`,
or gives it an alias in its own container. A stream that is to be stored elsewhere gets a `StreamConfiguration` (above).
Batches of a backfill or a rebuild queued before the upgrade run as before.

### The tag tables are set up on the connection of every stream

**Before:** `ecotone:migration:database:setup` and `$ecotone->setupDatabaseTables()` created `ecotone_tagged_events` and
`ecotone_tag_versions` on one connection only. A tagged event of a stream on another connection failed with a missing-table
error, unless the application had created the two tables there itself.
**Now:** with Dynamic Consistency Boundary enabled, the setup creates them on the connection of every stream, the
missing-table error names the connection, and `ecotone:event-store:verify-schema` checks each. With one connection
nothing changes.
**How to adapt:** with streams on several connections, run `ecotone:migration:database:setup --initialize` after the
upgrade; tables that already exist are kept. Ecotone does not drop tag tables on a connection no stream is on.

For missing tag tables on a secondary connection, replace checks for `TaggedEventOnOtherConnectionThanEventStore`
(40535) with `TagTablesMissing` (40521). Run setup on the connection the error names.

**Review deletion scripts before running them.** `ecotone:migration:database:delete --feature=event_tags --force`
now drops both tag tables on every registered stream connection, including tables created manually. Preview the
command without `--force` and restrict it with `--connection=<connection>` before deleting anything.

### A read by tag names the connection it reads

Tags are counted on each connection on its own. `#[FromTaggedStream('customer')]` and
`EventStore::loadByCriteria(EventCriteria::tag('customer', $id))` read the connection of the default stream, and did not see
an event with the tag in a stream of another connection. **Now** both can name it:

```php
#[FromTaggedStream('customer', connection: 'orders_connection')]

$eventStore->loadByCriteria(EventCriteria::tag('customer', $id)->onConnection('orders_connection'));
```

A connection no stream is on is refused: at bootstrap for a projection, at the load for criteria (error code 40540). Criteria
combined with `or()` keep the connection each of them names, and reaching over two connections is refused as before (40039).
**A read that names none raises no error when its tag also lies on another connection.** The set-up command names every
projection that reads so while streams are on several connections; for criteria, check the calls of `loadByCriteria()`.
**How to adapt:** nothing with one connection. Otherwise name the connection in each read by tag. A projection moved to another
connection this way has read other events until then: rebuild it. The in-memory event store of a flow test keeps the tags of each connection
apart in the same way.

### A decision reads its tags on the connection of the stream it appends to

This concerns only applications with `DynamicConsistencyBoundaryConfiguration` and a stream on another connection
than the default stream, or a decision handler appending to a stream created by Ecotone 1.x. Otherwise nothing changes.

**Before:** decision models, `#[DecisionBoundary]` criteria and `#[Fetch]`ed aggregates were always read on the
connection of the event store, while the append checked them on the connection of the handler's stream. A handler
appending to another connection decided on no events: its first decision passed and every later one failed with
`DecisionModelConcurrencyException`. A decision that fetched an aggregate stored on another connection was committed
although that aggregate had changed meanwhile. An `AppendCondition` read on one connection was accepted by an append on
another, where it guarded nothing.
**Now:** everything a handler decides on is read on the connection of the stream it appends to: the `#[Stream]` of its
method, else of its class or aggregate, else the default stream. A query handler reads its decision models on the
connection of the `#[Stream]` its method or class declares, else on the connection of the event store.
`EventStore::loadByCriteria(EventCriteria::aggregate(...))` reads on the connection where the saves of that aggregate are
counted: the connection of its stream, or the connection of the event store for a state-based aggregate. What reaches
over two connections is refused:

| Refused | When | Error code |
|---|---|---|
| a handler fetching an aggregate whose saves are counted on another connection than it appends on | at bootstrap | 41052 |
| criteria of a `#[DecisionBoundary]` or of `loadByCriteria()` that reach over two connections | at the load | 40039 |
| an append guarded by an `AppendCondition` read on another connection, or joining two conditions of two connections | at the append, at `mergeWith()` | 40041 |

The in-memory event store of a flow test refuses the same.
**How to adapt:** use one stream connection for everything a decision reads and writes, or split the decision into two
separate handlers, one for each connection. Two reference names of one database count as two connections: use one of
them for all streams of a decision. Changing the connection of a stream in `StreamConfiguration` leaves the events it already
holds on the old connection: move them first, otherwise the next decision reads an empty history. A handler that declares a `#[Stream]` on another connection, but until now only read
tags of the event store's connection, reads beside its own stream now: drop the `#[Stream]` if it appends nothing there. A query handler in a class or
aggregate whose `#[Stream]` serves its command handlers cannot drop it: move the query handler to a class without
`#[Stream]`, and it reads on the connection of the event store as before.
An installation without tag tables on that connection runs the setup, which creates them on the connection of every
stream.

**A decision handler whose stream was created by Ecotone 1.x** is affected on one connection too.
**Before:** a service handler with a decision model or a `#[DecisionBoundary]` appended to the table name of that stream.
On another connection than the event store's this was refused (error code 40513), and on the event store's connection an
event without an aggregate was stored although a projection with `#[Partitioned]` or `#[FromAggregateStream]` reads the
stream and never sees it.
**Now:** it appends to the declared name. The table is the same, and the append meets every check of that stream: an event
without an aggregate is refused when such a projection reads the stream.
**How to adapt:** read such a stream with a global projection (`#[FromStream]` without `#[Partitioned]`), or append those
events to a stream no such projection reads.

Snapshots of a decision model stay valid. On another connection than the event store's the document id starts with
`connection=<reference name>&`, so two connections never share a snapshot.

### A stream declared on a handler method gets its table from the database setup

**Before:** `#[Stream('name')]` on a handler method routed its events to that stream, but only a `#[Stream]` on a
class declared the stream, so `ecotone:migration:database:setup` created no table for it and the append was refused.
**Now:** a method-level `#[Stream]` declares the stream too. **How to adapt:** nothing; run the database setup.

### The in-memory event store exists only in a flow test

**Before:** `EventSourcingConfiguration::createInMemory()` kept events in memory in any application, a flow test or
not, whatever connection it had.
**Now:** `createInMemory()` and `isInMemory()` are removed. Events are kept in memory in one place: a flow test
(`EcotoneLite::bootstrapFlowTesting()`) that is given no database connection. An application booted with
`EcotoneLite::bootstrap()` or a framework integration stores its events in the database.
**How to adapt:** in a flow test drop `EventSourcingConfiguration::createInMemory()` and give the test no connection
(§15). An application that ran on the in-memory event store outside a flow test needs a database connection and
`ecotone:migration:database:setup`.

### In a flow test, an in-memory projection reads only the streams it declares, in time order

**Before:** with events kept in memory, a global projection received the events of every stream, declared or not, one
stream after another. Its position was one number over all of them, so an event appended to one stream could make the
projection skip or repeat events of another, and a projection that linked an event it also handles received it back
without end.
**Now:** it reads as it does on a database. It receives only the events of the streams it declares, filtered by the
aggregate type and the event names it handles, keeps one position for each stream, and receives the events of several
streams in the order of their timestamps. Events with the same timestamp come first from the streams named by
`#[FromStream]`, then from those named by `#[FromAggregateStream]`, each group in the order it is declared.
**How to adapt:** only flow tests are affected.
- A projection that no longer receives an event does not declare the stream the event is in. Add
  `#[FromStream('<name>')]` or `#[FromAggregateStream(<Aggregate>::class)]` to the projection, or seed the stream it
  declares: `withEvents()` appends to the default stream `ecotone_event_stream`, `withEventStream('<name>', $events)`
  to the one you name.
- For a projection declaring `#[FromAggregateStream]`, or `#[FromStream]` with an `aggregateType`, seed events with
  `withEventsFor()`, or give them the `MessageHeaders::EVENT_AGGREGATE_TYPE` header.
- A test asserting the order of events from several streams expects them in time order. Set the time of the seeded
  events with `at:`, or with the `MessageHeaders::TIMESTAMP` header.

### A global projection on a database builds the class of the stored event

**Before:** a global projection on a database gave its handlers the stored array and built an object only from the
type of the parameter. A handler typed `object` failed, and so did one typed `?OrderPlaced` or
`OrderPlaced|OrderCancelled` with the JMS converter. The union failed with converters of the application too. In
memory and in a partitioned projection the same handlers worked. A handler typed `OrderPlaced|array` received the array.
**Now:** the class of the stored event is built whenever the parameter can take it, as in memory and in a partitioned
projection. `OrderPlaced|array` receives `OrderPlaced` when a converter from the array to it exists.
Everything on such a handler sees what the handler gets. When it is typed `object`, a nullable event, a union, an
interface or a parent class of the event, its interceptors and the expressions of its other parameters receive the
object as the payload, no longer the stored array. A handler typed exactly as its event (`OrderPlaced $event`) is not
concerned: its interceptors and expressions keep the stored array.
**How to adapt:** nothing, unless something on such a handler, in a global projection on a database, reads the array:

- An interceptor: type its parameter as the handler types the event, `?OrderPlaced $event` in place of `array $event`.
- An expression: read the property, `#[Payload(expression: 'payload.orderId')]` in place of `payload['orderId']`.
- To keep the array everywhere, the handler included, type the handler `array` and name the event,
  `#[EventHandler('<event name>')]`.

### An event that is in no partition of a partitioned projection no longer fails its publisher (Enterprise)

**Before:** an event-driven `#[Partitioned]` projection ran for every published event its handlers accept, and took the
partition from the headers an aggregate gives its events. An event published by a service has none of them, so
publishing it failed with `Header with name _stream_name does not exists`. An event of an aggregate the projection does
not read failed on a database too. A handler typed `object` accepts every event, so it failed for all of these.
**Now:** the projection does not run for an event that names no stream and no aggregate, or that belongs to a stream or
an aggregate type the projection does not declare. An event that has only some of these headers still fails.
A projection that a `#[StreamSource]` of the application reads still runs for an event of any stream and aggregate type,
with the partition of that event: what it declares says nothing about what such a source reads. Only an event with none
of these headers does not start it either.
**How to adapt:** nothing.

### Every handler of a projection that fits an event is called

**Before:** a projection called one handler for one event. When two of its handlers fitted the same event, such as one
typed `OrderPlaced` and one typed `object`, an interface or a parent class, the projection failed with
`Expected only one endpoint to route, but got more`.
**Now:** each handler that fits is called once, from the most exact one to the widest:

1. the handler of the event's own class or name;
2. of a concrete parent class, the nearest first;
3. of an interface or an abstract class;
4. of `object`, or of `*`.

A handler of a union stands where the member closest to the event stands. `#[Priority]`, then the order of declaration,
decides only between handlers of the third group, and between those of the fourth. Unlike on the event bus, it never
moves a handler before a more exact one. Each handler receives the `#[ProjectionState]` the one before it returned, and
a handler that returns nothing leaves it as it is.
**How to adapt:** nothing for a projection that works today. Two handlers for the event itself, or for the same type,
are still refused, and the message now names them. The refusal comes when the projection handles the first such event.
Only an event-driven projection with two handlers of the same parameter type is refused already at bootstrap. When two
handlers must not both count an event, narrow the type of the wider one or remove one of them.

### A projection handler typed on an interface or an abstract class receives the events of that type

**Before:** a projection handler typed on an interface or an abstract class received nothing from a database. The
projection asked the event store for events of that name only, and no event is stored under the name of an interface.
**Now:** it receives every event of that type, in memory and on every database. One such handler makes the projection
read each event of its streams. An event that no handler fits is skipped without building its class, also when its
stored name belongs to no class of the application, and the position moves past it.
**How to adapt:**

- Such a handler was silent on a database and now runs. It starts from where the position of the projection stands, so
  the events passed over before are handled only after `ecotone:projection:rebuild`, a backfill of the deleted
  projection, or a reset.
- To keep the filter in the query, type the handler on the concrete events or on a union of them
  (`OrderPlaced|OrderShipped`). Measured on PostgreSQL with 50,000 events of which 100 match: a global projection took
  0.3 s with the filter and 0.4 s without it. A partitioned projection whose 50,000 events are all in one partition took
  0.03 s with the filter and 0.9 s without it.
- When the projection reads its stream with an aggregate type, a database now refuses to append any event without an
  aggregate to that stream, as it does for a handler typed `object`. That is a `#[Partitioned]` projection by aggregate,
  a global one with `#[FromAggregateStream]`, and one with `#[FromStream]` that names an `aggregateType`. Append such an
  event to a stream of its own, or type the handler on concrete events.

### A projection handler typed on a parent class receives the event classes that extend it

**Before:** a projection handler typed on a class that is not abstract received the events of that class, and nothing
of the classes extending it.
**Now:** it also receives the events of each class extending it that the application knows: a class Ecotone scans, or
one an `#[Apply]` method or an `#[EventHandler]` takes. The projection still asks the event store for these events only.
**How to adapt:**

- A stored event whose class extends the parent and is unknown to the application is left out. To receive it, name that
  event in a union (`OrderChanged|OrderCancelled`), or type the handler on an interface the events implement.
- A flow test scans only the classes in `classesToResolve`. List there each extending class the test stores, unless a
  handler or an `#[Apply]` method of a listed class takes it.
- Events passed over before are handled after a rebuild, as in the entry above.
- A projection that must handle the parent alone has to leave the others out in the handler.
- When the projection reads its stream with an aggregate type (`#[Partitioned]` by aggregate, `#[FromAggregateStream]`,
  or `#[FromStream]` with an `aggregateType`), a database now refuses to append an event of an extending class without
  an aggregate to that stream, as it did for the parent. Append such an event to a stream of its own.

### A projection must not handle an event it writes itself

An event a projection emits or links is published at once. When one of its own handlers takes that event, the
projection starts inside its own run, before its position is stored: it handles the same event again, writes again and
starts again, without end, until the process dies at its memory limit. That is a fatal error, so no `catch` sees it. It
makes no difference which stream the event goes to, or whether the projection is `#[Partitioned]`.

**Before:** a handler typed on an interface or a parent class did not receive the events of that type from a database,
and a global projection with a handler typed `object` failed there.
**Now:** both receive them, so two projections can run into this that did not before: a global one with a handler typed
`object` that writes any event, and one with a handler typed on an interface or a parent class that writes an event of
that type.
**How to adapt:** type the handlers on the concrete events the projection reads, or write the event from a handler
outside the projection with `EventStreamEmitter::linkTo()`. Marking the projection `#[Asynchronous]` or `#[Polling]`
also keeps it from running inside itself. When such a projection reads the stream it writes to and writes a new event
for each one it handles, it still goes on without end, one event after the other.


### Data protection: encrypted values name their key, data subjects can be forgotten, and the JMS converter is optional (Enterprise, `ecotone/data-protection`)

**Before:** a `#[Sensitive]` field was stored as a bare hex string (AES-256-CTR with an HMAC) that did not say which
key encrypted it. Replacing the key of a class or a channel made everything already stored or queued unreadable, a
value without encryption (written before protection was switched on, or sent by a service not yet protecting the
channel) failed to decrypt, and a key that `#[WithEncryptionKey]` or `ChannelProtectionConfiguration` named without it
being configured silently fell back to the default key. The module required `ecotone/jms-converter`, a class marked
`#[Sensitive]` could not also mark its properties, a marked class nested in another message was left unencrypted, and
a payload logged by `#[LogBefore]`, `#[LogAfter]` or `#[LogError]` was written to the log encrypted.

**Now:**

- **Stored format.** An encrypted value is `ecotone:enc:v1:<key name>:<salt and nonce>:<ciphertext and tag>`, each part
  base64url, AES-256-GCM with a key derived per value, and it is decrypted with the key it names. A value without that
  prefix is read as it is, so protection is switched on over plaintext already stored or queued. A value in the
  Ecotone 1 format is always decrypted, there is nothing to switch on: a field with the key its class names in
  `#[WithEncryptionKey]`, a payload or header of a protected channel with the key its `ChannelProtectionConfiguration`
  names, and otherwise with the backward compatibility key below. A wrong key fails with a message naming the key
  tried and where it is chosen. Nothing is rewritten: values are written in the new format from the first deploy
  on, also a value that itself starts with `ecotone:enc:v1:`.
- **Backward compatibility key for 1.x.** `DataProtectionConfiguration::withBackwardCompatibilityKeyFor1x('2025')` only
  chooses the key for those Ecotone 1 values whose class or channel names none; it does not switch on reading them.
  Without it they are read with the key passed to `create()`, not with the default key, so rotating the default does
  not break them. It is needed when the default of 1.x was a later `withKey(..., asDefault: true)`. With
  `createWithKeysFrom()` there is no key passed to `create()` and the service's current default key is used, so set it
  before rotating that default.
- **Rotation.** `DataProtectionConfiguration::create('2026', $old)->withKey('2027', $new, asDefault: true)` encrypts
  new values with `2027` and keeps reading those naming `2026`. A value naming a key that is no longer configured
  fails with a message naming the key; a class, a channel or `withBackwardCompatibilityKeyFor1x()` naming a key that is not
  configured is refused at bootstrap.
- **Keys from a service.** `DataProtectionConfiguration::createWithKeysFrom(MyVault::class)` takes the keys from a
  service implementing `Ecotone\Api\DataProtection\EncryptionKeys` (`defaultKeyName()`, `key(string $name)`), asked on
  every encryption and decryption, so keys stay out of the compiled container and the default key is rotated without
  a deploy. A service that is not registered is refused at bootstrap.
- **Protected channels.** A message that is already on a protected channel in plaintext is handled.
  `ChannelProtectionConfiguration::withRequiredEncryption()` refuses a plaintext payload or sensitive header instead,
  for the moment every sender protects the channel. A `ChannelProtectionConfiguration` on a channel that does not
  serialize its messages itself (a dynamic, coroutine or Symfony Messenger channel) had no effect and is now refused
  at bootstrap. A Symfony Messenger channel leaves serialization to its Symfony transport, so `#[Sensitive]` and
  `#[DataSubjectId]` are not applied to what is sent through it. An asynchronous handler taking a class with
  sensitive fields from such a channel, directly or through a dynamic or combined channel leading to it, is refused
  at bootstrap; an object with sensitive fields reaching it by any other route (an asynchronous bus, the distributed
  bus, a dynamic channel choosing its target while it runs) is refused when it is sent. A payload sent as an array
  or an already serialized string is not recognised there. A dynamic channel holding a Symfony Messenger channel as
  an internal channel under another name than its own is refused at bootstrap once a class has sensitive fields;
  one created with `createWithSendOnlyStrategy()` boots and refuses such an object when it is sent.
- **Without the JMS converter.** `ecotone/jms-converter` is a suggestion. A `#[Sensitive]` class serialized as JSON or
  XML, by any converter, has its marked fields encrypted; one serialized in a format without fields, as PHP
  serialization is, is encrypted as a whole. A protected channel needs no serializer.
- **Markers.** A class marked `#[Sensitive]` may mark its properties too (to name the serialized field or give a
  replacement). A property holding an object, or a collection of objects, of a class with `#[Sensitive]` properties
  has those encrypted where they sit, also when the class holding it has no marker of its own, as long as a handler
  of the application takes that class (a command, event or query handler, or an `#[Apply]` method) or it is held by
  such a class, also one that holds itself. A class no handler of the service names, such as an event it only
  publishes for other services or one its handler takes by an interface or a parent class, is protected by marking
  it, or the property holding the object, `#[Sensitive]`. A collection is found by the element
  class its docblock names, on the property or on the constructor of a promoted property (`Address[]`, `list<Address>`,
  `array<string, Address>`, `Collection<int, Address>`, `Collection|Address[]`); an `array` that names none, and a
  docblock in any other form (an array shape, `@phpstan-var`, a type written over several lines, a constructor
  docblock for a property that is not promoted), is not looked into: mark that property `#[Sensitive]`, or, when
  the class has a data subject, document it in one of the forms above, as `#[Sensitive]` on the property would
  encrypt it with the shared key and forgetting the subject would leave it readable. A property holding a
  class with a data subject or an array, directly or as the elements of a collection, is refused at bootstrap. A collection of such objects is encrypted in JSON; in XML
  it is refused when the message is sent, naming JSON or `#[Sensitive]` on the property as the ways out. A property
  that can hold more than one class, one of them with sensitive fields, is refused at bootstrap: a union of classes
  or of collections, an interface or parent class of a marked class, and a collection of collections. Mark it
  `#[Sensitive]`, or type it with that one class. A class and a scalar (`Address|string`) is fine. A `#[Sensitive]`
  property holding an object with a `#[DataSubjectId]` of its own is refused too, as forgetting that subject would
  leave it readable. A `null` in a sensitive field is stored as `null`, in XML too. Fields are encrypted when an object of the class is serialized: a command
  sent by routing key as an array or an already serialized string is not, so protect its channel with
  `ChannelProtectionConfiguration`.
- **Data subjects.** `#[DataSubjectId]` on one property of a message class names the person its data is about. The
  `#[Sensitive]` fields of that class, and of nested objects without a data subject of their own, are then encrypted
  with a key kept per subject. `Ecotone\Api\DataProtection\DataSubjects::forget($subjectId)`, or
  `ecotone:data-protection:forget-subject <subjectId>`, deletes that key: every value 2.0 encrypted for the subject, in
  the event store, on a queue or in the dead letter, reads from then on as the `replacement` given in
  `#[Sensitive(replacement: 'unknown')]`, or `null`, and what is recorded for the subject afterwards is stored
  unreadable. **Values written by 1.x are not covered:** they are encrypted with the shared key, so they stay readable
  after `forget()`. Do not count on it alone for an erasure request (GDPR) of a subject with data from 1.x. The subject
  id itself is never encrypted: it is stored as the `#[DataSubjectId]` property and, only base64url encoded, in every
  encrypted value (`subject:<id>`), and stays readable after `forget()`. Use a neutral id such as a UUID, not an e-mail
  address. Refused at bootstrap: two `#[DataSubjectId]` in one class, one that is also `#[Sensitive]`, a data
  subject class with no sensitive field, a sensitive field of a data subject that is not nullable and has no
  replacement, a replacement that fits no type of its scalar property, a replacement on a class marked as a whole,
  and `#[DataSubjectId]` without a `DataProtectionConfiguration`. A message holding a data subject, its own or of a
  nested object, is refused when it is sent in a format without fields, and so is one whose data subject id is empty.
  A class with both `#[WithEncryptionKey]` and `#[DataSubjectId]` reads its Ecotone 1 values with the named key and
  encrypts new ones with the subject's key.
- **Where subject keys are kept.** Outside flow testing in the table `ecotone_data_subject_keys` (`ecotone/dbal`),
  each key wrapped with the default encryption key; a class marking `#[DataSubjectId]` without `ecotone/dbal` enabled
  is refused at bootstrap. In `EcotoneLite::bootstrapFlowTesting()` the keys are kept in the
  database the test was given a connection to, and in memory when it was given none. Two processes
  creating the key of one subject at the same moment: the loser throws `ConcurrencyException`, which the command bus
  and asynchronous endpoints retry in their database transaction; a sender without one is told to send again. Subject
  ids are compared case sensitively on every engine. With multi-tenancy the keys are kept, and forgotten, per tenant.
  A value of a subject who was not forgotten and whose key is not stored is refused, not read as forgotten: the
  application reads another database than the sender wrote to.
- **Logs.** A logged payload shows `[sensitive]` in place of every `#[Sensitive]` field and keeps its other fields; a
  payload without fields is logged as `[sensitive <class>]`.

`DataProtectionConfiguration::keyName()` is replaced by `keyNamed()`, which refuses an unknown name;
`DataProtectionConfiguration::$defaultKey` is `null` when the keys come from a service;
`ChannelProtectionConfiguration` is `final` and its `create()` takes `$isPayloadSensitive` as a `bool`; a `Key` of
the wrong length throws `BadFormatException`.

```php
final class CustomerRegistered
{
    public function __construct(
        #[DataSubjectId] public string $customerId,
        #[Sensitive(replacement: 'unknown')] public string $email,
        #[Sensitive] public ?string $phone,
        public string $country,
    ) {
    }
}
```

**How to adapt:** values encrypted by Ecotone 1 keep decrypting as long as their key stays configured under the name
it had; if the default key of 1.x was not the first one passed to `DataProtectionConfiguration::create()`, name it with
`withBackwardCompatibilityKeyFor1x()`. If a `#[WithEncryptionKey]` or a `ChannelProtectionConfiguration` names a key that was
never configured, 1.x encrypted with the default key: remove the name, or configure that old default key (not a new
one) under the name, for as long as Ecotone 1 values are stored or queued. If your application uses
`ecotone/jms-converter` and got it only through `ecotone/data-protection`, run `composer require
ecotone/jms-converter` before upgrading. If a `ChannelProtectionConfiguration` names a dynamic, coroutine or
Symfony Messenger channel, what that channel holds was never encrypted: remove the configuration, and protect the
channels a dynamic channel sends to. A message class with `#[Sensitive]` or `#[DataSubjectId]`
handled on a Symfony Messenger channel no longer boots: while still on 1.x, move its handlers to a channel Ecotone
serializes (DBAL, AMQP, SQS, Redis, Kafka, a Laravel queue) and consume what is left on the Messenger channel, then
upgrade. Keeping it on Messenger means removing the markers, which ends its protection in the event store and on
every other channel as well. Every service reading a protected channel or stream has to run 2.0 before one of them
writes the new format, as 1.x cannot read it: a 1.x consumer refuses such a value with
`WrongKeyOrModifiedCiphertextException: Ciphertext has invalid hex encoding.`, and a message it refused is replayed from the
dead letter once that consumer runs 2.0. For the same reason there is no plain rollback to 1.x once 2.0 has written
encrypted values: 1.x needs the database backup from before the upgrade, and cannot handle the messages 2.0 has queued
on a broker meanwhile. A consumer outside Ecotone that decrypted the hex format has to read the
new one. When a class starts using `#[DataSubjectId]`, create the table before the first message:
`ecotone:migration:database:setup --initialize --feature=data_subject_keys`, or `--sql` for your own migrations, and
give the key store's backups a retention period, as a restored key makes a forgotten subject readable again. Log
processing that relied on encrypted values in logged payloads finds `[sensitive]` there instead.

### Every Ecotone exception carries its own code, grouped by its first two digits

**Before:** An exception class had one code. Several classes shared a code (`MessageHandlingException`,
`ConcurrencyException` and the Eloquent exceptions were all 205), some had none, and every configuration mistake was
104, so `getCode()` and the `exception-code` header of a failed message could not tell which failure happened.

**Now:** Each failure Ecotone raises has its own five-digit code, returned by `getCode()` and carried in the
`exception-code` header. The first two digits name the group:

| Prefix | Group | Prefix | Group |
|---|---|---|---|
| 10 | Messaging system wiring | 50 | Database connections, transactions, tables, multi-tenancy |
| 11 | Handler attributes | 51 | Dead letter and deduplication |
| 12 | Licensing | 52 | Data protection |
| 20 | Messaging runtime | 60, 61, 62, 63 | RabbitMQ, Kafka, SQS, Redis |
| 21 | Handler invocation, gateways, routing, expressions | 70, 71, 72 | Laravel, Symfony, Tempest |
| 22 | Conversion | 80 | Ecotone Pulse |
| 30 | Aggregates, sagas, repositories | 81 | Tracing |
| 31 | Distributed bus | 82 | Message flow, console, MCP |
| 32 | Composable units | 83 | Test support |
| 40 | Event store and event tags | | |
| 41 | Decision models | | |
| 42 | Projections | | |

The codes are the cases of the `*ErrorCode` enums under each package's `Api/ErrorCode/`
(`Ecotone\Api\ErrorCode\HandlerAttributeErrorCode::SplitterHandlerWithoutOutputChannel`,
`Ecotone\Api\Dbal\ErrorCode\DatabaseErrorCode::MissingTable`), and `exception-codes.csv` in the repository lists every
code with its case. A released code keeps its meaning. `MessagingException::errorCode()` returns the case. A code
outside 10000–99999 is not an Ecotone failure: the exception of your handler, of PHP or of a library keeps its own
class and code.

**How to adapt:**

- **Code that compares `getCode()` or the `exception-code` header with a 1.x value** (1, 2, 100–108, 150, 200–207, 300,
  400, 999, 1000–1003, 2000, 2001, 10000): compare with the enum case instead, for example
  `$exception->getCode() === ModellingErrorCode::AggregateNotFound->value` (30013, was 1000). The constants on
  `MessagingException` (`CONFIGURATION_EXCEPTION`, `MESSAGE_HANDLING_EXCEPTION`, ...) and
  `AggregateNotFoundException::AGGREGATE_NOT_FOUND_EXCEPTION` are removed.
- **A gateway that receives an error message as its reply** throws `MessageHandlingException` with
  `HandlerErrorCode::GatewayReplyIsErrorMessage`; it no longer copies the code of the original exception.
- **A concurrent append refused by the event store** throws `ConcurrencyException` with an Ecotone code; it no longer
  carries the database driver's code. The driver exception is the previous exception.
- **Code that creates an Ecotone exception itself** passes a case: `X::create($message, $code)`,
  `X::createWithFailedMessage($message, code: $code, failedMessage: $failedMessage)`,
  `X::createFromPreviousException($message, code: $code, throwable: $previous)`: the code moved in front of the failed
  message and of the previous exception. `AggregateNotFoundException` and `RejectMessageException`, which an
  application throws, need no code: `throw AggregateNotFoundException::create('...')` and
  `throw new RejectMessageException('...')` keep working. The second argument of `RejectMessageException` is the
  previous exception, no longer an `int` code.
- **Your own subclass of `MessagingException`** no longer overrides `errorCode()`, which was a static method returning
  an `int` and is now an instance method returning the case: remove the override and pass a case of your own
  int-backed enum implementing `Ecotone\Api\ErrorCode\ErrorCode` where the exception is created. Use values outside
  10000–99999 so they cannot meet an Ecotone code. `MessagingException::fromOtherException()` is removed.
- **`catch` blocks for PHP's own exception classes** no longer match the failures below, which are now Ecotone exceptions
  (`Ecotone\Messaging\MessagingException` or one of its subclasses). The list names the failures an application is
  likely to catch; every Ecotone-written failure that threw a PHP exception in 1.x is converted, so catch
  `MessagingException`, or compare the code, where you caught a PHP class for an Ecotone failure.
  - PHP `InvalidArgumentException`: an unknown projection name, a projection batch size below 1, `EventCriteria`
    misuse, moving the test clock backwards, a missing table manager in the database setup commands, an unknown
    channel in `ecotone:migration:channel:*`, a missing configuration variable, an unsupported DBAL fetch mode, a
    routing key that is missing or not a string, more than one handler resolved for one route, `#[Fetch]` of an
    aggregate with several identifiers, an undefined RabbitMQ queue, a generic type that is not a collection, a
    missing class or method attribute, a reference missing from the container, the in-memory test converter's
    "lack of converter", and `Ecotone\AnnotationFinder\ConfigurationException`, which now extends
    `Ecotone\Messaging\Config\ConfigurationException`.
  - PHP `RuntimeException`: `ConnectionPoolExhausted`, `DatabaseTransactionLost`, `PartitionHeldInDeadLetter`,
    `GatheredGroupNotFound`, "Requeue loop was detected", an unconfirmed Redis or RabbitMQ publish, a missing stream
    source, partition provider or projection state storage, and a bus route registered twice.
  - `Exception`: the data protection `CryptoException` family.
- **Refusals that changed class because they happen while the application boots** now throw `ConfigurationException`
  instead of Ecotone's `InvalidArgumentException`: orchestrator return types, converter signatures, a handler
  attribute on an aggregate that only works statelessly, gateway reply and error channel rules, around interceptor
  and pointcut definitions, transformer, splitter and filter return types, an inbound channel adapter's signature,
  missing aggregate identifiers, and `identifierMapping` given together with `identifierMetadataMapping`.
- **Using more `#[Apply]` parameters than the event and the state without a licence** throws `LicensingException`
  (`LicenceErrorCode::ApplyMethodParameters`), not `InvalidArgumentException`.

## 15. Testing and developer-experience changes

These changes make tests and error messages say what happens, so that failures point at the real cause. Most of them
rename test-support methods without aliases; the renamed methods are listed in each entry.

- **`EcotoneLite::bootstrapFlowTestingWithEventStore()` is removed, and the connection a flow test is given decides
  where its data is kept.**
  **Before:** a flow test chose its storage by its bootstrap. `bootstrapFlowTestingWithEventStore()` enabled the
  event sourcing, DBAL and JMS converter packages, kept events in memory unless `runForProductionEventStore: true`
  was passed, and added `DbalConfiguration::createForTesting()`, whose document store was in memory. Any flow test
  holding a `TestConfiguration` kept dead letter and deduplication in memory even when it was given a connection.
  **Now:** `EcotoneLite::bootstrapFlowTesting()` is the only flow-testing bootstrap, and in it the connections you
  provide decide the implementation. Each of the event store, document store, deduplication and dead letter uses
  DBAL when the connection it is configured on is provided — a `containerOrAvailableServices` entry under that
  reference, a `MultiTenantConfiguration`, or a framework `ConnectionReference` — and keeps its data in memory when
  it is not. With no DBAL connection, DBAL transactions and object-manager flushing are off, since there is nothing
  to wrap. An `EventSourcingConfiguration` or a `DbalBackedMessageChannelBuilder` on a connection the flow test was
  not given is refused at bootstrap with a `ConfigurationException` naming the services entry to add, or the
  in-memory alternative. `DbalConfiguration::createDefaultFor()` is removed, and
  `DbalConfiguration::createForTesting()` no longer forces the document store into memory. An application outside a
  flow test keeps its storage on the database. **How to adapt:** rename the call to `bootstrapFlowTesting()` and drop
  `runForProductionEventStore:` — giving the test a connection is what keeps it on the database.
  There is no switch that keeps one feature in memory while the test holds its connection:
  `EventSourcingConfiguration::createInMemory()`, `withDocumentStore(inMemoryDocumentStore: true)`,
  `withDeduplication(inMemory: true)`, `withDeadLetter(true, inMemory: true)`,
  `FlowTrackingConfiguration::withInMemoryStorage()` and `TestConfiguration::withInMemoryConsumerPositionTracker()`
  are removed, with the properties `DbalConfiguration::$inMemoryDocumentStore`, `$deduplicationInMemory`,
  `$deadLetterInMemory` and `FlowTrackingConfiguration::$inMemory`. The 1.x getters
  `DbalConfiguration::isInMemoryDocumentStore()` and `TestConfiguration::isInMemoryConsumerPositionTrackerEnabled()`
  are removed without a property in their place. A test that passed one of them drops it and
  either gives the test the connection, which runs these features on the database as the application does, or gives
  it no connection, which keeps them in memory. Removing `inMemoryDocumentStore` moves the positional
  arguments of `withDocumentStore()` after the first one place to the left; name them.
  Outside a flow test these features are always on the database: an application that kept the document store,
  deduplication, dead letter or flow tracking in memory through one of these switches needs the connection and
  `ecotone:migration:database:setup`.
  Gathering groups (`#[Splitter(gatherChannelName: ...)]`, `#[Collected]`, asynchronous projection runs) follow the
  connection too: a flow test with the DBAL package and no connection used to fail on its first gathering group.
- **A flow test uses the `ConsumerPositionTracker` it is given.**
  **Before:** a `ConsumerPositionTracker` service passed to a flow test was used only with
  `TestConfiguration::withInMemoryConsumerPositionTracker(false)`; otherwise the flow test tracked the positions of
  stream consumers in its own in-memory tracker. **Now:** a tracker the flow test provides under
  `ConsumerPositionTracker::class` is used as given, and without one positions are tracked in memory, with or
  without a connection. **How to adapt:** drop `withInMemoryConsumerPositionTracker()`. Flow-test applications that
  were passed one tracker without that switch now share it: when they read one stream with the same
  `messageGroupId` and each should start from the beginning, give each its own tracker or pass none.
- **A flow test resolves aggregate repositories the way the application does.**
  **Before:** `EcotoneLite::bootstrapFlowTesting()` took `addInMemoryStateStoredRepository` and
  `addInMemoryEventSourcedRepository`, both `true` by default. The in-memory repository stood beside the configured
  ones and took every state-based aggregate and saga ahead of them, so a test with
  `DbalConfiguration::createWithDefaults()->withDocumentStore(enableDocumentStoreStateStoredRepository: true)` or
  `->withDoctrineORMRepositories(true, [Order::class])` kept its aggregates in memory, even when it was given the
  connection, unless it passed `addInMemoryStateStoredRepository: false`.
  **Now:** both arguments are removed. A flow test keeps state-based aggregates and sagas in memory only when the
  application registers no state-based repository, and event-sourced aggregates in memory only when it registers no
  event-sourced one. Once a repository of that kind is configured (the document-store repository, Doctrine ORM,
  Eloquent or Tempest models, a `#[Repository]` service) the in-memory one is left out and the test resolves
  repositories exactly as the application does: a single repository is the default for every aggregate of its kind,
  several each take the aggregates they claim, and an aggregate none of them takes fails with
  `There is no repository available for aggregate`.
  **How to adapt:** drop both arguments. A test that relied on the in-memory repository standing beside a configured
  one now needs what that repository needs: the connection (or no connection at all, which keeps the document store
  in memory) and a converter for the aggregate; an Eloquent or Tempest model that is an aggregate is saved and loaded
  through the database, so it needs its table and its casts (a `boolean` column is read back as `0`/`1` on MySQL and
  SQLite without `$casts`). A test with two or more repositories and an aggregate none of them claims registered that
  aggregate's repository in the application too, or the application fails the same way.
- **The document-store repository enabled without a list of aggregates takes every state-based aggregate and saga
  no other repository takes.**
  **Before:** `withDocumentStore(enableDocumentStoreStateStoredRepository: true)` without
  `documentStoreRelatedAggregates` stored aggregates only when it was the application's single state-based
  repository. Beside another one (a `#[Repository]` service, Doctrine ORM, Eloquent, Tempest) it took none, and an
  aggregate the other repository did not take failed with `There is no repository available for aggregate`.
  **Now:** it takes the state-based aggregates and sagas the repositories before it leave: your `#[Repository]`
  services, Eloquent and Tempest models and Doctrine ORM classes are asked first. An application with the document
  store as its only repository, or with `documentStoreRelatedAggregates` set, behaves as before.
  **How to adapt:** nothing, unless another repository's `canHandle()` wrongly refuses an aggregate it is meant to
  store: that aggregate is now saved in the document store instead of failing.
- **A flow test uses the `DocumentStore` it is given.**
  **Before:** a service passed to a flow test under the document store's reference was ignored; Ecotone registered
  its own.
  **Now:** when `containerOrAvailableServices` holds a service under the configured reference (`DocumentStore::class`,
  or the name given to `withDocumentStore(reference: ...)`), the `DocumentStore` gateway and the document-store
  aggregate repository use it, for example `[DocumentStore::class => InMemoryDocumentStore::createEmpty()]` to keep
  documents in memory while the rest of the test runs on the database. **How to adapt:** nothing.
- **A flow test loads every installed module package.** **Before:** `EcotoneLite::bootstrapFlowTesting()` given no
  list of packages loaded only the core package, so a test using event sourcing, DBAL or any other
  module had to name it. **Now:** it loads every installed package, as `EcotoneLite::bootstrap()` and the framework
  integrations do, and each one runs in memory until the test is given what it needs to run for real: a DBAL
  connection for the event store, document store, deduplication and dead letter, a `TracerProviderInterface` for
  tracing, which otherwise traces through OpenTelemetry's no-op provider. "Installed" means the package's module
  classes exist, so a test enables exactly what Composer installed. **How to adapt:** nothing, unless a test
  depended on a module *not* being loaded; such a test names the packages it wants with
  `EcotoneLite::bootstrapFlowTesting(..., enabledModules: [...])` (§12).
- **A flow test given no connection keeps events in memory as the objects they were recorded as.** **Before:**
  `bootstrapFlowTestingWithEventStore()` kept events in a serializing in-memory store, so an event that could not be
  converted failed in the test, as it would in production. **Now:** with no connection and no
  `EventSourcingConfiguration`, appends and loads keep the event objects and nothing is converted - the behaviour plain
  `bootstrapFlowTesting()` always had - so an event with no converter can pass a flow test and fail against a database.
  The serializing in-memory store is removed with `EventSourcingConfiguration::createInMemory()`.
  **How to adapt:** give the test a connection, which stores and converts the events as the application does.
- **A flow test's queue channels serialize to JSON when the JMS converter is installed.** **Before:** a flow test
  that named no packages loaded only the core, so a pollable channel serialized its payloads with the default
  `application/x-php-serialized`, which needs no converter. **Now:** the flow test loads every installed package; with
  `ecotone/jms-converter` installed, its module makes `application/json` the default serialization unless the `ServiceConfiguration` chooses one,
  so a payload crossing a queue channel is serialized to JSON and rebuilt by JMS on the way back. A type JMS cannot
  rebuild - an interface such as `Ramsey\Uuid\UuidInterface` - then fails with a `ConversionException`, although
  the application declares a converter the test never registered. **How to adapt:** register the application's
  `#[Converter]` for that type in the flow test (an instance in `containerOrAvailableServices`), or keep the channel PHP-serialized explicitly:
  `SimpleMessageChannelBuilder::createQueueChannel('orders', conversionMediaType: MediaType::APPLICATION_X_PHP_SERIALIZED)`.
- **A service passed to `EcotoneLite` is registered without listing its class.** **Before:** an object in
  `containerOrAvailableServices` was only made available to the container; its `#[CommandHandler]`, `#[Converter]`,
  interceptor and other attributes were read only when the same class was also in `classesToResolve`. **Now:**
  `EcotoneLite::bootstrap()` and `bootstrapFlowTesting()` read the attributes of every service passed without a key,
  or under its own class name (`[$handler]`, `[OrderService::class => $handler]`). A service passed under another
  name (`'mailer' => $mailer`, `MailerInterface::class => $mailer`) stays a plain dependency, and a
  `ContainerInterface` is not enumerated, so the classes of its services still go in `classesToResolve`. A test that
  passed an attributed service it did not list now gets its handlers, converters and interceptors registered: a
  second handler for one command, or a handler needing configuration the test does not register, fails where it
  was ignored before. **How to adapt:** remove the classes you already pass as instances from `classesToResolve`
  (keeping them is harmless). Where a service must not be registered, stop passing it, or pass it under a name.
- **The Kafka licence is required when Kafka is used, not when it is installed.** **Before:** an installed Kafka
  module refused to boot without an Enterprise licence even when nothing used it. **Now:** it refuses only when a
  `#[KafkaConsumer]`, a `KafkaMessageChannelBuilder`, a `KafkaConsumerConfiguration`, a `TopicConfiguration` or a
  `KafkaPublisherConfiguration` is present, and the message names each one. **How to adapt:** nothing.
- **Dead letter and deduplication have an in-memory implementation.**
  **Before:** both existed only on DBAL, so a flow test using either needed a database connection and its tables.
  **Now:** each has an in-memory implementation beside the DBAL one, and a flow test that is not given their
  connection gets both in memory (see the first entry of this section). Every application outside a flow test
  keeps DBAL. Each `DeadLetterGateway` and `CustomDeadLetterGateway` gets its own in-memory store,
  and a custom gateway's `store()` now writes to its own dead letter — on DBAL, its own connection — instead of the
  default gateway's. **How to adapt:** a flow test that asserts on the dead-letter or deduplication *table* rather
  than through `DeadLetterGateway` and its handlers is given the connection those features are configured on.
  `DbalConfiguration::createForTesting()` is unchanged and still turns both off.
- **A `TestConfiguration` given as an extension object is refused.** **Before:**
  `EcotoneLite::bootstrapFlowTesting()` and the since-removed `bootstrapFlowTestingWithEventStore()` removed every `TestConfiguration`
  found in the extension objects and used the `testConfiguration:` parameter (or the defaults)
  instead, so settings passed through the extension objects were ignored without a word.
  **Now:** bootstrap fails with `ConfigurationException`: `EcotoneLite::bootstrapFlowTesting() was given a
  TestConfiguration in extensionObjects. … pass it as
  EcotoneLite::bootstrapFlowTesting(..., testConfiguration: $yourTestConfiguration) instead.` **How to adapt:** move the
  `TestConfiguration` from `extensionObjects:` to the `testConfiguration:` argument.
- **`DeadLetterGateway::list()` has a stated order.** Most recently failed first, by the failed message's timestamp;
  messages that failed in the same second by message id, ascending. Before, DBAL ordered by the timestamp alone, so
  messages that failed in the same second came back in an engine-chosen order and consecutive pages could repeat one
  and skip another. **How to adapt:** nothing.
- **Retries may use a zero back-off.** In 1.x `RetryTemplateBuilder::fixedBackOff(0)` and an exponential back-off
  starting at `0` threw `Initial delay must be greater than 0`, and `#[DelayedRetry(initialDelayMs: 0)]` threw
  `DelayedRetry initialDelayMs must be greater than 0` (the parameter is now `initialDelayInMilliseconds`, see below). A
  zero delay is now accepted: the failed message is sent back to its channel without a delivery delay, so a single
  `run('async', ExecutionPollingMetadata::createWithTestingSetup(stopOnError: false))` walks it through every retry and
  into the dead letter. Negative delays still throw, naming the value
  (`Retry initial delay must be 0 or greater, got -1 ms`; on the attribute,
  `DelayedRetry initialDelayInMilliseconds must be 0 or greater, got -1`).
  **How to adapt:** nothing. Tests that advanced the clock only to get past a 1 ms back-off can use `0` instead.
- **Retry exhaustion counts deliveries, not "retries".** With `maxRetryAttempts(3)` the handler is delivered 4 times
  (1 initial + 3 retries), but the log said `retried maximum number of \`4\` times` and the exception said
  `Message handling failed after 4 retry attempts`. They now read
  `Sending message \`…\` to dead letter channel after 4 failed deliveries (1 initial + 3 retries). Due to: …`,
  `No dead letter channel defined. Message failed after 4 failed deliveries (1 initial + 3 retries). …` and
  `Message handling failed on channel \`async\` after 4 failed deliveries (1 initial + 3 retries). RuntimeException: …`
  (the exception now also names the channel and the original exception class). The number of deliveries is unchanged.
  **How to adapt:** update log-based alerts or tests that match the old texts.
- **Every message is stamped by the clock Ecotone was given, and a message without a timestamp is refused.**
  **Before:** `MessageHeaders::create()` filled a missing `MessageHeaders::TIMESTAMP` from the global `Clock::get()`
  in 1.x, and from a fresh `NativeClock` in the first 2.0 betas, so a message built outside a gateway, such as a
  `#[Scheduled]` method's result or `sendDirectToChannel()` in a flow test, carried real time while the rest of the
  test ran on the pinned clock. `MessageBuilder::withPayload()`, `fromMessage()` and `fromParentMessage()` were
  static.
  **Now:** `MessageBuilder` is a container service holding `EcotoneClockInterface`; `withPayload()`, `fromMessage()`
  and `fromParentMessage()` are instance methods on it, and `build()` stamps a missing timestamp from that clock.
  `MessageHeaders::create()` throws `InvalidMessageHeaderException` reading `Message headers have no timestamp. Build
  messages with MessageBuilder, the container service that stamps them from EcotoneClockInterface; in tests use
  Ecotone\Test\StaticMessageBuilder.` when no timestamp is given, and `MessageHeaders::createEmpty()` and
  `GenericMessage::createWithEmptyHeaders()` are gone.
  **How to adapt:** application code never built messages. A test that did, for a channel interceptor, replaces
  `MessageBuilder::withPayload(...)` with `Ecotone\Test\StaticMessageBuilder::withPayload(...)`, same chain, same
  `build()`; a custom channel or interceptor in your codebase that built messages takes `MessageBuilder` as a
  constructor dependency instead.
- **A flow test pins its clock at bootstrap, reads it with `now()`, and seeds history at a time.**
  **Before:** the test clock was frozen only once `changeTimeTo()` or `advanceTimeBy()` was called, so the first
  message a test sent carried real time; the current time was reachable only by fetching `EcotoneClockInterface` from
  the container; `withEventsFor()` and `withEventStream()` recorded every seeded event at the clock's current time.
  **Now:** `EcotoneLite::bootstrapFlowTesting(initialTime: new DateTimeImmutable('2024-03-01 10:00:00'))` starts the
  clock there, so the first message is stamped with it and `changeTimeTo()` to an earlier instant is refused with
  `Cannot move time backwards`. A test that passes a `testConfiguration:` anyway can pin it with
  `TestConfiguration::withTimeAt()` instead; `initialTime:` keeps the configuration's other settings, and the two
  given different instants are refused at bootstrap. `FlowTestSupport::now()` returns the clock's `DatePoint`. `withEventsFor()`,
  `withEventStream()` and `withEvents()` take `at: DateTimeImmutable`, record the events as of that time, and put the
  clock back afterwards. A `StaticPsrClock` constructed with an explicit time counts as pinned the same way.
  **How to adapt:** nothing is required. Replace a `changeTimeTo()` placed right after bootstrap with `initialTime:`,
  and a chain of `advanceTimeBy()` calls around seeding with `at:`.
- **`FlowTestSupport` no longer hands out channels.** `getMessageChannel()`, `getMessageChannelByName()`,
  `receiveMessageFrom()`, `sendMessageDirectToChannel()` and `sendMessageDirectToChannelWithMessageReply()` are
  removed.
  **Before:** a test could fetch a `PollableChannel` and call `send()` or `receive()` on it, which proved the channel
  rather than the application and skipped every interceptor on the application's path.
  **Now:** the application reaches a channel through an `#[Asynchronous]` handler, so a test sends the command or
  event, calls `run('channel')` and asserts on what the handler observed. `sendDirectToChannel()` with a payload and
  metadata stays for an `#[InternalHandler]` test. Ecotone's own channel suites use the internal
  `Ecotone\Test\ChannelTestSupport::of($ecotone)`, which carries the removed methods and is not part of the public
  surface.
  **How to adapt:** replace `$ecotone->getMessageChannel('orders')->send(...)` with the command or event that reaches
  that channel, and `receiveMessageFrom('orders')` with `run('orders')` followed by a query or state assertion.
- **An event appended without a timestamp is stamped by the same clock, in every event store.**
  **Before:** `EventStore::appendTo()` with metadata lacking `MessageHeaders::TIMESTAMP` wrote `created_at` from real
  time on DBAL and recorded no timestamp at all in memory, so a `created_at` metadata match behaved differently on the
  two stores and a flow test on a pinned clock loaded the event back without the time it was pinned to.
  **Now:** both `DbalEventStore` and `InMemoryEventStore` take `EcotoneClockInterface` and add
  `MessageHeaders::TIMESTAMP` from it to the event's metadata before recording, so the event loads back with the
  timestamp that `created_at` holds, on both stores, and `changeTimeTo()` decides it in a test. A timestamp given in
  the metadata is kept as it is. `DbalReconnectableConnectionFactory` takes the clock as a required constructor argument
  and a `DbalContext` created straight from a connection factory refuses `getClock()` with a `LogicException` naming
  the wrapper, since only the wrapper hands the clock over.
  **How to adapt:** nothing for an application that appends through the `EventStore` gateway. Code that constructed
  `DbalReconnectableConnectionFactory` itself passes the container's `EcotoneClockInterface` as the second argument.
- **The test clock stays where the test put it.** After `changeTimeTo()`, `advanceTimeBy()` or a `StaticPsrClock` created
  with a fixed time, `run()` used to move the clock forward by its internal polling waits (about 1 ms per handled
  message and 10 ms at the end), so handlers recorded `13:00:00.010000` instead of `13:00:00.000000` and setting the same
  time again failed. Now every message handled by `run()` sees the time the test set, and the clock is back at that time
  when `run()` returns.
  **How to adapt:** remove workarounds that shifted fixture times to get past the drift.
- **`changeTimeTo()` accepts the current instant.** Setting the time it already shows is a no-op; only an earlier time
  throws, now with `Cannot move time backwards: the test clock is at 2026-03-01 13:00:00.000000 and you requested
  2026-03-01 12:00:00.000000. Request a later time, or use advanceTimeBy() to move forward relative to the current time.`
  **How to adapt:** nothing.
- **`advanceTimeTo(Duration)` is renamed `advanceTimeBy(Duration)`, and `run()` no longer takes a time
  argument.** The third argument of `run($name, $metadata, $releaseAwaitingFor)` released messages whose *original delay*
  was at most the given span (or which were due at a given date) without moving the clock, so `run(…, 23h)` followed by
  `run(…, 2h)` never released a 24-hour delay. Time now moves only through the clock, and `run()` delivers what is due
  at the clock's current time.
  **How to adapt:**

  | 1.x / early 2.0 | 2.0 |
  |---|---|
  | `$ecotone->advanceTimeTo(Duration::seconds(5))` | `$ecotone->advanceTimeBy(Duration::seconds(5))` |
  | `$ecotone->run('async', $metadata, TimeSpan::withHours(1))` | `$ecotone->advanceTimeBy(Duration::hours(1))->run('async', $metadata)` |
  | `$ecotone->run('async', releaseAwaitingFor: $dateTime)` | `$ecotone->changeTimeTo($dateTime)->run('async')` |

  A test that used the span as "release everything delayed by up to X" while keeping the clock still must now move the
  clock; set a fixed time first (`changeTimeTo()`) so second-precision message timestamps do not make the release flaky.
- **Due delayed messages are delivered in the order they became due.** The in-memory delayable channel handed out due
  messages in send order, so a 24-hour expiry sent before a 1-hour reminder ran first once both were due. It now delivers
  the earliest due message first (send order for equal due times), as a broker with delivery delay does.
  Messages without a delay keep the order they entered the channel in: a message resent after a failure
  (`FinalFailureStrategy::RESEND`) goes behind the messages already waiting, also when a second has passed since it
  was first sent. It used to jump ahead of a message sent a second later.
  **How to adapt:** tests that asserted send order for messages with different delays assert due order instead.
- **Retry builder names say what they count and in which unit.** `maxRetryAttempts(3)` read as "3 attempts in total",
  but it allows 3 retries after the first delivery. `exponentialBackoff` was spelled differently from `fixedBackOff`, and
  the delay parameters did not name their unit.

  | 1.x / early 2.0 | 2.0 |
  |---|---|
  | `RetryTemplateBuilder::fixedBackOff(initialDelay: 1000)` | `RetryTemplateBuilder::fixedBackOff(delayInMilliseconds: 1000)` |
  | `RetryTemplateBuilder::exponentialBackoff($initialDelay, $multiplier)` | `RetryTemplateBuilder::exponentialBackOff($initialDelayInMilliseconds, $multiplier)` |
  | `RetryTemplateBuilder::exponentialBackoffWithMaxDelay($initialDelay, $multiplier, $maxDelay)` | `RetryTemplateBuilder::exponentialBackOffWithMaxDelay($initialDelayInMilliseconds, $multiplier, $maxDelayInMilliseconds)` |
  | `->maxRetryAttempts(3)` | `->maxRetries(3)` |
  | `#[DelayedRetry(initialDelayMs: 100, maxDelayMs: 1000, maxAttempts: 3)]` | `#[DelayedRetry(initialDelayInMilliseconds: 100, maxDelayInMilliseconds: 1000, maxRetries: 3)]` |

  Behaviour is unchanged. **How to adapt:** rename the calls; positional arguments keep working, named arguments use the
  new parameter names.
- **Recorded-message readers are named `pop*`, because they remove what they return.** `getRecordedEvents()` returned
  the events recorded since the previous call and cleared the list, so asserting twice saw nothing the second time. The
  destructive behaviour stays; the names now say it, and typed variants remove only messages of one class.

  | 1.x / early 2.0 | 2.0 |
  |---|---|
  | `FlowTestSupport::getRecordedEvents()` | `popRecordedEvents()` |
  | — | `popRecordedEventsOfType(OrderWasPlaced::class)` (removes only events of that class) |
  | `FlowTestSupport::getRecordedEventHeaders()` / `getRecordedEventRouting()` | `popRecordedEventHeaders()` / `popRecordedEventRouting()` |
  | `FlowTestSupport::getRecordedCommands()` | `popRecordedCommands()` |
  | — | `popRecordedCommandsOfType(PlaceOrder::class)` |
  | `FlowTestSupport::getRecordedCommandHeaders()` / `getRecordedCommandsWithRouting()` | `popRecordedCommandHeaders()` / `popRecordedCommandsWithRouting()` |
  | `FlowTestSupport::getRecordedMessagePayloadsFrom($channel)` | `popRecordedMessagePayloadsFrom($channel)` |
  | `FlowTestSupport::getRecordedEcotoneMessagesFrom($channel)` | `popRecordedMessagesFrom($channel)` |
  | `MessagingTestSupport::getRecordedEvents()`, `getRecordedEventMessages()`, `getRecordedCommands()`, `getRecordedCommandMessages()`, `getRecordedQueries()`, `getRecordedQueryMessages()` | the same names with `pop` instead of `get` |
  | `WithEvents::getRecordedEvents()` (aggregate trait, also clears) | `WithEvents::popRecordedEvents()` |

  Events the test publishes itself are still recorded. `discardRecordedMessages()` is unchanged.
  **How to adapt:** replace `getRecorded` with `popRecorded` (and `getRecordedEcotoneMessagesFrom` with
  `popRecordedMessagesFrom`); a `sed -i 's/getRecorded/popRecorded/g'` over the test suite covers it. If an aggregate
  declares its own events method, keep it: the `#[AggregateEvents]` attribute, not the name, is what Ecotone looks for.
- **One naming rule for routing and dead-letter replay.** `FlowTestSupport` had `sendCommandWithRoutingKey()` and
  `publishEventWithRoutingKey()` next to `sendQueryWithRouting()`, while the buses use `sendWithRouting()`. The dead
  letter gateway had `reply()`/`replyAll()` while its console commands are `ecotone:deadletter:replay`/`replay-all`.

  | 1.x / early 2.0 | 2.0 |
  |---|---|
  | `FlowTestSupport::sendCommandWithRoutingKey()` | `sendCommandWithRouting()` |
  | `FlowTestSupport::publishEventWithRoutingKey()` | `publishEventWithRouting()` |
  | `DeadLetterGateway::reply($messageId)` | `DeadLetterGateway::replay($messageId)` |
  | `DeadLetterGateway::replyAll()` | `DeadLetterGateway::replayAll()` |
  | `DbalDeadLetterBuilder::createReply()` / `createReplyAll()` | `createReplay()` / `createReplayAll()` |

  The internal dead-letter channels are renamed with them (`ecotone.dbal.deadletter.replay`, `…replayAll`); the
  `ecotone:deadletter:replayAll` console command is renamed to `ecotone:deadletter:replay-all` (see "Console commands
  renamed"). **How to adapt:** rename the calls, e.g.
  `sed -i 's/WithRoutingKey(/WithRouting(/g; s/->reply(/->replay(/g; s/->replyAll(/->replayAll(/g'`.
- **A dead letter replayed to a target channel keeps its routing slip and goes through an asynchronous channel.** **Before:**
  `DeadLetterGateway::replay($messageId, $targetChannel)`, `replayAll()` and `ecotone:deadletter:replay` removed the routing
  slip of the message and accepted any existing channel, so a message replayed to a pollable channel was consumed there without
  reaching a handler and was lost. **Now:** the target is the asynchronous (pollable) channel the message is sent through. The
  message keeps its stored routing slip (only the error context is removed), so once that channel is consumed the original
  handler runs; the channel can be the one of the handler or another asynchronous channel. A queue registered in your
  `#[ServiceContext]` that no handler is bound to also keeps the message with its slip for a later consumer. A target that is
  not asynchronous (a handler input channel, a direct channel) is refused before anything is replayed or deleted, on the
  gateway, `replayAll()`, the console commands and the Pulse action, and the dead letters are kept. **How to adapt:** pass
  an asynchronous channel instead of the input channel of a handler, or replay without a target to send each message back to
  the channel it was polled from.
- **A command or query sent to a handler that is not registered in a flow test names the class to register.** An
  Ecotone Lite bootstrap registers only the classes it lists, but the error suggested a missing attribute:
  `No Command Handler defined for it. Have you forgot to add #[CommandHandler] to method?`. In
  `bootstrapFlowTesting()` Ecotone now looks up the handler in your autoloaded (non-vendor) namespaces and says
  `Can't send command to App\Shipping\ReserveShippingSlot. It is handled by App\Shipping\ShippingSlotReservationHandler::reserve(),
  which is not registered in this Ecotone Lite bootstrap. Pass an instance of App\Shipping\ShippingSlotReservationHandler, without a key,
  in the containerOrAvailableServices of EcotoneLite::bootstrapFlowTesting(), add App\Shipping\ShippingSlotReservationHandler to its
  classesToResolve when the service comes from a container passed there, or load its namespace with
  EcotoneLite::bootstrapFlowTesting(..., namespaces: ['App\Shipping']).`
  A handler on an aggregate or a saga has no instance to pass, so its message says to add the class to `classesToResolve`.
  When no handler exists it says which attribute to add. Queries get the same message; the application bootstrap keeps
  the previous text. **How to adapt:** nothing.
- **Handlers typed on an interface or abstract class receive the concrete message after serialisation.** A handler
  such as `#[Asynchronous('async')] #[EventHandler] onChange(BasketContentChanged $event)`, where `BasketContentChanged`
  is an interface, worked in process but failed once the message crossed a serialising channel
  (`… is an interface, and cannot be instantiated`); on an aggregate the same handler failed with the misleading
  `identifier header is missing`, and a projection handler failed on stored events. Ecotone now deserialises into the
  concrete class named by the message's `__TypeId__` header (or the stored event name for projections) whenever the
  parameter type is an interface or abstract class the concrete class implements, and resolves aggregate identifiers from
  the concrete payload. When no concrete class is known, the conversion error ends with
  `Parameter $event is typed with …BasketContentChanged, which cannot be instantiated, and the message does not name a
  concrete class in its __TypeId__ header. Type the parameter with a concrete class or a union of concrete classes, or
  send an object instead of an array.`
  **How to adapt:** nothing; one interface-typed handler can replace per-event copies written as a workaround.
- **`AggregateNotFoundException` says which handler sent the command and why.** When a command sent from inside
  another handler targeted a missing aggregate, the message named only the aggregate and identifiers, so finding the
  saga or event handler that sent it meant searching the code. The message now continues with the causation chain:
  `Aggregate App\Wallet for calling chargeFunds was not found using identifiers {"walletId":"wallet-404"}. Command
  App\ChargeFunds was sent by App\WalletChargeHandler::onOrderCreated() while handling event App\OrderCreated, which was
  published while handling command App\CreateOrder.` The exception class is unchanged; the original exception is its
  `previous`. A command sent directly from the test or a controller keeps the short message.
  **How to adapt:** tests asserting the exact message with `assertSame` switch to `assertStringStartsWith`.
- **A service parameter taken as the payload says so.** The first handler parameter without an attribute is the
  message payload, so `#[CommandHandler('basket.clear')] public function clear(ClockInterface $clock)` tried to convert
  the (empty) payload into `ClockInterface` and failed with a bare conversion error. The error now ends with
  `If $clock is a service rather than the message payload, mark it with #[Reference].` (for aggregate handlers:
  `Payload of the message sent to App\Basket could not be converted into Psr\Clock\ClockInterface, the type of the first
  handler parameter without an attribute. If that parameter is a service rather than the message payload, mark it with
  #[Reference].`). Parameter resolution is unchanged.
  **How to adapt:** nothing; add `#[Reference]` where the message tells you to.
- **New: `#[Delayed]` accepts named durations.** `#[Delayed(hours: 24)]` and `#[Delayed(minutes: 30, seconds: 10)]`
  (`milliseconds`, `seconds`, `minutes`, `hours`, `days`) work next to `#[Delayed(new Duration(hours: 24))]`. Passing both a
  `$time` and a named duration throws `#[Delayed] takes either $time or named durations (milliseconds, seconds, minutes,
  hours, days), not both.` **How to adapt:** nothing.
- **New: `WithAggregateVersioning::getVersion()`.** Aggregates using the trait expose their current version. The version
  also travels with every recorded event in the `MessageHeaders::EVENT_AGGREGATE_VERSION` header, including across
  asynchronous channels, so a delayed handler can compare it with the aggregate's current version.
  **How to adapt:** nothing; remove your own `getVersion()` accessor if it only returned the trait's property.
- **The Enterprise-only `#[Apply]` metadata parameter names the open-source alternative.** Without a
  licence, a second parameter such as `#[Header(MessageHeaders::TIMESTAMP)] int $recordedAt` fails with `… is part of
  Enterprise features. Without Enterprise, keep a single event parameter and carry the value you need (for example the
  time of the change) in the event itself. To read metadata here, obtain Enterprise: https://docs.ecotone.tech/enterprise`.
  **How to adapt:** nothing.
- **Testing polling parameters use the names of the matching setters.** `createWithTestingSetup()` took
  `amountOfMessagesToHandle` (a maximum, not an exact count), `maxExecutionTimeInMilliseconds` and `failAtError`, while the
  same settings are `withHandledMessageLimit()`, `withExecutionTimeLimitInMilliseconds()` and `withStopOnError()` (and
  `--handledMessageLimit` / `--stopOnFailure` on `ecotone:run`).

  | 1.x / early 2.0 | 2.0 |
  |---|---|
  | `ExecutionPollingMetadata::createWithTestingSetup(amountOfMessagesToHandle: 1, maxExecutionTimeInMilliseconds: 500, failAtError: false)` | `createWithTestingSetup(handledMessageLimit: 1, executionTimeLimitInMilliseconds: 500, stopOnError: false)` |
  | `ExecutionPollingMetadata::withTestingSetup(…)`, `PollingMetadata::withTestingSetup(…)`, `createWithFinishWhenNoMessages(failAtError:)` | the same new parameter names |
  | `FlowTestSupport::run(name: 'async')` | `run(channelOrEndpointName: 'async')` |

  **How to adapt:** only named arguments change; positional calls keep working.
  `sed -i 's/amountOfMessagesToHandle:/handledMessageLimit:/g; s/maxExecutionTimeInMilliseconds:/executionTimeLimitInMilliseconds:/g; s/failAtError:/stopOnError:/g'`.
- **Contributor-only: fresh checkouts of `ecotone-dev` now bootstrap with two commands everyone
  already knows.** `docker compose up -d` builds a local image with `ext-sockets` baked in for the
  `app` service (the published `simplycodedsoftware/php:8.5.3` image doesn't have it) and blocks
  until every database/broker dependency's healthcheck passes; `.env` is optional, not required;
  `composer install` (run without `-u root`, so `vendor/` stays owned by your own user) finishes
  the bootstrap. Per-package `composer install` is now documented as an explicit step before
  `composer tests:ci`; the 200 MiB fixture `packages/DataProtection/tests/before-tests.sh` generated is gone with the
  tests that read it. See
  `.agents/skills/framework-dev-environment/references/cold-start-findings.md` for the full list of gaps this closed. This only
  affects working on the `ecotone-dev` monorepo itself.
  **How to adapt:** nothing; application code using the published packages is unaffected.
- **Bootstrap is faster, and the cache follows a change in inherited code; nothing in configuration changes.** Measured on the monorepo example
  application: cached `EcotoneLite::bootstrap()` takes less than half the time (2.4 ms → 1.0 ms with opcache,
  3.0 ms → 1.4 ms without), a Laravel boot in a non-cached environment is 17–25% faster, and an uncached bootstrap — what `EcotoneLite::bootstrapFlowTesting()` does inside the
  Ecotone test suites — is about 40% faster (16.4 ms → 10.0 ms). Compiled Symfony and Laravel production containers were already not on this path and are unchanged. Four internal changes produce this: `#[Environment]` filtering no
  longer instantiates every method attribute, annotated methods are indexed once per annotation finder, the use
  statements of a class file are parsed once per bootstrap, and the cache fingerprint of class files and
  `composer.lock` uses `xxh128` instead of `sha1`. What is read from a loaded class, such as its
  attributes and the hash of its file, is kept for the process and is the same for every bootstrap. What depends on the
  configuration stays inside objects created for a single bootstrap, so two bootstraps in one process (two tests, two
  tenants) still never see each other's configuration.
  The fingerprint remains content-based: changing any registered class file, the file of a parent class, trait or
  interface it is made of, or `composer.lock` rebuilds the cache.
  *Before:* a change in a parent, trait or interface that is not registered itself, for example outside the scanned
  namespaces, kept the old messaging system. *Now:* it is rebuilt, in flow tests, `EcotoneLite::bootstrap()` (also in
  production, where under PHP-FPM it takes about 7.1 ms → 8.9 ms a request with opcache for 300 handler classes that
  share 83 parents, traits and interfaces) and Laravel and Tempest outside production, so a flow test that passed on
  the old system can now fail.
  The hashed sub-directory name under the Lite cache directory also changes once, so the
  first 2.0 bootstrap rebuilds the container and the directory written by the previous version is left unused.
  **How to adapt:** nothing. Optionally delete old `ecotone/<hash>` directories from the Lite cache directory once.
- **A process loads only the part of the cached container it uses.** *Before:* the cached container was one PHP class,
  so every process compiled all of it, even a consumer resolving a few services. Without opcache, which PHP leaves off
  for the command line, that cost every consumer of a large application up to 200 MB.
  *Now:* it is a `Container<hash>` folder with one file per service next to `ecotone_container.php`. With 1,000 handler
  classes a consumer handling one message went from 126 MB to 55 MB of memory, and its boot from about 150 ms to 40 ms.
  The folder takes more disk space: 26 MB in about 6,100 files instead of 10 MB in 4. With `opcache.preload`, Symfony
  preloads only the main container class of it; service files are compiled on first use. Each service file a process
  uses takes one opcache entry.
  **How to adapt:** nothing in code. If your image build lists cache files by name, copy the cache directory with its
  sub-folders. If a large application is close to `opcache.max_accelerated_files` (10,000 by default), raise it.
- **Clearing the cache can stop a process that is still running on it.** *Before:* a running process held the whole cached
  container in memory, so clearing the cache did not affect it. *Now:* it loads services from the container's folder
  while it runs, and a clear deletes that folder. In Laravel this is `cache:clear`, `config:clear` and `optimize:clear`,
  and also `config:cache` and `optimize`; in Tempest `ecotone:cache:clear`; in Symfony `bin/console cache:clear`. Deleting
  the directory by hand does the same, which is how the cache of Ecotone Lite is cleared. A container replaced by a
  rebuild stays on disk until the next rebuild, which removes it with the same effect.
  A process that then needs a service it has not loaded yet fails with an error that says the cached container was
  deleted and asks to restart the process. A consumer puts the message back to its channel and stops, whatever its
  `FinalFailureStrategy` or error channel is, so a restarted consumer handles it. A message that cannot be put back, for
  example on a coroutine message channel, is handled as any other failure. So is a message a handler sends through a
  command bus with its own `#[ErrorChannel]`: it goes to that channel, and the consumer continues until its own next
  failure. The process that cleared the cache is affected too, for example a test or a request calling
  `Artisan::call('cache:clear')` and using Ecotone afterwards.
  **How to adapt:** run consumers under a process supervisor that starts them again, and restart them, and long-running
  web workers such as Octane, after every one of these commands. Clear the cache before booting the application that uses
  it. The Laravel and Symfony commands also clear the default cache directory of Ecotone Lite, `ecotone` in the system's
  temporary directory, so give an Ecotone Lite application on the same machine its own `cacheDirectoryPath`.
- **Laravel keeps the cached container in `storage/framework/cache/ecotone`.** *Before:*
  `storage/framework/cache/data/ecotone`, inside the directory of Laravel's file cache store, so `cache:clear` and every
  `Cache::flush()` of the application deleted it. *Now:* it is next to that directory and flushing the cache store leaves
  it alone; `cache:clear`, `optimize:clear`, `optimize`, `config:cache` and `config:clear` still clear it. In production
  the cached container is used until one of them runs, so an application that relied on `Cache::flush()` or on deleting
  `storage/framework/cache/data` keeps the previous messaging configuration after a deploy.
  **How to adapt:** run one of these commands on every deploy, and update a deploy script, image build or volume that
  names the old path. The old directory is no longer read and can be deleted.

## 16. Work planned after 2.0

These changes are not implemented. Nothing here affects an upgrade to 2.0.

| Work | What it changes |
|---|---|
| `ecotone:describe` introspection | A read-only API and console command that prints how messaging is configured: channels (type, delayable, consumer command), asynchronous endpoints (channel, delay, retry and dead letter), the error channel policy, converters, projections with their commands, and how each handler resolves its aggregate or saga identifier. Answers the question coding agents ask in almost every session without reading configuration files |
| Flow completion by depth | Flow tracking (§14) answers whether a whole flow or one destination completed. `#[OnTraceDepthCompleted]`, notified when every handler at one depth of the flow ended (the command handler is depth 1, the event handlers it triggered depth 2, and so on), is not implemented; it needs the depth carried in `tracestate` across the asynchronous boundary |
| Stateless `#[Apply]` | A second, opt-in fold style: the handler **returns** the changed state instead of mutating `$this`, for both event-sourced aggregates and DCB decision models. A command handler then runs against the last state the fold returned. The existing mutating style stays and needs no change. Detected from the declared return type at configuration time — `void` is stateful, the model's own type is stateless — which is unambiguous because a non-void `#[Apply]` is already rejected at bootstrap today. A stateless state object may carry its own `#[Version]`; **userland increments it in each apply** and Ecotone verifies it increased on every applied event, which also makes a fully `readonly` state class possible on PHP 8.2. Returning the wrong type is rejected rather than ignored |

---

## Upgrade checklist

1. Upgrade to the latest 1.x first and fix every deprecation notice.
2. Bring the platform up to the new minimums: PHP 8.2, Laravel 11+, DBAL 4, ORM 3 / DoctrineBundle 2.12+ (see the top of this guide).
3. `composer require ecotone/ecotone:^2.0` together with every `ecotone/*` package you use.
4. Replace imports with the namespace map (§13), which also renames `#[EventSourcingHandler]` to `#[Apply]` (§7c). Fetch `ConfiguredMessagingSystem`, `MessagingTestSupport`, `ConsoleWriter` and `InMemoryConsoleWriter` by their new ids, and clear Ecotone's cache on deploy (§13e, §13f).
5. Replace `withSkippedModulePackageNames` with `EcotoneLite::bootstrap(..., enabledModules: [...])`, and the `skippedModulePackageNames` framework key with `enabledModulePackageNames`, inverting the list into the packages to load; remove `enableAsynchronousProcessing` and add `->run('<channel>')` in tests (§1). Move `serviceName`, `defaultSerializationMediaType`, `defaultErrorChannel`, `defaultMemoryLimit`, `defaultConnectionExceptionRetry` and `headersInLogContext` from the framework configuration to a `#[ServiceContext]` method returning `ServiceConfiguration`, drop `failFast` and `cacheConfiguration`, and replace `EcotoneLite`'s `configuration:` with `extensionObjects:` / `enabledModules:` / `namespaces:` / `licenceKey:` (§12).
6. Replace `Enqueue\Dbal\DbalConnectionFactory` references (§5). Register the RabbitMQ connection under
   `Ecotone\Api\Amqp\AmqpConnectionFactory`, not under the driver class the namespace map gives for the Enqueue AMQP
   classes (§14, *One default RabbitMQ connection name for both drivers*).
7. Replace `AmqpDistributedBusConfiguration` with `DistributedServiceMap` while still on 1.x, and empty the old queues before 2.0 (§6). It requires an Enterprise licence; write to support@simplycodedsoftware.com for a trial.
8. Move v1 projections to `#[Projection]` + `#[FromAggregateStream]`/`#[FromStream]`, give `#[ProjectionState]` parameters a default, and run `ecotone:projection:rebuild` for former v1 projections (§3).
9. Drop the persistence-strategy calls, and decide per aggregate whether it moves to `ecotone_event_stream` or stays on its 1.x table via `StreamConfiguration::createdByEcotone1()`; replace `#[FromStream(Aggregate::class)]` with `#[FromAggregateStream(Aggregate::class)]` (§4).
10. Rename `#[ServiceActivator]` to `#[InternalHandler]`, checking positional arguments (§7a). Add an explicit `endpointId` to every `#[Asynchronous]` `#[InternalHandler]` (§14).
11. Review changed defaults (§9) and set explicit values where the old behaviour is required.
12. Provide an Enterprise licence key (trial: support@simplycodedsoftware.com) if you use multi-tenancy (§2), the distributed bus (§6), `changingHeaders: true` on internal handlers, `#[ChannelInterceptor]`, `#[Fetch]` or consumers on more than one coroutine (`ecotone:run --coroutines`) (§14).
13. Adopting DCB decision models: create the `event_tags` tables and, only for a 1.x table a model writes into,
    relax its aggregate `NOT NULL` constraints — while still on 1.x; deploy 2.0 to every node; release `#[EventTag]`;
    run `ecotone:event-store:backfill-tags` and wait for it to finish; only then release `#[DecisionModel]` (§4).
14. Give every event-sourced aggregate and saga exactly one identifier, and write documents of state-stored ones with several identifiers again under their new id (§14). Add the `version` column to `ecotone_document_store`, pass an expected version (or `DocumentStore::LAST_WRITE_WINS`) to `updateDocument()` / `upsertDocument()`, and add `#[Version]` to document-store aggregates that are changed concurrently (§14).
15. Add `ecotone:projection:init --all` to your deployment, after the database setup (§8). Add the `version` column to `ecotone_projection_state` (`ALTER TABLE ecotone_projection_state ADD COLUMN version INTEGER NOT NULL DEFAULT 0`), and check which commands and asynchronous endpoints now retry by default (§9, §14).
16. Add `ecotone:migration:database:setup --initialize` (or its `--sql` output, fed to your migration tool) to your deployment (§8).
17. Move framework YAML/PHP config options into `#[ServiceContext]` (§12).
18. With `ecotone/data-protection`: keep every 1.x key configured, check that every key name in use is configured, set `withBackwardCompatibilityKeyFor1x()` if the 1.x default key was not the one passed to `create()`, and upgrade every reader of a protected channel or stream before 2.0 writes to it (§14).
19. Where a channel leaves a header out with `withHeaderMapping()` because it must not leave the process: that header now stands in the error message of a failed send and in the dead letter table; remove it in front of the error channel if it must not (§14, *An error message of a failed send keeps the headers the channel's mapping leaves out*).
