---
name: ecotone-upgrade-2
description: >-
  Upgrades an existing application from Ecotone 1.x to Ecotone 2.0 end to end: Composer
  packages, class renames, framework configuration, connections, projections, event streams,
  database schema, tests, and a proof that no stored data was lost. Prepares it as separate
  deployable releases, the first ones still on 1.x. Use when the user runs /ecotone-upgrade-2.
disable-model-invocation: true
---

# Upgrade an application to Ecotone 2.0

The upgrade is delivered as up to three releases. Each is deployable and can be rolled back on its own; the first two still
run Ecotone 1.x, so only the last one changes the framework and needs the application stopped, for the few statements of
its cutover.

| Release | Ecotone | What it contains | Deploy the next one when |
|---|---|---|---|
| 1. Prepare | 1.x | every database schema change 2.0 needs; next to each v1 projection, a `#[ProjectionV2]` one with its own name and table, backfilled | both read models hold the same data in production |
| 2. Switch | 1.x | reads use the v2 projections; the v1 projections are removed from the code | the application ran on v2 only long enough to trust it |
| 3. Upgrade | 2.0 | the packages, renames, configuration and stream declarations; only v2 projections exist | - |

Without a v1 projection (`Ecotone\EventSourcing\Attribute\Projection`), leave release 2 out.

## Applies when

- An application on Ecotone 1.x is to move to 2.0, on Symfony, Laravel or Ecotone Lite. The skill belongs to the 2.0
  skills but starts in an application whose packages are still 1.x: leave them there until release 3
- An earlier release of this upgrade is deployed and the next one is due
- An upgrade to 2.0 was started and the application does not boot, or data seems to be missing after it

The other Ecotone skills installed beside this one describe 2.0. Do not use them for the code of releases 1 and 2.

## One release per run

1. Find out which release comes next: are the `version` columns in the migrations, is there a v1 projection, does each have
   a v2 one beside it? Say which release you are preparing and why.
2. Prepare that release on its own branch, prove it on a copy of the data, and write its hand-over (rule 10).
3. Stop. Tell the user to deploy it, what to check in production, and to run `/ecotone-upgrade-2` again for the next one.

