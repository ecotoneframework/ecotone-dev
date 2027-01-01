---
description: "Repairing a consumer run of the database channel that ends at expired messages while good ones wait behind them"
tags: [framework-service-design]
max_turns: 15
allowed_tools: [Read, Glob, Grep, Skill]
---
I'm working in the Ecotone framework monorepo (ecotone-dev). A consumer of our database channel that is started with `finishWhenNoMessages` (take everything that waits, then exit) exits too early: when the oldest messages in the table have expired, the run ends after the first poll and the good messages behind them stay in the table until the next run. Without that option the consumer does not exit, but it pauses after every poll that met only expired messages, longer each time, as if the channel had nothing to deliver.

This is the code involved, shortened. Take it as given, it differs from the tree you may know. The consumer, in `packages/Ecotone/src/Messaging/Endpoint/PollingConsumer`, is used by the channels of every package:

```php
interface MessagePoller
{
    public function receiveWithTimeout(PollingMetadata $pollingMetadata): ?Message;
}

final class InterceptedMessagePoller implements MessagePoller
{
    /** @param ConsumerInterceptor[] $interceptors */
    public function __construct(private MessagePoller $messagePoller, private array $interceptors)
    {
    }

    public function receiveWithTimeout(PollingMetadata $pollingMetadata): ?Message
    {
        $message = $this->messagePoller->receiveWithTimeout($pollingMetadata);
        foreach ($this->interceptors as $consumerInterceptor) {
            $consumerInterceptor->postReceive(messageLeftWaiting: $message !== null);
        }

        return $message;
    }
}

final class FinishWhenNoMessagesInterceptor implements ConsumerInterceptor
{
    public function postReceive(bool $messageLeftWaiting): void
    {
        $this->shouldStop = ! $messageLeftWaiting;
    }
}

final class WaitingAfterEmptyReceives implements MessagePoller
{
    public function receiveWithTimeout(PollingMetadata $pollingMetadata): ?Message
    {
        $message = $this->messagePoller->receiveWithTimeout($pollingMetadata);
        $message === null ? $this->waitLongerThanLastTime() : $this->startWithTheShortestWaitAgain();

        return $message;
    }
}

abstract class InterceptedChannelAdapterBuilder
{
    public function registerConsumer(MessagingContainerBuilder $builder): void
    {
        $builder->registerPollingEndpoint($this->endpointId, new Definition(InterceptedConsumerRunner::class, [
            $this->compile($builder),
            $this->withContinuousPolling(),
            $this->drainsAQueue(),
            // ...
        ]));
    }

    protected function withContinuousPolling(): bool
    {
        return false;
    }

    protected function drainsAQueue(): bool
    {
        return true;
    }
}
```

The database channel, in `packages/Dbal/src`:

```php
final class DbalBatchPoller implements MessagePoller
{
    public function __construct(private ConnectionFactory $connectionFactory, private DbalMessageTable $table, private EcotoneClockInterface $clock, private int $batchSize)
    {
    }

    public function receiveWithTimeout(PollingMetadata $pollingMetadata): ?Message
    {
        $connection = $this->connectionFactory->createContext()->getDbalConnection();
        $now = $this->clock->now()->unixTime()->inSeconds();

        $claimedRows = $this->table->claimOldest(connection: $connection, limit: $this->batchSize, now: $now);
        $expiredRows = array_filter($claimedRows, static fn (array $row): bool => $row['time_to_live'] !== null && $row['time_to_live'] <= $now);
        $this->table->delete($connection, array_column($expiredRows, 'id'));

        $rows = array_values(array_diff_key($claimedRows, $expiredRows));
        if ($rows === []) {
            return null;
        }

        return $this->table->toBatchMessage($rows);
    }
}
```

`DbalBatchPollerBuilder` in the same package extends `InterceptedChannelAdapterBuilder` and compiles the poller above. `claimOldest()` is one short statement with `FOR UPDATE SKIP LOCKED`. A table can hold many thousands of expired rows in front. Between two polls the consumer looks at the stop signal, the time limit and the memory limit of the run, so a poll is kept short: one batch.

Repair it: show the code you change or add, in full, and say why you put it where you did. Don't ask me questions.
