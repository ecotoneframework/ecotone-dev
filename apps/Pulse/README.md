# Ecotone Pulse

Ecotone Pulse is a dashboard for Ecotone services. Pulse asks every service for one snapshot over the
Distributed Bus, the service replies, and Pulse keeps the reply for 60 seconds in its own internal PostgreSQL database.

Pulse is an **Ecotone Enterprise** application. It does not start without `ECOTONE_LICENCE_KEY`.

> **There is no authentication.** Anyone who can reach Pulse can see every service it manages. Run it behind your own
> network protection or ingress authentication (VPN, private network, reverse proxy with SSO).
>
> Every `POST` is refused with `403` when the browser's `Sec-Fetch-Site` is not `same-origin`/`none`, or its `Origin` host differs from the host Pulse is served on, so another site cannot make a visitor's browser replay or delete dead letters; requests carrying neither header (scripts) are served. When `Sec-Fetch-Site` is present it decides alone; `Origin` is compared with the request host only when it is absent. Behind a reverse proxy set `TRUSTED_PROXIES` (comma-separated proxy addresses or CIDRs, or `REMOTE_ADDR`) so Pulse reads `X-Forwarded-Host`/`-Proto`/`-Port`, and optionally `TRUSTED_HOSTS` (a host regular expression such as `^pulse\.example\.com$`; default: any).

## Quick start

To see Pulse with two services that already run, start the Ecotone demo from the repository root: a Symfony ticketing
service and a Laravel storefront talking over the Distributed Bus, with Pulse, RabbitMQ and Jaeger beside them. It needs
no licence key, because it runs on Ecotone's testing licence:

```bash
docker compose -f demo/docker-compose.yml up -d --build
```

