---
description: "Guidelines review of a diff that adds an answer, an interface and a builder option to core for one provider, next to an interface every broker package implements"
tags: [framework-review-guidelines]
max_turns: 20
allowed_tools: [Read, Glob, Grep, Skill]
---
You're the guidelines reviewer for a change in the Ecotone framework monorepo (ecotone-dev). The change's purpose: 'a consumer run of the database channel no longer ends at a batch of expired messages while good ones wait behind them; the readiness command says for every broker whether it can be reached'. Here is the full diff (`git diff main...HEAD`):

```diff
--- /dev/null
+++ b/packages/Ecotone/src/Messaging/Endpoint/PollingConsumer/PollAnswer.php
@@
+final class PollAnswer
+{
+    private function __construct(public readonly ?Message $message, public readonly bool $moreMayWait)
+    {
+    }
+
+    public static function of(?Message $message): self
+    {
+        return new self(message: $message, moreMayWait: $message !== null);
+    }
+
+    public static function nothingYetButMoreMayWait(): self
+    {
+        return new self(message: null, moreMayWait: true);
+    }
+}
--- /dev/null
+++ b/packages/Ecotone/src/Messaging/Endpoint/PollingConsumer/AnsweringPoller.php
@@
+interface AnsweringPoller
+{
+    public function poll(PollingMetadata $pollingMetadata): PollAnswer;
+}
--- /dev/null
+++ b/packages/Ecotone/src/Messaging/Endpoint/PollingConsumer/MessageAnsweringPoller.php
@@
+final class MessageAnsweringPoller implements AnsweringPoller
+{
+    public function __construct(private MessagePoller $messagePoller)
+    {
+    }
+
+    public function poll(PollingMetadata $pollingMetadata): PollAnswer
+    {
+        return PollAnswer::of($this->messagePoller->receiveWithTimeout($pollingMetadata));
+    }
+}
--- a/packages/Ecotone/src/Messaging/Endpoint/PollingConsumer/ConsumerRun.php
+++ b/packages/Ecotone/src/Messaging/Endpoint/PollingConsumer/ConsumerRun.php
@@
-    public function __construct(private MessagePoller $poller, private FinishWhenNoMessages $finishWhenNoMessages)
+    public function __construct(private AnsweringPoller $poller, private FinishWhenNoMessages $finishWhenNoMessages)
     {
     }

     private function receive(PollingMetadata $pollingMetadata): ?Message
     {
-        $message = $this->poller->receiveWithTimeout($pollingMetadata);
-        $this->finishWhenNoMessages->afterPoll(messageLeftWaiting: $message !== null);
+        $answer = $this->poller->poll($pollingMetadata);
+        $this->finishWhenNoMessages->afterPoll(messageLeftWaiting: $answer->moreMayWait);

-        return $message;
+        return $answer->message;
     }
--- a/packages/Ecotone/src/Messaging/Endpoint/PollingConsumer/ChannelConsumerBuilder.php
+++ b/packages/Ecotone/src/Messaging/Endpoint/PollingConsumer/ChannelConsumerBuilder.php
@@
+    private bool $pollerAnswersItself = false;
+
+    public function withPollerAnsweringItself(): self
+    {
+        $self = clone $this;
+        $self->pollerAnswersItself = true;
+
+        return $self;
+    }
+
+    private function answeringPoller(Definition $compiledPoller): Definition
+    {
+        return $this->pollerAnswersItself ? $compiledPoller : new Definition(MessageAnsweringPoller::class, [$compiledPoller]);
+    }
@@
     public function registerConsumer(MessagingContainerBuilder $builder): void
     {
         $builder->registerPollingEndpoint($this->endpointId, new Definition(ConsumerRun::class, [
-            $this->compilePoller($builder),
+            $this->answeringPoller($this->compilePoller($builder)),
             new Reference(FinishWhenNoMessages::class),
         ]));
     }
--- a/packages/Dbal/src/Channel/DbalBatchPoller.php
+++ b/packages/Dbal/src/Channel/DbalBatchPoller.php
@@
-final class DbalBatchPoller implements MessagePoller
+final class DbalBatchPoller implements AnsweringPoller
 {
-    public function receiveWithTimeout(PollingMetadata $pollingMetadata): ?Message
+    public function poll(PollingMetadata $pollingMetadata): PollAnswer
     {
         $batch = $this->table->claimBatch($this->batchSize);
+        if ($batch->hadOnlyExpiredMessages()) {
+            return PollAnswer::nothingYetButMoreMayWait();
+        }

-        return $batch->toMessage();
+        return PollAnswer::of($batch->toMessage());
     }
 }
--- a/packages/Dbal/src/Channel/DbalChannelModule.php
+++ b/packages/Dbal/src/Channel/DbalChannelModule.php
@@
-            $messagingConfiguration->registerConsumer(ChannelConsumerBuilder::create($channel->name(), $pollerReference));
+            $messagingConfiguration->registerConsumer(ChannelConsumerBuilder::create($channel->name(), $pollerReference)->withPollerAnsweringItself());
--- /dev/null
+++ b/packages/Ecotone/src/Messaging/Readiness/ReachableBroker.php
@@
+interface ReachableBroker
+{
+    public function isReachable(): bool;
+}
--- a/packages/Ecotone/src/Messaging/Readiness/ReadinessReport.php
+++ b/packages/Ecotone/src/Messaging/Readiness/ReadinessReport.php
@@
-    public function __construct(private array $channelNames)
+    /** @param array<string, ReachableBroker> $brokers */
+    public function __construct(private array $channelNames, private array $brokers)
     {
     }
+
+    /** @return array<string, bool> */
+    public function reachableByBroker(): array
+    {
+        return array_map(static fn (ReachableBroker $broker): bool => $broker->isReachable(), $this->brokers);
+    }
--- /dev/null
+++ b/packages/Amqp/src/Readiness/ReachableRabbitMq.php
@@
+final class ReachableRabbitMq implements ReachableBroker
--- /dev/null
+++ b/packages/Kafka/src/Readiness/ReachableKafka.php
@@
+final class ReachableKafka implements ReachableBroker
--- /dev/null
+++ b/packages/Redis/src/Readiness/ReachableRedis.php
@@
+final class ReachableRedis implements ReachableBroker
--- /dev/null
+++ b/packages/Sqs/src/Readiness/ReachableSqs.php
@@
+final class ReachableSqs implements ReachableBroker
--- /dev/null
+++ b/packages/Dbal/src/Readiness/ReachableDatabase.php
@@
+final class ReachableDatabase implements ReachableBroker
```

Take the classes in the diff as given: they are not all in the Ecotone tree you may know. All of them carry `licence Apache-2.0` and declare strict types, and each package's module registers its `Reachable*` class with the readiness report. Only the database module calls `withPollerAnsweringItself()`; the consumers of the other packages are wired as before. Tests in the diff (not shown) cover the run that meets expired messages and the report of each broker through `EcotoneLite::bootstrapFlowTesting()`, and failed before the change.

Write your review report.
