<?php

declare(strict_types=1);

namespace Ecotone\Tracing\Execution;

use Ecotone\Api\Messaging\Message;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Messaging\Handler\MessageProcessor;
use Ecotone\Tracing\HeaderText;

/**
 * licence Apache-2.0
 */
final class RecordedGatewayRequest implements MessageProcessor
{
    public function __construct(private MessageProcessor $gatewayInternalProcessor, private ExecutionRecordingTracer $tracer)
    {
    }

    public function process(Message $message): ?Message
    {
        $routingSlip = HeaderText::in($message, MessageHeaders::ROUTING_SLIP) ?? '';
        if (! $message->getHeaders()->containsKey(MessageHeaders::CONSUMER_POLLING_METADATA) && $routingSlip !== '') {
            $this->tracer->hintOpenStep(ExecutionHint::shownInLines(ExecutionHint::ROUTING_SLIP, 'adds ' . str_replace(',', ', ', $routingSlip)));
        }

        return $this->gatewayInternalProcessor->process($message);
    }
}