Open http://localhost:8080 once `docker compose -f demo/docker-compose.yml ps` shows every container healthy. The dashboard
links directly to traces, failed messages, flows and routing. Open **Display options** to change the theme or adjust help and warnings.
The **Services** page shows `ticketing` and `storefront` as **Connected**, and a rush of buyers started from the storefront
(http://localhost:8000) fills **Dead letters**, **Traces**, the projections and the flow graph. [demo/README.md](../../demo/README.md)
walks through it. The demo runs on Ecotone's testing licence unless you pass `ECOTONE_LICENCE_KEY`: a service on the
testing licence shows "Testing licence" where a service on its own key shows the day its licence expires. Your own
services need your Ecotone Enterprise key ([trial](https://ecotone.tech/pricing)).

To manage your own services, run Pulse with three settings (the broker of your services and their names):

```bash
docker build -f apps/Pulse/Dockerfile -t ecotone-pulse .     # from the repository root, once
docker run -p 8080:8080 --network <the network your broker is on> -e ECOTONE_LICENCE_KEY=<your key> \
    -e PULSE_TRANSPORT_DSN=amqp://guest:guest@rabbitmq:5672 -e PULSE_SERVICES=orders,billing ecotone-pulse
```

`rabbitmq` is the broker host as that network sees it; use the DSN your services use. Without `ECOTONE_LICENCE_KEY` the container stops with a message that names it, and `down` of the compose example works without it.

Then open **Connect** in the navigation (`/connect?service=orders`): it generates the `#[ServiceContext]` class for Ecotone Lite, Symfony
and Laravel with this Pulse's names and the channel builder of your transport, and the `PULSE_SERVICES` entry. A service that
does not answer shows **Unreachable**; its page (`/services/orders`) lists what `ecotone:pulse:doctor` found (broker reachable, login,
channel) and the same snippet.

## How it works

```
 browser ──▶ Pulse (web) ──request + tracing id──▶ broker ──▶ service
                │                                              │ reply (ecotone.pulse.snapshot_received)
                │ waits up to 20s (TracingGateway)             ▼
                │                                            broker
 Pulse (consumer, same container) ◀── Pulse channel ──────────┘
                │
                └──▶ internal PostgreSQL (snapshots, query cache, flow tracking)
```

One container runs everything: the web server ([FrankenPHP](https://frankenphp.dev)), the reply consumer
(`bin/console ecotone:run <PULSE_CHANNEL>`, one per connection) and the periodic refresh (`bin/console ecotone:pulse:refresh`).

### Internal storage

Pulse keeps its own state (the latest sections of every service's snapshot, the request bookkeeping of every service, the cache of trace queries
and its flow tracking spans) in a **PostgreSQL 15 the container runs itself**, in memory. The entrypoint creates it on
every start in `/dev/shm` (or in `PULSE_INTERNAL_DATABASE_DIR`), listening only on `127.0.0.1:5433`, with `fsync`,
`synchronous_commit` and `full_page_writes` off, then `ecotone:pulse:setup` creates Pulse's tables and
`ecotone:migration:database:setup --initialize` the Ecotone ones. It is **not a volume** and lives only as long as the
container runs: a restart or a redeploy starts it empty, and the next page view asks the services again. Docker gives a
container 64 MB of `/dev/shm`; with less than 256 MB free the entrypoint keeps the data on the container's disk instead and
says so, so give Pulse `shm_size: 512m` (Compose) or `--shm-size=512m` (`docker run`), as `docker-compose.example.yml` does.

The web server, the reply consumers and the refresh write at the same time. A change to one service's snapshot or to
one query takes a transaction-scoped advisory lock on that service or query only, so writes to different services never
wait for each other, and a statement waits at most 5 seconds (`lock_timeout`) for a lock another process holds.

To keep the state in a PostgreSQL of your own instead, set `PULSE_INTERNAL_DATABASE_DSN` (or `PULSE_INTERNAL_DATABASE_DSN_FILE`)
to it, for example `pgsql://pulse:secret@database:5432/pulse`; the entrypoint then starts no database. Pulse refuses any
other kind of database there.

The internal database is the default DBAL connection of Pulse. When `PULSE_TRANSPORT_DSN` is a database (`pgsql://`,
`mysql://`, `sqlite://`), the Distributed Bus channels use a separate connection, so the queue and deduplication tables
are created on that database and never in the internal one. Flow tracking in Pulse keeps its own spans for 15 minutes.

### What travels in a snapshot

A snapshot is a set of named sections (`overview`, `flowGraph`, `topology`, `packages`, `consumers`, `channels`,
`projections`, `deadLetters`, `tracing`, `setup`, `gathering`). Pulse stores each section on its own row with the digest
the service reported for it, so only what changed is sent and written:

* A snapshot request carries `{"known": {"<section>": "<digest>"}}`, the digests Pulse holds. The reply lists the digest of
  every section in `digests` and carries only the sections whose digest differs. The flow graph, the packages and the
  rest of what a deploy decides are therefore sent once, and again only after a deploy changed them; `{}` asks for every section.
* A section can tell that nothing changed without being read in full: the dead letters are identified by their count
  and their latest hundred failures, the ones Pulse lists, so a service whose dead letters did not change neither scans
  the whole store nor sends them. A removal and an arrival that cancel out in the count, both older than the latest
  hundred, show in the group counts once any later dead letter changes.
* A snapshot with sections is schema version 2. Pulse and its services are upgraded together: Pulse rejects a reply of
  another schema version with a message naming both versions.
* The reply to an action carries only what the action changed and says so with `partial: true`: a rebuild or backfill
  carries `projections` and `gathering`, a dead letter replay or delete carries `deadLetters` and `channels`, a gathering
  release or discard carries `gathering`. Pulse keeps every other section as it holds it, and what else the action
  moved (a projection a released group completes, a channel a synchronous rebuild filled) arrives with the next snapshot.
* A reply that is not partial is the whole truth: a section it neither carries nor lists in `digests` is one the
  service no longer reports, and Pulse drops it.

### Awaited replies

Every request a browser triggers is sent with a fresh tracing id and the request then waits for the reply that carries it
back, with `TracingGateway::isCompletedWithin($tracingId, Duration::seconds(20), destination: <Pulse's reply handler>)`:
the Refresh button, a dead letter replay or delete, a trace list or trace detail (query), and a page view that finds a
snapshot older than 60 seconds. The page renders the **fresh** result in the same response, with no Waiting state and no
auto-refresh. Several services share one 20 second budget: they are asked at the same time, each request has its own tracing id, and the
wait ends when every reply was processed, so a fast service never makes the page stop waiting for a slow one (a framework call that
names a destination counts it reached on the first processed reply, which is why Pulse never shares a tracing id between requests). A reply that has not arrived within 20 seconds renders as before: the service is shown as asked again (or Waiting, once its last answer is older than 60 seconds), the page
refreshes itself until the reply is in, and after `PULSE_REPLY_TIMEOUT` it is Unreachable. The reply continues Pulse's
trace whether or not the service tracks its own flows.

* A page view sends a snapshot request to every service whose snapshot is older than 60 seconds. The check and the
  bookkeeping of the request run in one transaction holding a lock on that service before the request is sent, so concurrent page views send one
  request per service. A request that timed out is sent again by the next view; within 60 seconds of a Connected snapshot
  no new request is sent. While waiting for a reply, the page keeps showing the service's previous snapshot.
* A request Pulse sent that the service refuses or fails (an unknown projection, an unadvertised tenant, a missing table) is never retried as a message or written to the service's dead letters: the service answers it with a failure reply, and Pulse shows the service's message as an error notice on the page where the action was taken (projections, dead letters, traces), or on the home board and the service page when a snapshot request failed; the last good snapshot stays. A refused request is answered after the endpoint's instant retries: an asynchronous endpoint tries the message again a few times before the failure reply is sent, and a refusal fails the same way each time, so the answer only arrives later.
* A replay sends one more snapshot request about 5 seconds later (the replayed message may fail again): the next page view at or after that time sends it even when the last snapshot is younger than 60 seconds, and the page keeps refreshing until it is answered.
* The **replay target** of a dead letter is a `<select>` of the asynchronous channels the service reports in its snapshot's `channels`: each one is `{name, kind}`, kind `async` for a channel an `#[Asynchronous]` handler consumes and `queue` for a pollable channel no handler is bound to. The message goes through that channel with its routing slip, so once the channel is consumed the original handler runs; empty means the channel it was polled from. In the failure groups, **Replay destination for {service}** applies to every replay of that service: the selected messages, a whole group and a held partition key. A filter replay offers the select only when a single service is chosen; a channel the service does not report is refused.
* The channel a service answers Pulse through is left out of that service's channel list, its channel counts and the home board while Pulse reads it. It is listed, with the reason, only when no consumer reads it or its answers pile up past a queue threshold, because that is why a service stops reporting; Pulse finds the channel in the service's own Service Map, so a channel renamed with `PulseConfiguration::withReplyChannel()` is treated the same.
* Every `PULSE_REFRESH_INTERVAL` seconds (default 20) `ecotone:pulse:refresh` requests a snapshot from every service, so pages normally open on a snapshot younger than the 60 second freshness limit without a page view triggering a request. A tick skips a service whose request is outstanding and has not yet passed `PULSE_REPLY_TIMEOUT`; it goes through the same transactional bookkeeping as page views, so the refresh and the web never double-request. A service whose request timed out is requested again by the first tick after the timeout and stays Unreachable (shown as "Unreachable — retrying", with its last seen time and last snapshot) until a reply arrives, so a dead service does not flip between Waiting and Unreachable.
  The refresh is a plain console loop rather than an Ecotone `#[Scheduled]` endpoint, because `ecotone:run` consumes one endpoint per process; its tick (`ecotone:pulse:refresh --ticks=1`) runs in tests on the pinned clock. Ticks are scheduled on a deadline, so the cadence is `PULSE_REFRESH_INTERVAL` seconds, not the interval plus the tick's own run time.
* The container entrypoint is a **bash** script (`#!/bin/bash`; the image is Debian based and ships bash) that supervises the three processes with `wait -n`. The reply consumer stops at `PULSE_WORKER_TIME_LIMIT_MS` (default one hour) or `PULSE_WORKER_MEMORY_LIMIT` megabytes (default 256); the supervisor starts it again in the same container, and so it does the refresh loop, so the internal database is not lost at a limit. A process that exits cleanly within `PULSE_RESTART_MIN_UPTIME_SECONDS` (default 10) of starting is restarted after 1, 2, 4 ... up to 30 seconds, and after `PULSE_RESTART_MAX_RAPID` (default 5) such exits in a row the container stops with a log line naming the process. The container also exits when the web server stops or the consumer or the refresh exits with an error (non-zero), with that exit code, so run it with `restart: unless-stopped` or `always`. SIGTERM (`docker stop`) stops all three and exits 0.
* `GET /healthz` answers `ok` without asking any service: the web server is up. The image `HEALTHCHECK` calls it every 5 seconds (30 second start period), so the container is `healthy` a few seconds after it starts. A consumer or refresh that dies takes the container down through the supervisor.
* `GET /readyz` answers `200 {"status":"ready"}` or `503 {"status":"not_ready", "checks":[...]}` with one line per failing check and what to do about it: the internal database is writable, every reply consumer reported within the last `max(3 x PULSE_REFRESH_INTERVAL, 15)` seconds, and the refresh reported within `3 x PULSE_REFRESH_INTERVAL`. `ecotone:pulse:refresh` records its own heartbeat at every tick and, in the same tick, one for each reply consumer the supervisor started that is still running and not stopped (it reads the process ids the supervisor wrote), both in the internal database; no extra process is started for it. Neither probe depends on the services being Connected. Use `/healthz` for liveness and `/readyz` for readiness (Kubernetes: `livenessProbe` and `readinessProbe`; `Deployment` with `replicas: 1`, `strategy: Recreate`, no volume).

Every service has a page, `/services/{name}`, with breadcrumbs: its health and last seen time, versions, dead letters, flow types
(linked to their traces) and a link to its slice of the flow graph.

Its **Packages and setup** section lists every Ecotone package the service has installed, from the snapshot's `packages`, also one
that needs no table. Under each package are the tables it owns, set up or missing with the command that creates them, and the
features it reports: database transactions, instant retries, deduplication, dead letter, the error channel and its delayed
retries, the final failure strategy of each channel, high-throughput publishing, resilient sending, combined channels and
outbox forwarding, scheduled endpoints, the dynamic consistency boundary, event-store snapshots, the service configuration,
flow tracking, publishers and the rest. Each feature says whether it is on, its settings (for instant retries the retry times
and the exceptions retried), the handlers that use its attribute (`#[Deduplicated]`,
`#[WithoutDatabaseTransaction]`, `#[DelayedRetry]`, `#[Distributed]`), and a hint box that explains what it does with those values
and names the call that changes it. The text comes from the module that owns the feature, so it describes the version of Ecotone
the service runs. A service older than this list shows its tables without packages.

The **Consumers** section lists every consumer the service can run: a polling consumer per asynchronous channel, with the
handler endpoints it serves, and every inbound consumer (`#[Scheduled]`, `#[RabbitConsumer]`, `#[KafkaConsumer]`). Each one
lists the features that apply to the messages it handles: database transaction, deduplication, instant retries, error channel,
delayed retries, final failure strategy, poller and RabbitMQ transaction. Every value is tagged **consumer-level config** when it
is set for that consumer or one of its handlers (`withoutTransactionOnAsynchronousEndpoints`, `asynchronousExecution`,
`#[InstantRetry]`, `#[Poller]`, `#[Deduplicated]`, the consumer's own failure strategy), or **global** when it is not set for it and comes from the
service-wide configuration or Ecotone's default. A snapshot carries `deadLetter.enabled` (`true` or `false`, from the
service's `DbalConfiguration`), so Pulse says "dead letter storage is enabled, none stored" for an empty store and "not configured" for a
service that does not store dead letters; a service older than this field is told apart by whether its snapshot has the `deadLetters` section.

Service status:

| Status | Meaning |
|---|---|
| Connected | A snapshot was received within the last 60 seconds. While Pulse asks such a service again (at every `PULSE_REFRESH_INTERVAL`, or after Refresh) it stays Connected, its last answer reads "asking again now", and its problems stay on the page |
| Waiting | A request is outstanding, `PULSE_REPLY_TIMEOUT` has not passed, and the service has not answered within the last 60 seconds. The previous snapshot, if there is one, is shown with its age, and its problems say they are from the last answer |
| Unreachable | The request is older than `PULSE_REPLY_TIMEOUT` with no reply, or it could not be sent (the reason is shown). While a new request is outstanding after that, it stays Unreachable and reads "Unreachable — retrying". The last seen time and last snapshot are kept |

**Refresh all services** on the home and Services pages, and **Ask {service} again** on the page of a service, request new snapshots regardless of their age.

## Flow graph

`/flow` joins every service's message flow along the distributed commands, events and messages between them. Above six
services, or above 150 nodes, it opens as the service overview, one node per service; a click on a service opens the graph of that service.
Drag to pan, and zoom with the buttons over the graph, Ctrl and the mouse wheel, or `+` and `-` once the graph has keyboard focus.
A service whose answer is stale says so beside its name on the graph (`stale, last answer 40 s ago`), as the notice under the graph does.

The page is its heading, one bar of options joined to the graph, and the graph, which takes the rest of the window;
the summary, the reading guide and the legend follow it. The bar holds **Services** (all services, one alone with
`service={service}`, or several ticked with `services[]=` once there are more than two), **Find a node**, **Show
channels**, **Show queries**, the switch between the overview and the detail (**Service overview**, **Every service in detail**), **Compare versions**, and **More** with the
dead letters, traces and version comparison of each service. On the service overview, which draws no handlers, channels and
queries are in that last menu, and each opens every service in detail with them. Every choice is a link or a small form, so it applies at once and
works without JavaScript; the bar names what is drawn with a link that undoes it, and the scroll position, and the
zoom when only a layer changed, are kept. The other pages with options use the same bar: see [One bar of options](#one-bar-of-options).

The graph draws handlers and what they expose, not the plumbing between them:

* A command or a query and the handler that takes it are **one node**, the message name on top and the handler below.
  An event is a node of its own with an arrow to each of its handlers, and a command with no single handler here
  stays a node too.
* An aggregate, saga or projection, and any class that holds a handler, is a **box** around its handlers, each
  named by its method; a class with one handler has a box like any other. An arrow ends at the exact handler; clicking a handler follows its flow and clicking the title of
  the box follows the whole class (`focus={service}:class:{class}`). A projection's box names the channel it runs on.
* **Channels and the Distributed Bus are hidden**, so arrows go from handler to handler. A hop over an asynchronous
  channel is a thick violet arrow marked `async` that names its channel on hover and in the list of arrows, and a hop
  between services is a thick ochre one; a handler merged with its command says `async` on the node. **Show channels** (`channels=show`) draws channels and the Distributed
  Bus again, and following a channel draws them as well.
* **Queries and their handlers are hidden** as well, in the graph and in the steps of a followed node. **Show queries**
  (`queries=show`) draws a query with its handler in one node, and following a query draws them as well.
* A message that crosses the Distributed Bus is named distributed and has a double border, and is never drawn twice:
    * With both services drawn, a command's sender points straight at the **Distributed Command Handler** in the
      target, one node holding the command and its handler. An event is one **Distributed Event** node in the service
      that publishes it, with an arrow to each **Distributed Event Handler**.
    * With only the sender drawn, the **Distributed Command** or **Distributed Event** it sends is a node that links
      `to {service}`.
    * With only the receiver drawn, the incoming message is not a node: its handler is a Distributed Command Handler
      or Distributed Event Handler that carries the name of the message, and its hover text names the service that
      sends it.
    * With three or more services the same holds for each pair. **Show channels** draws the sent command again, beside
      the Distributed Bus it goes through.
  An application that still sends a plain message to a routing key is drawn with a **Distributed Message** node and
  its dashed reply.
* Choosing one service in **Services** (`service={service}`) draws that service alone. There are no service nodes
  outside the service overview. Above 30 visible nodes, **Choose a starting point** lists steps with no incoming arrow
  in their service. **Find a node** reaches any step. **Show the full graph** reveals the complete diagram.
  A graph with no starting points opens in full.
* An **Internal handler** is a handler of the application itself that listens on a named channel, which its node
  names (`listens on {channel}`); no Command, Event or Query Bus reaches it.
* **Open in a new window**, over the top right corner of the graph, opens `/flow/graph` with the same address
  parameters: only the graph, as it is drawn now (services, followed node, trace, channels), filling the window, with
  zoom, what is shown and **Open in Pulse** over it. Its nodes stay in that window.
* The channel and the Distributed Bus a service answers Pulse through are never drawn or searched, whatever the channel
  is called.

Every node is a card with its kind and its name, laid out in the browser; without JavaScript the same nodes are listed
per service and box, and **arrows as a list** under the graph names every arrow in words. With channels shown, above 40
nodes a channel or Distributed Bus with more than four arrows is placed beside the flows instead of inside them, with its
arrows drawn faint until the node is hovered or focused, so one shared channel does not stretch every flow into a single
line.

`/flow?trace={traceId}` draws a trace on the graph: the nodes it passed are numbered in the order of the **Trace step by
step** list under the graph, green arrows show the way it went, and above 40 nodes only the nodes the trace passed are
drawn until **show all** is pressed. The list gives each step's service, queue wait and duration; pressing a step's number
brings its node into view.

**View on flow graph** on a failed message opens `/flow?focus={service}:{node}&failed={service}:{message id}`: the flow around
the handler that threw, with that handler in red and the exception named above the graph. The handler is read from the
failed message itself (its stack trace, then the endpoint in its headers), so it is marked without a trace as well, and it
stays marked while other nodes are followed. When no single handler matches, the button opens the trace of the message on
the graph instead, and a message without a trace has no button.

To read one path rather than the whole system, click any node, or type its name into **Find a node** (it suggests every node
name) and press Enter: `/flow?focus={service}:{node}` draws only what led to that node and what it causes, as far as the services report it, across
services, with the node outlined, and lists the steps before and after it under the graph, grouped by their distance from
it, as links that follow that node instead. A step that runs on an asynchronous channel is marked `async` there, and a step
that comes after the node and leads back to it is marked `loops back`: before the node it is listed apart, under
**Also loops back here**, so that the first group holds only where the flow starts. A message
drawn in one node with its handler is followed as that one node: the list says so in a line of its own and does not list
the handler (or the message) as a step. The arrows of the path are listed in words at the end of that list. A followed
path larger than the view is drawn compactly: the aggregate or class of a handler is a line inside its
node instead of a box around it (the followed class keeps its box), and what an arrow says (`emits`, `sends`, `async`,
`distributed command`) is a tag on the node it arrives at instead of a label in the middle of the arrow, so that
the whole path is in view when the page opens, at no less than 0.76 of full size. The followed node carries a
**Following** tag, and a node the flow loops back through carries a `loops back` tag, as the list does. A path that is still larger opens on
the followed node with what comes directly before and after it. Then, when the window is not a narrow one, a button at
each side says how many of its nodes are that way and moves there, and **Show a map of the path** in
the corner opens a small map of the whole path with a frame around the part in view (press a place on it to move there); **Fit** shows
all of it. The page's summary line is left out while a node is followed, unless a trace is highlighted. It draws up to 5 steps each way until **Remove the 5-step limit** is pressed, and **Stop following** shows the
graph without the path. The path
never runs through a Distributed Bus, an interceptor, or an asynchronous channel into the other handlers it runs, which
many unrelated flows share; following a channel or a Distributed
Bus itself shows only what feeds it and what it feeds. A step that runs on an asynchronous channel is drawn as an
`async` arrow into its handler that names the channel, so the path shows where it crosses an asynchronous boundary.
The steps listed under the graph leave out the channels that are not drawn. An exact name, ignoring case, wins over names that only contain it;
a name matching several nodes lists them to choose from.

Following a node, finding one, choosing the services and changing the scope all keep the highlighted trace, the service
scope and whether channels are shown. Two older parameters still answer: `fold=channels` now means the default, and an
address with `collapse[]={service}` draws every service in detail and says that collapsing was replaced by the service
overview and the choice of services. A parameter Pulse cannot read, such as `services=ticketing` for
`services[]=ticketing` or a `focus` without a colon, is
refused with the shape it takes; an empty single value counts as absent. `focus` decides the services itself, so it is
refused together with `services[]` or `view`.

### One bar of options

A page shows what it is for first. Its options are one compact bar joined to that view, on the Flow graph, the
catalogue, the Service Map, the version comparison, failed messages, traces and message groups:

* the options used most are in the bar, and a choice between a few values is a link that applies at once;
* rarely used options are behind one control in it (**More**, **More filters**), which opens over the page
  and never pushes the view down;
* a form whose fields are filled together (a search text, the two versions to compare, the conditions of
  **More filters**) keeps one button;
* what is applied stays named in the bar, with a link that removes it;
* a summary that says all is well, the explanation of the page and its glossary come after the view, and what Pulse
  could not confirm comes last. A snapshot that is only being refreshed is said below the view too. A warning, an error or a critical verdict about the system stays above it.

The search page (`/search`) keeps its search field on top, because the search is what that page is for.

## Comparing flow versions

A service keeps versions of its flow graph in a directory of its own, and Pulse asks the service for them; Pulse stores
none. In the service, point Ecotone at the directory and store a version, for example on every release:

```php
#[ServiceContext]
public function flowVersions(): FlowVersionsConfiguration
{
    return FlowVersionsConfiguration::createWithLocation(__DIR__ . '/../flow-versions');
}
```

```bash
bin/console ecotone:flow:store 1.4.0     # writes flow-versions/1.4.0.json, sorted so its git diff stays readable
bin/console ecotone:flow:versions        # lists the stored versions, earliest first
bin/console ecotone:flow:compare         # the version stored most recently against the current code
bin/console ecotone:flow:store next --replace   # keeps one rolling version up to date
bin/console ecotone:flow:compare --from=1.3.0 --to=1.4.0 --format=mermaid
bin/console ecotone:flow:compare --showChannels --showQueries   # lists channels and queries as well
```

Commit the directory with the application, so the deployed service can list what it holds. In CI,
`ecotone:flow:compare` prints the added, removed and changed nodes and arrows as text, as JSON (`--format=json`) or as a
Mermaid flowchart with the changes coloured (`--format=mermaid`), ready for a pull request comment; `--failOnChange`
makes the command fail when anything differs, until the new flow is stored. Like the flow graph, the report leaves out
channels, the Distributed Bus and queries with their handlers, and says how many changes it left out
(`Not listed: 2 changes in channels (--showChannels lists them).` as the last line of the text, the key `notListed` in
the JSON, a node of its own in the Mermaid flowchart); `--showChannels` and `--showQueries` list them, and
`--failOnChange` fails on a change in them whether or not they are listed. The framework derives the graph, so store a
new version after upgrading Ecotone too: a release that reads more of the flow shows as changes the application did not make.

`/flow/compare?service={service}` (**Compare versions of {service}** under the flow graph) draws two versions as one
graph, the way the flow graph draws a service (a command with its handler in one node, boxes, no channels and no queries
until **Show channels** (`channels=show`) or **Show queries** (`queries=show`); the bar above the graph counts the changes
that are drawn, with a link to each kind in the list, and the ones that are not): the version stored most recently against the live flow by default, or any two stored versions (`from`, `to`). A part only
the later version has is marked **added**, a part only the earlier one has is marked **removed** and stays drawn where it
sat, and a part whose attributes differ is marked **changed**. The **Changes** list under the graph names every one of
them, grouped into changed, added and removed, with the attributes that differ, and pressing an entry brings its node into view. A node is matched by its id (the
handler's explicit endpoint id, or its class and method when none is declared; the routing key; the channel name).
Renaming a handler's class or method with an explicit endpoint id shows one changed node with unchanged arrows. Without
an explicit endpoint id, the rename shows one removal and one addition. Adding or changing an endpoint id also
shows one removal and one addition in the first comparison. A service without a location, or with no stored
version yet, is told how to set one up.

## Catalogue pages and search

Every node of the flow graph has its own page, `/catalogue/{service}/node?id={node id}`, linked from the message
catalogue, from search and from the node followed on the flow graph. It says in one sentence who handles the message and
how the handler runs (synchronously, asynchronously on a channel, or on arrival over the Distributed Bus), draws the node
with what is two steps before and after it across services, and lists what it comes from and leads to, each linking to its
own page. A message a stored flow starts with shows that flow type's runs and timings; a channel shows its depth and the
consumer command. Handler file paths, payload properties and numbers per message are not reported by services, so the page
does not show them.

The search box in the top bar (`/search?q=`), and the field on the search page in its place, looks for every word, ignoring case, in the names, classes, methods, routing
keys, endpoint ids and channel names of every node of every service; one match opens its page. The matching text is marked, and a
result whose name does not contain it says which identifier does, for example a handler found by the routing key it handles.
Results are grouped by kind, commands, events and queries first, each group with its count and a link that jumps to it.
Inside a group, names that contain the text come before results found by another identifier, in alphabetical order
whatever the case.

A message two services share is listed in each of them, so the counts beside the kinds are rows; the bar then says how many
different messages they stand for. The commands, events and queries of an aggregate link to their own pages.

## Scheduled messages of a channel

On **Channels & consumers** (`/services/{name}/channels`) the scheduled count of a channel held in a database (DBAL)
is a link to `/services/{name}/channels/{channel}/delayed`: the messages held back on that channel until their time
comes, sent with a delay or waiting for a delayed retry, 25 per page, soonest first. Each row gives the time the message
is scheduled for, its name (routing key or class), its message id and when it was sent (the service reports the time as `delayedUntil`), and opens to its payload (cut
at 4 KB) and headers. Channels of other transports keep the plain count: their brokers do not list single messages.

The search box (`?q=`, up to 200 characters) lists the scheduled messages that contain the text anywhere in their
headers or payload, ignoring case (on SQLite the case of letters outside ASCII has to match): a message id, a correlation id, a routing key, an order id. A payload stored as
PHP serialization or JSON is searched as it is stored. The page only reads: Pulse never changes, delivers or removes a
scheduled message. A channel on the tenant connection of a multi-tenant service is listed per tenant (`?tenant=`).

The list is asked from the service over the Distributed Bus (`ecotone.pulse.channels.delayed`, with the query id and
tracing id of every Pulse query) and reused for 10 seconds. The service reads its queue table through the index
`<table>_queue_delayed_until_idx` over `(queue, delayed_until)`, which Ecotone creates with the table; a table created
before that index existed answers the same, only slower, and `upgrade-2.0.md` has the statement that adds it.

## Traces

The **Traces** pages need flow tracking in the service (`FlowTrackingConfiguration::createWithDefaults()` returned from a
`#[ServiceContext]`). A service without it is listed as "flow tracking not enabled" and is never asked for traces. By default
flow tracking records the flows that arrive with a `traceparent` or `tracingId` header; `withEveryFlowTracked(true)` records
every flow, as the demo services do.

The **Projections** page (`/services/{name}/projections`, per tenant) starts two operations after a confirmation: **Rebuild**
(reset and replay) and **Backfill** (catch up from where the projection stopped, `ecotone:projection:backfill`). It never
initializes a projection, because initialization can create tables and a request to the service runs inside a transaction:
the page shows "Initialized" or "Not initialized yet", and for a projection with `manualKickOff` the command to run,
`ecotone:projection:init <name>`, in the syntax of the service's framework. A projection without a state row is not offered
Rebuild or Backfill, and the service refuses them with the same instruction; one kicked off from the console and not run yet
is offered both. A projection without `manualKickOff` reads "Waiting for its first event". A streaming projection keeps no
position, so it is not offered Backfill. Hint boxes on the page explain these states and that a Rebuild or Backfill of a
projection that is not partitioned runs as one transaction with no live progress, so the service may show as Waiting or
Unreachable until it ends.
Each operation is one row in the service's own tracking table (category `ecotone-pulse`, type `projection-rebuild` or
`projection-backfill`), so its progress and outcome survive a restart of Pulse; rows of any other type are ignored. A running
rebuild or backfill shows as info on the home board.

* `/traces` lists the flow types of every service from the `tracing` section of its snapshot, with runs, runs with errors
  recorded, error rate, p50/p95/max entry duration over the latest runs (**Median**, **95% within**, **Slowest**), and the last run. A flow type is named by how the
  flow entered *that service*, so the same business flow has a different flow type in each service. A failed asynchronous
  step is not counted as an error: it is found among the dead letters.
* `/traces/{service}/{flowType}?page=N` pages the traces of one flow type, 25 per page, newest first. Runs that belong to
  one trace show its id once, with how many runs on the page share it, and every row opens the trace at its own run
  (`?run={entrySpanId}`). A duration above the 95% mark is bold and says so.
* `/traces/trace/{traceId}` (also reached by the search box and by **View trace** on a dead letter) asks every Connected
  service with flow tracking for the spans of that trace id and merges them into one waterfall. A receiving service's spans
  are nested under the sender's `send` span, each row names its service and a hop to another service is marked. The queue
  wait of an asynchronous step or a hop (send end to consume start) is shown apart from the handler duration. A step sent
  and not processed yet is *pending*; a pending step whose message is among a service's dead letters is shown as *failed*
  with the dead letter's exception and a link to it. At most 300 steps are shown, in the graph and in the step list: every
  failed step with the steps that led to it, then the first steps of the trace, and the step list says where steps are
  missing. Above the graph the page says how many are left out, and names a service that cut its reply at 1000 spans. The
  page of a failed trace opens on the failing step, zoomed to the steps just before it; **Show full time range** zooms out.
  Opened from a run of the list, it opens on that run instead, and the run with the steps it started (up to 150) is among
  the steps shown. A zoomed graph leaves out the lanes that have nothing in the range. When a service cut its reply, the
  counts name the steps the services recorded apart from the steps sent to Pulse, and a pending step is said to be
  possibly handled, because the step that consumed it may not have been sent. Each further failed step shows its exception text and, when the message ids are known, whether it is another attempt of the same message or a separate message.
* `/flow?trace={traceId}` highlights the trace on the cross-service flow graph: passed nodes (green, with the longest
  duration of the step), pending steps (amber, dashed), failed steps (red) and the distributed command and event edges
  between services the trace crossed.

The queries use the Distributed Bus with a query id and a tracing id (`ecotone.pulse.traces.list` and `ecotone.pulse.traces.trace`, replies on
`ecotone.pulse.query_result_received`). The consumer stores each reply in the internal database under the service and the query; a reply
is reused for 60 seconds, the request waits up to 20 seconds for it, and a service that has not replied within
`PULSE_REPLY_TIMEOUT` is shown as not answering for that query.

## Configuration

Every setting is an environment variable, read when the container is built at start. **Changing a setting needs a restart** of the container: the entrypoint rebuilds the Symfony container from the current environment on every start. Do not mount `var/cache` as a volume. An invalid value is refused when the application boots, with a message naming
what is wrong and how to fix it.

Three values start Pulse:

```bash
docker run -p 8080:8080 \
  -e ECOTONE_LICENCE_KEY=... \
  -e PULSE_TRANSPORT_DSN=amqp://guest:guest@rabbitmq:5672 \
  -e PULSE_SERVICES=orders,billing \
  ecotone-pulse
```

| Variable | |
|---|---|
| `ECOTONE_LICENCE_KEY` | Ecotone Enterprise licence key (or `ECOTONE_LICENCE_KEY_FILE`, or a file at `/run/secrets/ecotone_licence_key`) |
| `PULSE_TRANSPORT_DSN` | The broker the services use, the default connection (or `PULSE_TRANSPORT_DSN_FILE`). The scheme selects the transport (see below) |
| `PULSE_SERVICES` | Services to manage, comma separated: `orders,billing`. See [Services and connections](#services-and-connections) for the other broker and queue name forms |

**Advanced**, all optional:

| Variable | Default | |
|---|---|---|
| `PULSE_CONNECTION_<NAME>_DSN` | | Another broker for some services, see below (also `_FILE`) |
| `PULSE_CONNECTION_<NAME>_REPLY_CHANNEL` | `PULSE_CHANNEL` | The destination Pulse reads that connection's replies from |
| `PULSE_VERSION` | `dev` (set by the Docker image's `PULSE_VERSION` build argument) | The version of this Pulse, shown in the page markup. Required: Pulse refuses to start without it when run outside the image |
| `PULSE_SERVICE_NAME` | `ecotone_pulse` | Pulse's own service name. Services accept requests only from this name |
| `PULSE_CHANNEL` | `ecotone_pulse` | The channel Pulse consumes replies from |
| `PULSE_REPLY_TIMEOUT` | `10` | Seconds after which a request without reply is Unreachable |
| `PULSE_REFRESH_INTERVAL` | `20` | Seconds between the periodic snapshot requests. A whole number from 1 to 59, below the 60 second freshness limit |
| `PULSE_DOCTOR_BUDGET_SECONDS` | `8` | Seconds the service page (`/services/{name}`) of an Unreachable service spends on broker checks. Probes that do not fit are skipped and the page says so; `0` skips them all. |
| `PULSE_QUEUE_WARNING` | `1000` | Ready messages from which a channel shows a warning. A whole number, optionally with per-channel overrides: `orders:invoices=500,*=1000` |
| `PULSE_QUEUE_CRITICAL` | `10000` | Ready messages from which a channel shows as critical. Same form as `PULSE_QUEUE_WARNING`, and always above it |
| `PULSE_PROJECTION_STALLED_AFTER` | `300` | Seconds a projection that is behind may keep the same position across Pulse's snapshots before the projections page (`/services/{name}/projections`) calls it stalled. Whole number, `1` or more. |
| `PULSE_CHANNEL_STALLED_AFTER` | `300` | Seconds a channel may have messages ready without its ready count going down across Pulse's snapshots before the service page and the home board call it not draining. A channel that is not draining may still have a healthy consumer that producers outpace; Pulse measures only that the ready count has not fallen, from its own stored snapshots, and the service reports only which consumers are expected to run the channel. Whole number, `1` or more. |
| `PULSE_TRACKING_DAYS` | `7` | How many days back Pulse looks for tracked projection operations (rebuild, initialization, backfill), on the projections page (`/services/{name}/projections`) and in its recent operations list. Whole number from `1` to `365`. |
| `PULSE_TRACE_URL` | | The trace page of your tracing UI. When set, a dead letter that carries a trace id gets an "Open in tracing UI" link next to "View trace", on its page and in the dead letters list. `{traceId}` is replaced by the 32-hex trace id, `{traceIdLow64}` by the decimal of its low 64 bits (the id Datadog shows for a trace sent over OpenTelemetry). Jaeger: `http://localhost:16686/trace/{traceId}`, Zipkin: `http://localhost:9411/zipkin/traces/{traceId}`, Grafana Tempo: your Grafana Explore URL with `{traceId}` as the query, Datadog: `https://app.datadoghq.com/apm/trace/{traceIdLow64}`. Pulse refuses to start when it is not an `http://` or `https://` URL or contains neither placeholder |
| `PULSE_HTTP_PORT` | `8080` | |
| `TRUSTED_PROXIES`, `TRUSTED_HOSTS` | | Behind a reverse proxy, see above |
| `PULSE_RUNTIME` | `php` | `php` serves Pulse with FrankenPHP and consumes each reply channel in its own process. `swoole` serves it with Swoole and consumes each reply channel on coroutines; the image ships Swoole built with `--enable-swoole-pgsql`, so a coroutine waits on a PostgreSQL query (the internal database, a PostgreSQL transport or connection) without stopping the others, see *Run it* |
| `PULSE_HTTP_WORKERS` | `4` | With `PULSE_RUNTIME=swoole`: Swoole worker processes serving HTTP, each handling one request at a time |
| `PULSE_INTERNAL_DATABASE_DSN`, `PULSE_INTERNAL_DATABASE_DSN_FILE` | unset | Unset, Pulse keeps its state in the PostgreSQL the container runs in memory. Set it (or the path of a file holding it, such as a Docker secret) to a PostgreSQL database of your own (`pgsql://...`) to keep it there instead, see *Internal storage* |
| `PULSE_INTERNAL_DATABASE_DIR` | `/dev/shm/pulse-postgres` | Where the container's own PostgreSQL keeps its data; emptied at every start. Not used when `PULSE_INTERNAL_DATABASE_DSN` is set, because the container then starts no PostgreSQL |
| `PULSE_CONSUMER_COROUTINES` | `6` | With `PULSE_RUNTIME=swoole`: coroutines consuming each reply channel in one process, each with its own broker and database connection |
| `APP_SECRET` (or `APP_SECRET_FILE`) | generated | Pulse signs nothing with it. When unset the entrypoint generates one for the lifetime of the container and logs one line saying so |

A file variable (`ECOTONE_LICENCE_KEY_FILE`, `PULSE_TRANSPORT_DSN_FILE`, `PULSE_CONNECTION_<NAME>_DSN_FILE`, `APP_SECRET_FILE`) holds the path of a file with the value, which is how Docker and Kubernetes secrets are mounted; the variable itself wins when both are set. A file that cannot be read stops the container with a message naming the variable.

`PULSE_TRANSPORT_DSN` schemes:

| Scheme | Transport |
|---|---|
| `amqp://`, `amqps://` | RabbitMQ |
| `redis://` | Redis, read with the `phpredis` extension the image ships (no `predis/predis`: the extension is already there, and the services' own client is independent of Pulse's) |
| `sqs:` | Amazon SQS |
| `kafka://` | Kafka. Several brokers: `kafka://one:9092,two:9092` |
| `pgsql://`, `mysql://`, `sqlite://` | Database (DBAL). The entrypoint creates the tables Pulse's own channels need on that database (the message queue and deduplication) before it starts, skipping existing tables. The services create the tables of their own channels |

### Services and connections

Every entry of `PULSE_SERVICES` is `service[:channel][#destination][@connection][{tenants=a,b}]`:

| Part | Meaning | Default |
|---|---|---|
| `service` | The service's name (its `ServiceConfiguration` service name) | |
| `:channel` | The Ecotone channel name Pulse sends the request to | the service name |
| `#destination` | The actual queue (AMQP) or topic (Kafka) when it differs from the channel name | the channel name |
| `@connection` | A connection defined with `PULSE_CONNECTION_<NAME>_DSN` | the default connection, `PULSE_TRANSPORT_DSN` |
| `{tenants=a,b}` | Narrows a multi-tenant service to these tenants. Pulse needs no tenant configuration: the service advertises its tenants. A tenant named here that the service does not advertise is shown as *not advertised by the service* and never asked for | every tenant the service advertises |

```
PULSE_SERVICES=orders,billing:billing_channel@legacy,shipping:shipping#shipping_queue
PULSE_CONNECTION_LEGACY_DSN=pgsql://user:secret@legacy-db:5432/db
```

`orders` is channel `orders` on the default connection; `billing` is channel `billing_channel` on the `legacy` connection; `shipping` is channel `shipping` whose AMQP queue is `shipping_queue`. A destination takes the characters the broker allows, so `legacy:orders/high` and `orders.v1-new` work; put it in double quotes when it contains a comma or an `@` (`orders#"a,b@c"`). A Kafka topic must use only letters, digits, `.`, `_` and `-` (up to 249 characters) and an AMQP queue name is at most 255 bytes; anything else is refused at start. A destination can only be named on a transport that has one apart from the channel name (AMQP, Kafka); on Redis, SQS and the database the channel is the queue, so name it `shipping:shipping_queue`.

A multi-tenant service (one with a `MultiTenantConfiguration`) is monitored per tenant: Pulse asks it for its tenants first, then for each tenant separately, and the dead letters, traces and every replay, delete or trace query reach the database of that tenant. The service must keep the Pulse channels off its multi-tenant connection: a DBAL Pulse channel on a dedicated connection reference, or a broker transport. A single-tenant service shows no tenant interface.

Pulse sends requests only to a destination that already exists, and it never creates one: a service that has not started its consumer is shown as *channel missing* with the destination it looked for. On Kafka the topic has to exist before Pulse asks (the broker creates it when the service, or anything else, produces to it or a topic administrator creates it); a consumer alone does not create it.

Pulse reads replies on **every** connection, one reply consumer per connection, all started by the supervisor: a service replies through the reply channel its `PulseConfiguration` derives on its own broker. The reply channel is `PULSE_CHANNEL` on each connection. A channel name is registered once, so a second connection on a transport where the channel is the queue (Redis, SQS, database) cannot also be called `PULSE_CHANNEL`: Pulse refuses it at start, naming `PULSE_CONNECTION_<NAME>_REPLY_CHANNEL`, which gives that connection another reply channel; configure its services with `PulseConfiguration::withReplyChannel(...)` to match. On AMQP and Kafka the destination stays `PULSE_CHANNEL` and only the Ecotone channel name is made unique. At most one connection can be Kafka.

A mistake in these entries (an unknown connection, a malformed entry, a service listed twice, two services on one channel or one destination) is refused at start with a message that names the entry and the fix.

### Setup status

The service page lists, for each database connection a service uses, which Ecotone tables exist and which broker channels are set up, with the command that creates what is missing. A service reads this inside a fixed 2 second budget per snapshot: every schema read runs under a statement timeout (PostgreSQL `statement_timeout`, MySQL `max_execution_time`, MariaDB `max_statement_time`; SQLite has no network), set only for that read. A table the service could not check in time shows as Unknown with "not checked within the budget" and a warning on the home board, and never as "All set up".

The budget cannot interrupt opening a connection that hangs on a database it cannot reach, because that connection belongs to the application. Give every secondary connection a connect timeout in its own configuration (PostgreSQL `connect_timeout`, MySQL `PDO::ATTR_TIMEOUT`), so a dead host fails fast.

### Channels and consumers

The channels tab of a service counts as **not stuck** only the channels whose size it knows and that are set up, below their threshold
and draining. A channel whose transport does not report its size, or whose size could not be read, is counted as **size unknown**,
on the service overview, in the list of services and on Home too. The counts sit side by side, as in "1 not stuck · 1 size unknown". A number a transport does not report reads "not reported", never 0.

Under each channel the tab shows the command that runs its consumer, written for the framework the service reports
(`bin/console`, `php artisan`, `./tempest`, or `$ecotone->run()` for Ecotone Lite) with a copy button, and the
message → handler routes the channel handles; a channel with none says so. The consumers are listed in two groups,
polling and inbound, each under its own heading; a consumer whose command is already beside its channel points there.

### Doctor

`bin/console ecotone:pulse:doctor` checks, and says what to do about every failure in one line: the settings, for each connection the host and port (with the milliseconds it took), the broker login, and for each service that its queue or topic exists (on Redis and the database it cannot be detected, so it says that and shows the configured name), the internal database, the licence and which reply channel Pulse reads. It exits `0` when everything passed and `1` otherwise; `--format=json` prints the same checks as `{"ok": bool, "checks": [{"name", "status": "ok|info|fail", "message", "fix"}]}`.

The entrypoint prints a three line banner (transport, services, UI port and health paths) and runs the doctor at every start. It never blocks: a service that is down is what Pulse exists to show, and a wrong DSN is in the doctor output right above the first request error.

## Connect a service

Every service Pulse manages needs Ecotone Enterprise, a service name, and one `PulseConfiguration`. The reply mapping to
Pulse is implied, and so is the reply channel: the service replies to a channel named after the Pulse service
(`PULSE_SERVICE_NAME`, `ecotone_pulse` by default), registered for it with the same builder class and connection as the
channel Pulse sends its requests to, which is the channel named after the service (`orders` below). Only the builder
class and the connection are followed, never a queue name, topic or table, so the reply channel is exactly what
`Builder::create('ecotone_pulse', sameConnection)` would register:

```php
use Ecotone\Api\Amqp\AmqpBackedMessageChannelBuilder;
use Ecotone\Api\Attribute\ServiceContext;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Api\Pulse\PulseConfiguration;

final class PulseSetup
{
    #[ServiceContext]
    public function serviceName(): ServiceConfiguration
    {
        return ServiceConfiguration::createWithDefaults()->withServiceName('orders');
    }

    #[ServiceContext]
    public function pulse(): PulseConfiguration
    {
        return PulseConfiguration::createWithDefaults(pulseServiceName: 'ecotone_pulse');
    }

    #[ServiceContext]
    public function channels(): array
    {
        return [
            AmqpBackedMessageChannelBuilder::create('orders'),
        ];
    }
}
```

The service consumes its request channel (`orders`, named after the service) like any asynchronous channel, and Pulse's
side is `PULSE_SERVICES=orders`. Use another channel name with `PULSE_SERVICES=orders:orders_channel` and
`PulseConfiguration::createWithDefaults(...)->withRequestChannel('orders_channel')`. Use another reply channel with
`->withReplyChannel('pulse_replies')`, and set `PULSE_CHANNEL` to match. A reply channel you register yourself wins and is
not registered twice. Bootstrap is refused, naming `withRequestChannel` and the builder to add, when the request channel is
not registered, and for a Kafka request channel (its reply channel is registered explicitly with
`KafkaMessageChannelBuilder::create('ecotone_pulse')`). A `DistributedServiceMap` that already maps the Pulse service keeps
working; a mapping that contradicts `withReplyChannel` is refused at bootstrap.

A request channel is shared with anything else that reads it, because Pulse's requests queue up behind the messages
already on it. Give the service a dedicated, mostly empty request channel for Pulse and consume it with a poller of its own.

## Run it

One image, one container:

```bash
docker build -f apps/Pulse/Dockerfile -t ecotone-pulse .   # context is the repository root

docker run --env-file pulse.env -p 8080:8080 ecotone-pulse
```

`docker-compose.example.yml` has one profile, `amqp`: Pulse and RabbitMQ, for your own services. The services that show Pulse at work are the demo's, see the quick start.

* HTTP is served on port `8080` (`PULSE_HTTP_PORT`).
* With a missing or invalid setting the container exits at start with the refusal message.
* The web server is [FrankenPHP](https://frankenphp.dev) (Caddy and PHP in one process): no php-fpm and nginx pair to keep in step, and HTTP/2 and compression included. Pulse needs no worker mode, so it is plain `php_server`.
* With `PULSE_RUNTIME=swoole` the web server is Swoole (`bin/swoole-server.php`) and each reply channel is consumed by `bin/console ecotone:run <channel> --coroutines=<PULSE_CONSUMER_COROUTINES>`, so one process handles several replies while each waits for the broker or the database. RabbitMQ is then read with `php-amqplib`, whose socket a coroutine can wait on, instead of the `amqp` extension. Each coroutine has its own connection to the internal PostgreSQL, which a coroutine waits on because the image builds Swoole 6.2 with `--enable-swoole-pgsql` and Ecotone enables `SWOOLE_HOOK_ALL`. The extension is loaded only with this runtime (the entrypoint adds `$PHP_INI_DIR/swoole` to `PHP_INI_SCAN_DIR`), and the entrypoint refuses to start on a PHP without it. OpenSwoole cannot wait on a PostgreSQL query, so it is not supported.
* Run it behind your own authentication and with `restart: unless-stopped`. The internal database is gone when the container stops; that is intended.
* The published image `ecotoneframework/ecotone-pulse:<release>` is built after each Ecotone release has been split and Packagist serves it (`.github/workflows/pulse-publish.yml`), tagged with the release version (`2.0.0-beta.6`); a stable release also moves `<major>.<minor>` and `latest`. It runs the released Ecotone packages from Packagist (`--build-arg PULSE_DEPENDENCIES=released --build-arg ECOTONE_VERSION=<tag>`), which verify licences against the release public key, and `apps/Pulse/docker/verify-production-licence.sh` refuses to publish an image that does not carry that key or accepts Ecotone's testing licence. An image built from this repository without those arguments runs the packages here, as the tests do.

## Message groups

The **Message groups** tab of a service (`/services/{service}/message-groups`) shows the groups reported by its Ecotone
Enterprise gathering feature: the split groups a gathered flow waits on, the batches a collected handler builds and the
batches of an asynchronous projection rebuild or backfill. For each group it shows the
recorded parts, its state and why it closed, and, only when there are any, the missing part numbers, the deadline and the
retained late-arrival count; the full group id and key open under it. Open groups offer
**Request release** and **Discard**. Release queues a trigger on the gathered handler's asynchronous channel,
so Pulse says **Release requested** and shows the group state from the service snapshots; discard closes it without invoking
that handler. Closed groups have no action controls. If the service refuses an action, for example because
retention cleanup removed a group after the page loaded, the page shows the service's explanation.
**Find a group** (`?find=`) keeps the groups whose correlation id, group id, group key or endpoint id contains what you
type, ignoring case, and the summary then counts only those groups. The correlation id is the one of the message that opened the group, so the correlation id from a log
line or a failed message leads to the group its flow is waiting on.

## Development

```bash
cd apps/Pulse
composer update          # resolves ecotone/* from ../../packages through path repositories
composer tests:ci        # phpstan + phpunit
```

The tests boot Pulse as a Symfony application next to real Ecotone services, over a shared database channel, and read the
pages Pulse renders. Inside the repository's `app` container the `DATABASE_DSN` of the compose file is used. The tests need PostgreSQL: they reset a dedicated database per test, so `DATABASE_DSN` must be a `pgsql://` DSN such as `pgsql://ecotone:secret@127.0.0.1:5432/ecotone?serverVersion=16`.

The graph layout library ([dagre](https://github.com/dagrejs/dagre)) for the diagram views is installed with `bin/console importmap:install` (the Docker build does it), so
the running application never reaches out to a CDN.

### Accessibility checks

One check needs a browser engine, so it runs on the host (Node 22; 20 or newer works), not in the PHP container.

* `tests/Accessibility` crawls a running Pulse from its navigation, then runs axe-core on every page (two per page kind, plus a followed node, shown channels and a Find result on `/flow`), in light
  and dark, at 1440px and 390px, and fails on a serious or critical violation or a horizontal page scroll:
  `cd tests/Accessibility && npm ci && node axe.mjs http://localhost:8080` (`CHROME_PATH` selects the Chrome binary).
  `node intro.mjs http://localhost:8080` checks that the first visit opens directly on the dashboard and the shortcuts work without JavaScript.
  `node warning-boxes.mjs http://localhost:8080` checks the warning, note and info boxes: each one closes, a closed info box or
  page note stays closed after a reload while a warning box is shown again on the next request, **Display options → Warning boxes**
  toggle brings the closed ones back (it then says how many are closed),
  hides them all from the first paint of every page and remembers the choice, and the toggle still works without web storage.
  A warning, error or critical verdict about the state of the system has no close button.
  `node core-view.mjs http://localhost:8080` checks, at 1440x900 against a Pulse with two services, that the Flow graph is in
  view without scrolling, that a large service offers starting points and the full diagram, that scroll and zoom are kept, that
  the graph alone fills the window, that a followed node opens readable and in view with no arrow label over a node, and that the lists of the catalogue, traces, failed messages, projections, message groups
  and the version comparison start in the upper half of the window.
  Set `PULSE_TRACE_ID` to an available trace to check the step picker and sub-millisecond zoom.
  CI runs none of these browser scripts: run them against a local Pulse before changing a page or the boxes.
