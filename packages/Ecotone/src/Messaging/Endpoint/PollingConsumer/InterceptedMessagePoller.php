<?php

declare(strict_types=1);

namespace Ecotone\Messaging\Endpoint\PollingConsumer;

use Ecotone\Api\ExtensionObject\PollingMetadata;
use Ecotone\Api\Messaging\Message;
use Ecotone\Api\Messaging\MessagePoller;
use Ecotone\Messaging\Endpoint\ConsumerInterceptor;
use Ecotone\Messaging\Endpoint\PollingConsumer\MessagePoller\PollerReportingLeftMessages;

/**
 * licence Apache-2.0
 */
final class InterceptedMessagePoller implements MessagePoller
{
    /**
     * @param ConsumerInterceptor[] $interceptors
     */
    public function __construct(private PollerReportingLeftMessages $messagePoller, private array $interceptors, private bool $drainsAQueue)
    {
    }

    public function receiveWithTimeout(PollingMetadata $pollingMetadata): ?Message
    {
        $outcome = $this->messagePoller->poll($pollingMetadata);
        $messageLeftWaiting = $outcome->mayHaveLeftMessages || ($this->drainsAQueue && $outcome->message !== null);
        foreach ($this->interceptors as $consumerInterceptor) {
            $consumerInterceptor->postReceive($messageLeftWaiting);
        }

        return $outcome->message;
    }

    public function onConsumerStop(): void
    {
        $this->messagePoller->onConsumerStop();
    }
}
