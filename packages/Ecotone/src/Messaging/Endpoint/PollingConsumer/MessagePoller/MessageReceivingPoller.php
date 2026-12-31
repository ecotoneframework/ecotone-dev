<?php

declare(strict_types=1);

namespace Ecotone\Messaging\Endpoint\PollingConsumer\MessagePoller;

use Ecotone\Api\ExtensionObject\PollingMetadata;
use Ecotone\Api\Messaging\MessagePoller;

/**
 * licence Apache-2.0
 */
final class MessageReceivingPoller implements PollerReportingLeftMessages
{
    public function __construct(private MessagePoller $messagePoller)
    {
    }

    public function poll(PollingMetadata $pollingMetadata): PollOutcome
    {
        return PollOutcome::received($this->messagePoller->receiveWithTimeout($pollingMetadata));
    }

    public function onConsumerStop(): void
    {
        $this->messagePoller->onConsumerStop();
    }
}
