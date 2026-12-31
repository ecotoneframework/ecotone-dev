<?php

declare(strict_types=1);

namespace Ecotone\Messaging\Endpoint\PollingConsumer;

use Ecotone\Api\ExtensionObject\PollingMetadata;
use Ecotone\Messaging\Endpoint\ConsumerLifecycle;
use Ecotone\Messaging\Scheduling\SyncTaskScheduler;
use Ecotone\Messaging\Scheduling\Trigger;

/**
 * licence Apache-2.0
 */
final class ScheduledDrainingConsumer implements ConsumerLifecycle
{
    public function __construct(
        private SyncTaskScheduler $taskScheduler,
        private Trigger $trigger,
        private PollToGatewayTaskExecutor $taskExecutor,
        private PollingMetadata $pollingMetadata,
    ) {
    }

    public function run(): void
    {
        if ($this->taskScheduler->hasExecuted()) {
            $this->taskExecutor->execute($this->pollingMetadata);

            return;
        }

        $this->taskScheduler->schedule($this->taskExecutor, $this->trigger);
    }

    public function stop(): void
    {
    }

    public function isRunningInSeparateThread(): bool
    {
        return true;
    }
}
