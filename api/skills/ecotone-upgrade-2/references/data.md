# Stored data

What an application stored on 1.x, and what 2.0 needs to keep using it. SQL is for PostgreSQL; quote identifiers with
backticks on MySQL and MariaDB.

| Stored on 1.x | On 2.0 |
|---|---|
| `_<sha1>` event stream tables | read and appended to as they are, once the stream is configured with `StreamConfiguration::createdByEcotone1()`; tables of the `simple` strategy on MySQL and MariaDB [need three columns first](#streams-of-the-simple-strategy-on-mysql-and-mariadb) |
| `event_streams` | not read any more; keep until the upgrade is accepted |
| `projections` (v1 positions) | not read any more; v1 projections are replaced on 1.x in releases 1 and 2 |
| `ecotone_projection_state` (v2 positions) | kept; needs a `version` column; the positions are found [under the stream's 1.x name](#release-3-the-cutover) |
| `ecotone_document_store` (documents, document-store aggregates and sagas, snapshots, and in the collection `ecotone_consumer_positions` the offsets of RabbitMQ stream consumers) | kept; needs a `version` column |
| aggregate snapshots | ignored until the aggregate reaches its next snapshot threshold and writes a new one. Until then each load replays its events and logs the warning `Snapshot ignored to self-heal system`: expect it in the logs, and slower loads of aggregates with long streams |
| `enqueue` (waiting messages) | kept, except [PHP-serialized messages holding an Ecotone class](#messages-to-drain-on-1x); gains [one index](#release-1-the-schema) for delayed messages, which `ecotone:migration:database:setup` does not add to a table that exists |
| `ecotone_error_messages` (dead letters) | kept; three new columns are needed only for `#[PartitionDeadLetter]`, and `ecotone:migration:database:setup --missing --sql` gives them once it is used |
| values encrypted by `ecotone/data-protection` | read with their 1.x key and left as they are; [the keys need a check first](#encrypted-values-data-protection) |
| `ecotone_deduplication` | kept, no change |
| queues on RabbitMQ, SQS, Redis, Kafka | kept, no change, as long as channel names and endpoint ids stay; [three kinds of messages](#messages-to-drain-on-1x) have to be handled on 1.x first |

## Event streams

List the streams and compare the list with the aggregates:

```sql
SELECT real_stream_name, stream_name FROM event_streams;
```

`real_stream_name` is the 1.x stream name; `stream_name` is the table, `_` followed by the sha1 of the name.

Every stream below also gets `StreamConfiguration::createdByEcotone1('<real_stream_name>')`
(`Ecotone\Api\EventSourcing\StreamConfiguration`), returned from a `#[ServiceContext]` method: it leads the name to the table.

- **A row that belongs to an aggregate:** `#[Stream('<real_stream_name>')]` on the aggregate
  (`Ecotone\Api\EventSourcing\Stream`). Nothing is copied.
- **A row named `projection_<projection name>`:** 1.x wrote the events of `EventStreamEmitter::emit()` there. Put
  `#[EmitToStream('projection_<projection name>')]` (`Ecotone\Api\EventSourcing\EmitToStream`) on the
  projection that emits, with the name copied from `real_stream_name`: a projection renamed since has a row under its old
  name. `emit()` then keeps appending to that table, with and without a licence, and a projection reading the stream with
  `#[FromStream('projection_<projection name>')]` continues from its position. Without the attribute `emit()` writes to
  `ecotone_event_stream`. Nothing is copied.
- **A row written by `EventStreamEmitter::linkTo()` or `EventStore::appendTo()`:** declare the stream with
  that configuration alone; it needs no `#[Stream]`.
- **One row per aggregate instance (`App\Order-123`):** the application used `withStreamPerAggregatePersistenceStrategy()`.
  No attribute can address these tables. Leave the aggregate on the default stream and copy the rows, in the order they
  were recorded, after `ecotone:migration:database:setup --initialize`:

  ```sql
  INSERT INTO ecotone_event_stream (event_id, event_name, payload, metadata, created_at)
  SELECT event_id, event_name, payload, metadata, created_at
  FROM (SELECT * FROM "_<sha1 of instance 1>" UNION ALL SELECT * FROM "_<sha1 of instance 2>") AS recorded
  ORDER BY created_at, no;
  ```

  Compare the counts before going on. `#[ProjectionV2]` projections that read these streams lose their position with the
  move, so rebuild them too.
- **No `event_streams` row but an `#[EventSourcingAggregate]`:** it has no events yet; it may use the default stream.

Remove from `EventSourcingConfiguration`: every `with...PersistenceStrategy...()` call, `withWriteLockStrategy()`,
`withInitializeEventStoreOnStart()`, `withEventStreamTableName()`, `withProjectionsTableName()`. Do not pass the name of
`withEventStreamTableName()` to `StreamConfiguration::forDefault(tableName: ...)`: the first named the catalogue, the second
names the table events are stored in. Replace `EventStore::create($stream, $events)` with `appendTo($stream, $events)`.

### Streams of the `simple` strategy on MySQL and MariaDB

`withSimpleStreamPersistenceStrategy()`, globally or for one stream, created tables without the `aggregate_*` columns 2.0
selects by, so loading an aggregate fails with `Unknown column 'aggregate_type'`. These are the tables without them:

```sql
SELECT real_stream_name, stream_name FROM event_streams WHERE stream_name NOT IN (
    SELECT table_name FROM information_schema.columns WHERE table_schema = DATABASE() AND column_name = 'aggregate_version');
```

For each one an aggregate is stored in, look for versions recorded twice, which `simple` never refused:

```sql
SELECT JSON_EXTRACT(metadata, '$._aggregate_type') AS type, JSON_EXTRACT(metadata, '$._aggregate_id') AS id,
       JSON_EXTRACT(metadata, '$._aggregate_version') AS version, COUNT(*)
FROM `_<sha1>` WHERE JSON_EXTRACT(metadata, '$._aggregate_version') IS NOT NULL GROUP BY 1, 2, 3 HAVING COUNT(*) > 1;
```

Show the user every row found: which event is right is their decision. Then add this to the migrations of release 1; 1.x names
the columns it inserts, so it keeps working:

```sql
ALTER TABLE `_<sha1>`
    ADD COLUMN aggregate_version INT(11) UNSIGNED GENERATED ALWAYS AS (JSON_EXTRACT(metadata, '$._aggregate_version')) STORED,
    ADD COLUMN aggregate_id VARCHAR(150) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin GENERATED ALWAYS AS (JSON_UNQUOTE(JSON_EXTRACT(metadata, '$._aggregate_id'))) STORED,
    ADD COLUMN aggregate_type VARCHAR(150) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin GENERATED ALWAYS AS (JSON_UNQUOTE(JSON_EXTRACT(metadata, '$._aggregate_type'))) STORED,
    ADD UNIQUE KEY ix_unique_event (aggregate_type, aggregate_id, aggregate_version),
    ADD KEY ix_aggregate_no (aggregate_type, aggregate_id, no);
```

It rebuilds the table and blocks writes meanwhile: for a large one suggest `gh-ost` or `pt-online-schema-change`. Keep the
columns nullable, events without an aggregate share the table. Streams no aggregate is stored in need nothing, and neither
does PostgreSQL. A table of the application's own strategy (`withCustomPersistenceStrategy()`) needs the columns `event_id`,
`event_name`, `payload`, `metadata`, `created_at`, a `no` in recording order, and on MySQL and MariaDB these three.

## How stored values are read

| Value in an event, document or message | Written by 1.x | On 2.0 |
|---|---|---|
| enum with a `#[Converter]` | by the converter | read and written by it |
| enum without one | `{"name":"Active","value":"active"}`, which 1.x could not read back into the enum either | written as `"active"`; the old form does not read into the enum, so add a converter that accepts both |
| `DateTimeInterface` | `2021-01-01T12:00:00+00:00` | reads; new ones have microseconds, `2021-01-01T12:00:00.000000+00:00` |
| `null` property | left out | reads; new ones are written as `null` |
| type two converters match | either could win | the one for the more specific type wins: check that it reads what the other wrote |

Handlers taking the payload as an `array`, raw SQL on a payload and other services therefore meet both forms. Look in them
for a fixed date format and for `array_key_exists()`.

Prove it in the rehearsal of release 3 by reading everything once with 2.0: iterate `EventStore::load('<stream>')` for
every stream and `DocumentStore::getAllDocuments('<collection>')` for every collection, which convert each stored value, and let the
consumers handle the waiting messages. One old event type that no longer converts stops its projection or aggregate.

## Encrypted values (data protection)

Applies when `ecotone/data-protection` is installed and the code has `#[Sensitive]`, `#[WithEncryptionKey]`,
`DataProtectionConfiguration` or `ChannelProtectionConfiguration`. 2.0 writes a new format and always reads the one of 1.x, as long
as it finds the key. It rewrites nothing. Never print or commit a key, and do not replace one in this upgrade.

**Release 1, on 1.x** (each of these works on 1.x):

- Compare every key name in `#[WithEncryptionKey]` and `ChannelProtectionConfiguration` with the names configured in
  `create()` and `withKey()`. For a name that is not configured, 1.x silently used the default key and 2.0 refuses to boot. Remove the
  name, or register the **same old default key** under it; a new key would make what is stored unreadable.
- `#[Sensitive]` classes handled on a Symfony Messenger channel are refused on 2.0. Move those handlers to a channel Ecotone
  serializes (DBAL, AMQP, SQS, Redis, Kafka) and empty the Messenger channel with the 1.x workers. Deploy the new
  channel beside the old one, with a worker for each, until the old one is empty.
- `ChannelProtectionConfiguration` on a dynamic or Symfony Messenger channel is refused on 2.0, and encrypted nothing on 1.x:
  remove it, protect the channels a dynamic one sends to, and tell the user what was left unprotected.
- `composer require ecotone/jms-converter` when the application uses it and has it only through `ecotone/data-protection`, which
  no longer brings it in. Keep the constraint on 1.x.

**Release 3, on 2.0:**

- Keep every 1.x key under its name. A value whose class or channel names no key is read with the key passed to
  `DataProtectionConfiguration::create()`, **not** with the default. When the 1.x default was a later `withKey(..., asDefault: true)`, name it:

  ```php
  DataProtectionConfiguration::create('2024', $first)
      ->withKey('2025', $second, asDefault: true)
      ->withBackwardCompatibilityKeyFor1x('2025')
  ```

  It only chooses that key; reading the 1.x format needs no switch. With `createWithKeysFrom()` set it as well, before the
  service's default key is rotated.
- Every service reading a protected channel or stream runs 2.0 before any of them writes to it: 1.x cannot read the new format.
  Services that both read and write one have to be stopped together. A 1.x consumer that meets a 2.0 value fails with
  `WrongKeyOrModifiedCiphertextException: Ciphertext has invalid hex encoding.`; the message is not lost if the channel has
  a dead letter: replay it once that consumer runs 2.0.
- There is no plain rollback once 2.0 has written encrypted values. 1.x needs the backup, and cannot handle messages 2.0
  left on a broker. Say so in the hand-over.
- The rehearsal loads encrypted events, documents and waiting messages too, at least one per key name. Look at the values: they
  have to be the recorded plaintext. A wrong key fails with a message naming it.

`#[DataSubjectId]` and `DataSubjects::forget()` are new in 2.0 and not part of the upgrade. When the user wants them: create
`ecotone_data_subject_keys` first (`ecotone:migration:database:setup --initialize --feature=data_subject_keys`), use a neutral id such as
a UUID because it stays readable in every stored value, and tell them that `forget()` does **not** erase values written by 1.x, which are
encrypted with the shared key. For an erasure request those have to be handled separately; ask the user how.

## Projections

| 1.x | 2.0 (`Ecotone\Api\Projecting`) |
|---|---|
| `#[Projection('x', fromStreams: Order::class)]` | `#[Projection('x')] #[FromAggregateStream(Order::class)]` |
| `#[Projection('x', fromStreams: 'orders')]` | `#[Projection('x')] #[FromAggregateStream(Order::class)]` when `Order` owns the stream, otherwise `#[FromStream('orders')]` |
| `fromCategories: Order::class` | `#[FromAggregateStream(Order::class)]` |
| `fromAll: true` | no equivalent: name each stream with a `#[FromStream]` or `#[FromAggregateStream]` |
| `#[ProjectionV2('x')]` | `#[Projection('x')]` |
| `#[FromStream(Order::class)]`, and `#[FromStream('orders')]` when `Order` owns that stream | `#[FromAggregateStream(Order::class)]` |
| `#[ProjectionState] array $state` | `#[ProjectionState] array $state = []`: a default is required |
| `ProjectionRunningConfiguration::createEventDriven('x')` | delete it; this is the default |
| `ProjectionRunningConfiguration::createPolling('x')` | `#[Polling(endpointId: 'x')]` on the projection class: no licence needed |

Two handlers of a projection for the same event are refused: merge them. A pattern such as `'order.*'` is refused too: type
the handler on a union of the events, on an interface they share, or on `object`. `ProjectionManager` is gone: use the console commands below, and `#[ProjectionStateGateway]` to read
a projection's state.

These are the changes of release 3. The releases before it are below.

## Documents

`DocumentStore::updateDocument()` and `upsertDocument()` take a required fourth argument, the version being replaced:

- `DocumentStore::LAST_WRITE_WINS` for a cache or a projection's own document with a single writer (the 1.x behaviour);
- the result of `getDocumentVersion($collection, $id)`, read before the document, where two writers can meet.

An aggregate or saga with several `#[Identifier]` properties was kept under the last one and is not found there any more: write
each document of its collection `aggregates_<class name>` again under the JSON object of all its identifiers, in alphabetical
order of their names. Ignore underscores and ASCII case when sorting, breaking ties by the original names. Write the values
as strings. For example, venue B and number 7 give `{"number":"7","venue":"B"}`.
The other aggregates and sagas kept in the document store load and save without a change, with one difference: creating one under an id that
is already stored replaced it in 1.x and throws `ConcurrencyException` now. Look for factory methods that rely on it, for
example a message handled twice, and give them a non-static handler for the existing one. Adding `#[Version]` turns on a check for concurrent
saves; it adds a property to the stored document, so leave it as a suggestion. For an Eloquent aggregate that already has
`#[Version]`, add the integer column of that name with default 0.

## Release 1: the schema

Every statement only adds, and 1.x keeps working with all of them in place. Put them into the migration tool the application
already uses (Doctrine Migrations, Laravel migrations), or a SQL file when it has none:

```sql
ALTER TABLE ecotone_document_store ADD COLUMN version INTEGER NOT NULL DEFAULT 1;
ALTER TABLE ecotone_projection_state ADD COLUMN version INTEGER NOT NULL DEFAULT 0;

CREATE TABLE IF NOT EXISTS ecotone_event_stream (
    no BIGSERIAL,
    event_id UUID NOT NULL,
    event_name VARCHAR(255) NOT NULL,
    payload JSON NOT NULL,
    metadata JSONB NOT NULL,
    created_at TIMESTAMP(6) NOT NULL,
    PRIMARY KEY (no),
    UNIQUE (event_id)
);
CREATE UNIQUE INDEX IF NOT EXISTS ix_ecotone_event_stream_95cb5bbc_unique_event ON ecotone_event_stream
    ((metadata->>'_aggregate_type'), (metadata->>'_aggregate_id'), (metadata->>'_aggregate_version'));
CREATE INDEX IF NOT EXISTS ix_ecotone_event_stream_95cb5bbc_aggregate ON ecotone_event_stream
    ((metadata->>'_aggregate_type'), (metadata->>'_aggregate_id'), no);

CREATE INDEX IF NOT EXISTS enqueue_queue_delayed_until_idx ON enqueue (queue, delayed_until);
```

- `ecotone_document_store`: where the application has the table. `ecotone_projection_state`: where it has the table, or
  gets a first v2 projection in this release. 1.x creates it without the column, so create it first
  (`ecotone:migration:database:setup --initialize`), then add the column.
- Streams of the `simple` strategy on MySQL and MariaDB: the columns [above](#streams-of-the-simple-strategy-on-mysql-and-mariadb).
- `enqueue`: where the application has the table, which is where it uses DBAL channels. 2.0 creates the table with
  this index and never adds it to a table that exists, and `--missing --sql` does not print it, so add it here. It is
  what Ecotone Pulse reads the delayed messages and the depth of a channel through; without it both read the whole
  table. Name it `<table name>_queue_delayed_until_idx`. On MySQL write `CREATE INDEX enqueue_queue_delayed_until_idx
  ON enqueue (queue, delayed_until)`: MySQL has no `IF NOT EXISTS` for an index. On PostgreSQL a plain `CREATE INDEX`
  blocks sends to the table while it builds: where the table holds many messages, run `CREATE INDEX CONCURRENTLY` in a
  migration that is not wrapped in a transaction.
- `ecotone_event_stream`: with event sourcing. The statements are for PostgreSQL. On MySQL and MariaDB print them from a
  throw-away branch on 2.0: `ecotone:migration:database:setup --missing --sql`.
- On 2.0 that command also gives the `ALTER TABLE` for a missing `version` column. On 1.x it checks tables only, so check
  the columns yourself: `SELECT table_name FROM information_schema.columns WHERE column_name = 'version'`.
- Use the table names the application configured. On a multi-tenant application, run them in every tenant's database.

## Release 1: a v2 projection beside each v1 one

Copy the projection class and change four things: the attribute, the name, the table, and the reads. This is 1.x code:
`ProjectionV2` is in `Ecotone\Projecting\Attribute`, `FromStream` in `Ecotone\EventSourcing\Attribute`.

```php
#[ProjectionV2('wallet_balance_v2')]   // v1: #[Projection('wallet_balance', fromStreams: Wallet::class)]
#[FromStream(Wallet::class)]
final class WalletBalanceV2Projection { /* the same handlers, writing to wallet_balance_v2 */ }
```

- A new name **and** a new table in every statement, `#[ProjectionInitialization]`, `#[ProjectionReset]` and
  `#[ProjectionDelete]` included. Two projections writing to one table double its rows.
- Leave the `#[QueryHandler]`s on the v1 class, and give asynchronous handlers a new `endpointId`.
- Leave out every effect besides the table (an e-mail, an HTTP call, a command, `EventStreamEmitter`): the backfill would
  repeat it for every stored event. Release 2 moves it; ask the user how when events are emitted to a stream.
- Event handlers with a pattern (`'order.*'`) or two handlers for the same event: write one handler per event now, 2.0 refuses both.
- `#[ProjectionState]` parameters get a default (`array $state = []`).
- A global `#[ProjectionV2]` needs no licence. `fromAll: true` has no v2 form: name the streams.

Deploy, then for each new projection:

```
ecotone:projection:init wallet_balance_v2
ecotone:projection:backfill wallet_balance_v2
```

Both print nothing on success, and repeating them is harmless. A projection also catches up by itself on the first event
after the deployment, inside the request or worker that caused it: with a long stream, run the backfill before opening the
traffic. From then on every event reaches both projections.

Check, on the copy and then in production: both tables return the same rows (`EXCEPT` in both directions, leaving out
columns such as `updated_at`), also after new events. Compare while nothing is being written, or repeat until equal.
Rollback: deploy the previous version; the additions stay and are ignored.

## Release 2: only v2

- Move the `#[QueryHandler]`s, with their routing keys unchanged, and every other read of the old table to the v2 projection.
  Move the effects left out in release 1 as well: they run only for events after the switch.
- Delete the v1 class and its `ProjectionRunningConfiguration`. If it was asynchronous or polling, drain its channel and stop
  its consumer first: a message waiting for a handler that is gone fails.
- Change the old projection name in the README, CI and deployment scripts: `ecotone:es:reset-projection wallet_balance` is
  `ecotone:projection:rebuild wallet_balance_v2`, on 1.x already.
- Do not run `ecotone:es:delete-projection` and keep the old table: with them, rolling back to release 1 lets the v1
  projection continue from its own position and catch up. Drop both after release 3.

## Release 3: the cutover

Rehearse it on the copy. Do not run 1.x and 2.0 side by side.

1. Stop the traffic that writes and let the 1.x workers empty the queues named in
   [messages to drain](#messages-to-drain-on-1x). Then stop the workers and back up the database. Other queues may hold
   messages; 2.0 handles them.
2. Deploy the new code with Ecotone's cache cleared (`var/cache/<env>/ecotone` on Symfony,
   `storage/framework/cache/data/ecotone` on Laravel).
3. `ecotone:migration:database:setup --missing` lists nothing when release 1 was complete. Then
   `ecotone:migration:database:setup --initialize` and `ecotone:projection:init --all`, which print `Created` for what is
   already there too and touch no existing row. Nothing is created while messages are handled any
   more, so add both to seed scripts, CI and the README for new environments. A new `_<sha1>` table afterwards means the
   name in a `createdByEcotone1()` is misspelled.
4. Compare the read paths with the baseline and the [stored positions](#positions-of-projectionv2) with the code, then start the workers and open the traffic.

Standalone `EcotoneLite`, without a console:
`$messagingSystem->getServiceFromContainer(DatabaseSetupManager::class)->initializeAll()` and
`$messagingSystem->runConsoleCommand('ecotone:projection:init', ['all' => true])`.

Rollback: before traffic opens, deploy release 2 again; it continues where it
stopped. Once 2.0 has written data, restore the backup instead: 1.x reading it is not tested, and it
cannot read [encrypted values](#encrypted-values-data-protection) of 2.0 at all. To rehearse it, check out
the branch of release 2, run `composer install` and clear the cache.

### Messages to drain on 1.x

2.0 handles what 1.x queued, except:

- **the AMQP distributed bus**: 2.0 does not read the `distributed_<service name>` queues. Move to the Service Map on 1.x
  ([code-changes.md](code-changes.md#amqp-distributed-bus)) and empty them;
- **PHP-serialized messages that hold an Ecotone class**, `TimeSpan` or `Duration` above all: the classes have new names, so the
  message cannot be unserialized. This concerns channels and dead letters with the content type
  `application/x-php-serialized`, the default without `ecotone/jms-converter`. Search the message classes for Ecotone types;
  where there is one, empty the channel, and replay or delete such dead letters;
- **messages of `#[Sensitive]` classes on Symfony Messenger channels**: 2.0 refuses to boot with their handlers there
  ([encrypted values](#encrypted-values-data-protection)).

### Positions of `#[ProjectionV2]`

Nothing is copied. Both versions keep a position under the stream name, `order_stream=4:;`, so a projection continues where
1.x stopped, as long as three things hold:

- Ecotone is newer than 2.0.0-beta.15, which looked global positions up under the table name and replayed everything;
- every stream keeps its `real_stream_name` and is configured with `StreamConfiguration::createdByEcotone1('<real_stream_name>')`,
  without naming the `_<sha1>` table;
- projection names and `#[AggregateType]` values stay.

A position that is not found raises no error: totals double, and a read model filled with `INSERT` makes the application's
next command fail on a duplicate key. Compare the names before opening the traffic:
`SELECT projection_name, last_position FROM ecotone_projection_state` shows only names declared in the code (a
`#[Partitioned]` projection has one row per aggregate, with the stream name in `partition_key`). After the first event the
value has moved by that event and the read model changed once.

## A single release with downtime

When the user prefers one release, do release 3 with the schema changes added after step 2 of the cutover, and keep the v1
projections under their names as 2.0 `#[Projection]`s. Empty the channels of asynchronous v1 projections with the 1.x
workers before they stop: their waiting messages name handlers that do not exist on 2.0. After `ecotone:projection:init --all` and before any event, run
`ecotone:projection:rebuild <name>` for each **former v1** projection. It calls `#[ProjectionReset]`, which has to empty
everything the projection writes, then replays every stored event; the application is down meanwhile, and an e-mail or HTTP
call in a handler happens again for every event. Never rebuild the former v2 ones: they continue from their position.
