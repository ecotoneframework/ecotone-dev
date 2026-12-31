<?php

namespace Ecotone\Messaging\Endpoint\PollingConsumer\MessagePoller;

use Ecotone\Api\ExtensionObject\PollingMetadata;
use Ecotone\Api\Messaging\Message;
use Ecotone\Api\Messaging\MessageBuilder;
use Ecotone\Api\Messaging\MessageHeaders;

/**
 * licence Apache-2.0
 */
class InvocationPollerAdapter implements PollerReportingLeftMessages
{
    public function __construct(
        private object $serviceToCall,
        private string $methodName,
        private MessageBuilder $messageBuilder,
        private ?string $inboundRequestChannelName = null,
    ) {
    }

    public function poll(PollingMetadata $pollingMetadata): PollOutcome
    {
        $result = $this->serviceToCall->{$this->methodName}();
        if ($result instanceof PollOutcome) {
            return $result;
        }
        if ($result === null) {
            return PollOutcome::received(null);
        }
        $message = $result instanceof Message
            ? $this->messageBuilder->fromMessage($result)
            : $this->messageBuilder->withPayload($result);

        if ($this->inboundRequestChannelName !== null) {
            $message = $message->setHeader(MessageHeaders::INBOUND_REQUEST_CHANNEL, $this->inboundRequestChannelName);
        }

        return PollOutcome::received($message->build());
    }

    public function onConsumerStop(): void
    {
        // No cleanup needed for invocation pollers
    }
}