Prepare the next release in the same run only when the user says the previous one is deployed, or asks for all of them
ahead; then each gets its own branch on top of the one before, and is still deployed separately. If the user can stop the
application and wants a single release, follow [references/data.md](references/data.md#a-single-release-with-downtime).

## Before the first release

Start from a clean git tree and keep the installed 1.x version for the first two steps.

1. Find how the application runs (containers, console, workers) and select a local or staging copy of its database,
   never production. Run the tests and record the result.
2. **Before editing code or updating any dependency**, back up that database and save the baseline in rule 1. Include
   row counts, queued messages, dead letters and the application's answers for real IDs. Keep this record outside the
   source tree. Use it to compare the results after every release.
3. Only after saving that baseline, move to the latest 1.x if needed and fix deprecations. Check the same data and
   read paths again before preparing release 1.

## Release 1: prepare, on 1.x

1. **Inventory.** Search the application for what [references/code-changes.md](references/code-changes.md) and
   [references/data.md](references/data.md) list, and read `SELECT real_stream_name, stream_name FROM event_streams`.
   Find every `EventStreamEmitter::emit()` call and the projection it is in: each wrote to a `projection_<projection name>`
   row of `event_streams`, which release 3 has to keep (rule 2).
   Report early what may block release 3: the platform (PHP 8.2+, Symfony 6.4+ or Laravel 11+, `doctrine/dbal` 4.2.3+, ORM 3
   with DoctrineBundle 2.12+), licences and removed features (rule 9). An AMQP distributed bus
   [moves to the Service Map](references/code-changes.md#amqp-distributed-bus) while still on 1.x. With `ecotone/data-protection`
   installed, do the [release 1 part for encrypted values](references/data.md#encrypted-values-data-protection).
2. **Schema.** Add the [schema changes](references/data.md#release-1-the-schema) as migrations.
3. **Projections.** Add a `#[ProjectionV2]` beside each v1 projection:
   [references/data.md](references/data.md#release-1-a-v2-projection-beside-each-v1-one).
4. **Prove it** (rule 8): the tests pass, and after the backfill and one more event both read models are equal.

## Release 2: switch, on 1.x

1. Compare both read models of each projection again and ask the user to do so in production. Stop if they differ.
2. Move the query handlers and every other read to the v2 projection, then remove the v1 projection class and its
   configuration: [references/data.md](references/data.md#release-2-only-v2).
3. **Prove it:** the read paths return what they returned before, and an event changes them once.

## Release 3: upgrade to 2.0

Start only when no v1 projection is left and release 1's schema is deployed.

1. **Rename.** `php <skill>/scripts/rename-imports.php src tests config` reports, `--write` applies. Commit. Then do the
   items it lists for changing by hand; it matches text, so an item you have already changed can stay on the list.
2. **Configuration and code.** [references/code-changes.md](references/code-changes.md), and the keys of
   [encrypted values](references/data.md#encrypted-values-data-protection).
3. **Streams.** Rule 2, before the first 2.0 boot against a database.
4. **Install.** Change every `ecotone/*` constraint to `^2.0` together and run `composer update 'ecotone/*' -W`. While
   2.0 has no stable release, Composer needs `^2.0@beta`, on every `ecotone/*` package it installs: require the indirect
   ones (`ecotone/ecotone`, `ecotone/enqueue`) too, because the flag does not reach them. Add
   `ramsey/uuid` when the application uses it: Ecotone no longer brings it in. Remove packages that no longer exist
   (`ecotone/lite-application`, `prooph/*`).
5. **Boot.** Delete Ecotone's and the framework's cache, run
   `php <skill>/scripts/rename-imports.php --check=vendor/autoload.php src tests config`, then list the consumers
   (`ecotone:list`). Every refusal at boot names its way out: fix it and repeat until it lists them. A clean
   boot does not prove the code is done: a removed method or a missing argument fails only when it is called, so finish
   the script's list first. `ecotone.deduplication.cleanup` is a new consumer of 2.0: run it as a
   worker, or keep scheduling `ecotone:deduplication:remove-expired-messages`.
6. **Migrate the database copy:** the [cutover](references/data.md#release-3-the-cutover).
7. **Tests.** [references/tests.md](references/tests.md).
8. **Prove it** (rule 8).

`<skill>` is the directory of this file. Copy nothing from it into the application.

## Rules

### 1. Record the stored data before changing anything
On the original 1.x version, record the row count of every Ecotone table and stream table, the messages waiting
in each queue and the dead letters. Save the answers of the application's own read paths (queries, console commands,
pages) for a few real IDs of each aggregate, saga and projection. On a copy with little data, create some first through the
application, and leave at least one message waiting in a queue and one in the dead letter. Leave new ones waiting again
right before the rehearsal of release 3, so that 2.0 handles messages written by 1.x.
- **Expected:** a baseline exists before the first edit, covering aggregates, sagas, projections, waiting messages and
  dead letters, and a database backup the upgrade can be repeated from (it does not hold broker messages: say how to
  create those again).
- **Verified by:** `eval:event-sourced-shop`

### 2. Point every 1.x event stream at its existing table
1.x stored the stream `orders` in the table `_<sha1('orders')>`. On 2.0 the stream name *is* the table name, so an
aggregate left as it was **boots without an error and reads an empty table: its whole history looks gone**. Give each
event-sourced aggregate with stored events the 1.x stream name, and say once for each stream that 1.x created it:

```php
#[EventSourcingAggregate]
#[Stream('orders')]                     // 1.x: #[Stream('orders')]
final class Order {}

#[EventSourcingAggregate]
#[Stream('App\Wallet\Wallet')]          // 1.x: no #[Stream]; the name was the class name
final class Wallet {}

final class EventStreams
{
    #[ServiceContext]
    public function createdByEcotone1(): array
    {
        return [                        // Ecotone\Api\EventSourcing\StreamConfiguration
            StreamConfiguration::createdByEcotone1('orders'),
            StreamConfiguration::createdByEcotone1('App\Wallet\Wallet'),
            StreamConfiguration::createdByEcotone1('projection_order_list'),
        ];
    }
}
```

An `EventSourcingConfiguration` that named a connection on 1.x gives it to
`StreamConfiguration::forDefault('<connection>')`; 2.0 refuses it in the old place. A stream without a connection of its own
follows `forDefault()`.

A projection that calls `EventStreamEmitter::emit()` wrote on 1.x to the stream `projection_<projection name>`. On 2.0
`emit()` writes to `ecotone_event_stream` unless the projection names its stream, so an emitting projection left as it was
**boots without an error and its new events land apart from the ones 1.x emitted**: whatever reads that stream never sees
them. Give each emitting projection the 1.x stream, with and without an Enterprise licence:

```php
#[Projection('order_list')]
#[FromAggregateStream(Order::class)]
#[EmitToStream('projection_order_list')]   // Ecotone\Api\EventSourcing\EmitToStream; createdByEcotone1() above
final class OrderList {}
```

`#[EmitToStream]` declares the stream as well: add no `#[Stream]` for it, and never put `#[Stream]` on a projection, which
2.0 refuses at boot. Versions up to 2.0.0-beta.17 have no `#[EmitToStream]`, so require a newer one.

Take the names from the `event_streams` table, not from the code, and account for every row of it. Keep an existing
`#[AggregateType]`; never add one whose value differs from the `_aggregate_type` the events carry.
- **Expected:** every event-sourced aggregate with stored events declares `#[Stream('<1.x name>')]` and has a
  `StreamConfiguration::createdByEcotone1('<1.x name>')` (or its rows are copied as `references/data.md` describes), no
  stream of 1.x is left without that configuration, and every projection calling `emit()` declares
  `#[EmitToStream('<its projection_... row of event_streams>')]` with the same configuration.
- **Verified by:** `eval:event-sourced-shop`

### 3. Replace v1 projections on 1.x, and keep the stream names of v2 ones
A v1 projection has no position on 2.0: its first event would replay the whole stream **on top of** the rows the read model
holds, and every sum would double. Replace it while still on 1.x: run a `#[ProjectionV2]` beside it, with a new name, a new
table and no effects besides that table, backfill it, compare, then remove the old one in release 2.

A `#[ProjectionV2]` continues on 2.0 from its stored position, which is kept under the stream name. It finds that position
only when the stream keeps its 1.x name and is configured with `StreamConfiguration::createdByEcotone1('<1.x name>')`.
Under a new name, or with the table named directly (`#[Stream('_<sha1>')]`) it **replays everything without an error**. Versions up to 2.0.0-beta.15 replay
in any case, so require a newer one.
- **Expected:** release 1 adds a v2 projection under its own name and table and leaves the v1 one in place; release 2
  removes v1; release 3 declares each stream by its 1.x name only, and no projection handles an event twice.
- **Verified by:** `eval:event-sourced-shop`

### 4. Only add to the database, and do it in release 1
Add the two `version` columns, the tables 2.0 needs and the index 2.0 creates on `enqueue` while the application runs on
1.x, which ignores them. Do not
drop or rename a 1.x table, do not run `ecotone:migration:database:delete`, and do not purge a queue: the unused 1.x tables
(`event_streams`, `projections`) and the read model of a removed v1 projection are what a rollback needs. List them in the hand-over for the user to drop later.
- **Expected:** release 1 adds `version` to `ecotone_document_store` (default 1) and `ecotone_projection_state` (default 0)
  where those tables exist, the 2.0 tables, and the index over `(queue, delayed_until)` on `enqueue` where the
  application has DBAL channels; release 3 changes no schema; nothing is dropped, truncated or purged.
- **Verified by:** `eval:event-sourced-shop`

### 5. Keep every stored name
Messages waiting in queues and the dead letter, events and documents refer to the application by name. Do not change, in
this upgrade, a channel name, an `endpointId`, a projection name, a routing key, a `#[NamedEvent]`, an
`#[AggregateType]`, or the class name or property of a message, event, aggregate or saga. An `endpointId` the upgrade
makes you *add* is free to choose, and so is the name of a v2 projection added in release 1; keep that one in release 3.
- **Expected:** the diff renames no channel, endpoint id, projection, event name or message class of the application.
- **Verified by:** `eval:event-sourced-shop`

### 6. Rename with the script, then check the calls that keep compiling but change meaning
The script covers the whole [namespace map](references/namespace-map-2.0.csv). What it cannot decide is dangerous because
PHP accepts it: `#[ServiceActivator('in', 'endpoint')]` renamed blindly to `#[InternalHandler('in', 'endpoint')]` turns
the endpoint id into an output channel. Name every argument after the first:
`#[InternalHandler('in', endpointId: 'endpoint')]`. The full list is in
[references/code-changes.md](references/code-changes.md#calls-that-still-run-but-mean-something-else).
- **Expected:** each positional `#[ServiceActivator]` argument keeps its meaning through a named argument, and
  `new Duration(...)`, `fromDateInterval()` and statement-form `with*()` calls are reviewed.
- **Verified by:** `eval:event-sourced-shop`

### 6a. Check the names of enabled module packages before deploying 2.0
Bootstrap rejects unknown entries in `enabledModulePackageNames`. Compare each name with `ModulePackageList`.
The old `asynchronous` package name is gone. Keep the module that supplies the channel, such as `dbal`.
- **Expected:** remove `asynchronous` from the enabled list and keep the asynchronous handlers and their channel.
- **Verified by:** `eval:obsolete-module-name`

### 7. Say which defaults changed, and keep the old one only where the application depends on it
Review the [changed defaults](references/code-changes.md#defaults-that-changed) against the handlers. The one to look for:
commands and asynchronous handlers now retry 3 times by default, so a handler that calls a payment provider or sends mail
can do it again. Do not switch everything back to 1.x behaviour; take the 2.0 default unless a handler depends on the old
one, and report the choice.
- **Expected:** the hand-over names the instant retries, the handlers with external effects they touch, and the
  decision taken; no default is switched back without a reason from the application's code.
- **Verified by:** `eval:event-sourced-shop`

### 7b. Include payloads in consumer failure logs only when needed
In 2.0 a consumer failure log omits the `payload` context key by default. If an alert reads that key, add
`->withPayloadInFailureLogs()` to the existing `ServiceConfiguration` returned from a `#[ServiceContext]` method.
- **Expected:** the answer explains the default and preserves the service's other settings when enabling payloads.
- **Verified by:** `eval:consumer-failure-logs`

### 8. Prove the upgrade with the recorded baseline
Release 3 is finished when all of these were run on the migrated copy, not when the application boots. Releases 1 and 2
need the first, the third and the last:
- the read paths of rule 1 return the same answers, and the row counts match;
- a new command on an *existing* aggregate and saga succeeds and continues its history;
- the read model of *every* projection, v1 and v2, equals its baseline, and one new event then changes it exactly once:
  a lost position shows only when the projection handles its next event;
- an event emitted by a projection after the upgrade is read from its `projection_<name>` stream beside the ones 1.x
  emitted, and a projection reading that stream handles it once, continuing from its stored position;
- each consumer handles the messages queued by 1.x, and a 1.x dead letter is replayed;
- values encrypted by 1.x, in events and in messages, read as their recorded plaintext;
- the test suite passes with at least as many tests as before.

A difference is a defect to explain, not a number to update.
- **Expected:** the final report shows before and after values for stored data, queued messages and dead letters, and
  says plainly what was not verified.
- **Verified by:** `eval:event-sourced-shop`

### 9. Ask before removing a feature or choosing for the user
Some features need an Ecotone Enterprise licence on 2.0, and some have no replacement
([references/code-changes.md](references/code-changes.md#features-that-need-a-licence-or-are-gone)). Do not delete one to
make the application boot, do not invent a licence key. Multi-tenancy and the Service Map, which replaces the AMQP
distributed bus, are the two usual ones: say that they require Ecotone Enterprise and that the user can write to
support@simplycodedsoftware.com for a trial licence. Finish everything else, then present the choices. Ask as well
when rebuilding a projection would repeat an effect outside the database, and before touching any shared or production
system. A feature that runs without a licence is not turned into a question: a projection run with
`ProjectionRunningConfiguration::createPolling('x')` becomes `#[Polling(endpointId: 'x')]` on the projection class, which
is open source on a global projection. Import the attribute with `use Ecotone\Api\Attribute\Polling;`.
- **Expected:** a feature refused with `LicensingException` is reported with its options (licence, with support@simplycodedsoftware.com
  named for a trial, or the named alternative) and is not silently removed; a polling projection keeps polling with
  `#[Polling]` and is not said to need a licence.
- **Verified by:** `eval:licensed-features`, `eval:polling-projection`

### 10. Hand over each release so the user can deploy it
Leave a file or a pull request description per release with: the migration statements in the form the application uses for its
own migrations, the deployment order, what to check in production before the next release, how to roll back, the
changes in behaviour, the 1.x tables that can be dropped later, and what was not verified. The orders are in
[references/data.md](references/data.md).
- **Expected:** each release has its own hand-over; the one of release 3 stops every 1.x process before
  it starts 2.0 workers and traffic; the report ends by naming the next release and the condition for it.
- **Verified by:** `eval:event-sourced-shop`

## References

- [references/data.md](references/data.md) - stored data: streams, projections, documents, snapshots, queues, the
  steps of each release. Read first.
- [references/code-changes.md](references/code-changes.md) - configuration, connections, renamed and removed API, silent
  changes, defaults, licences. Read for release 1's inventory and for release 3.
- [references/tests.md](references/tests.md) - moving `EcotoneLite` tests. Read for release 3.
- [references/namespace-map-2.0.csv](references/namespace-map-2.0.csv) - old and new class names, read by the script.
