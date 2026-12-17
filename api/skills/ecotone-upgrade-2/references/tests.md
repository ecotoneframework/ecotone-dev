# Tests

Change how a test reaches the result, not what it asserts about the application. A test that only passes with a weaker
assertion points at something the upgrade broke.

| 1.x | 2.0 |
|---|---|
| `bootstrapForTesting()`, `bootstrapFlowTestingWithEventStore()` | `bootstrapFlowTesting()` |
| `configuration: ServiceConfiguration::createWithDefaults()->withExtensionObjects([...])` | `extensionObjects: [...]` |
| `->withSkippedModulePackageNames(ModulePackageList::allPackagesExcept([X]))` | `enabledModules: [X]`, without `ASYNCHRONOUS_PACKAGE`; usually the argument can go |
| `->withLicenceKey($key)` | `licenceKey: $key` |
| `enableAsynchronousProcessing: ...` | delete; an `#[Asynchronous]` handler runs with `->run('<channel>')` |
| `addInMemoryStateStoredRepository:`, `addInMemoryEventSourcedRepository:`, `runForProductionEventStore:` | delete: a test given a connection uses the database, one without keeps data in memory |
| `getRecorded...()` | `popRecorded...()`; `getRecordedEcotoneMessagesFrom()` is `popRecordedMessagesFrom()` |
| `sendCommandWithRoutingKey()`, `publishEventWithRoutingKey()` | `sendCommandWithRouting()`, `publishEventWithRouting()` |
| `createWithTestingSetup(amountOfMessagesToHandle:, maxExecutionTimeInMilliseconds:, failAtError:)` | `handledMessageLimit:`, `executionTimeLimitInMilliseconds:`, `stopOnError:` |
| `->run('x', $metadata, TimeSpan::withSeconds(5))` | `->advanceTimeBy(Duration::seconds(5))->run('x', $metadata)` |
| `->run('x', releaseAwaitingFor: $date)` | `->changeTimeTo($date)->run('x')` |
| `releaseAwaitingMessagesAndRunConsumer()` | `run()` |
| `getMessageChannel(...)->send()`, `receiveMessageFrom()` | send the command or event, `run()` the channel, assert on the result |
| `TestConfiguration` in `extensionObjects` | `testConfiguration:` |

Tests that behave differently:

- **An asynchronous handler did not run.** It never runs inline any more. Add `->run('<channel>')`.
- **Another message was handled.** `createWithTestingSetup()` handles up to 100 messages instead of 1; pass
  `handledMessageLimit: 1` where the count matters.
- **A failing handler ran several times.** Instant retries apply in tests. To see a single failure, pass
  `testConfiguration: TestConfiguration::createWithDefaults()->withDefaultInstantRetries(false)`.
- **`ConversionException` for an interface such as `UuidInterface`.** Channels in tests serialize to JSON when
  `ecotone/jms-converter` is installed. Pass the application's `#[Converter]` service to the test.
- **A missing table in a Symfony or Laravel kernel test.** Run `ecotone:migration:database:setup --initialize` and
  `ecotone:projection:init --all` in its set-up. `EcotoneLite` flow tests do this themselves.
- **A serialized date does not match.** It has microseconds now.

Passing flow tests say nothing about stored data: without a connection they run in memory. The comparison with the
baseline does.
