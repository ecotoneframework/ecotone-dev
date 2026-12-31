<?php

declare(strict_types=1);

namespace Ecotone\Messaging\Endpoint\PollingConsumer\MessagePoller;

use Ecotone\Api\ExtensionObject\PollingMetadata;

/**
 * licence Apache-2.0
 */
interface PollerReportingLeftMessages
{
    public function poll(PollingMetadata $pollingMetadata): PollOutcome;

    public function onConsumerStop(): void;
}
