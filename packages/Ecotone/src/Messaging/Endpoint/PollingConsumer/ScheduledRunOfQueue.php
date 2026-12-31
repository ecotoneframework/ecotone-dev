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
final class ScheduledRunOfQueue implements ScheduledRun
{
    public function consumer(SyncTaskScheduler $taskScheduler, Trigger $trigger, PollToGatewayTaskExecutor $taskExecutor, PollingMetadata $pollingMetadata): ConsumerLifecycle
    {
        return $pollingMetadata->finishWhenNoMessages
            ? new ScheduledDrainingConsumer(taskScheduler: $taskScheduler, trigger: $trigger, taskExecutor: $taskExecutor, pollingMetadata: $pollingMetadata)
            : new ScheduledTaskConsumer(taskScheduler: $taskScheduler, trigger: $trigger, taskExecutor: $taskExecutor);
    }
}
