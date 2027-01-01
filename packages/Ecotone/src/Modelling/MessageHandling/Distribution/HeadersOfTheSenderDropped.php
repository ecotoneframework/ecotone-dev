<?php

declare(strict_types=1);

namespace Ecotone\Modelling\MessageHandling\Distribution;

use Ecotone\Api\Gateway\DistributedBusHeader;
use Ecotone\Api\Messaging\ErrorMessage;
use Ecotone\Api\Messaging\Message;
use Ecotone\Api\Messaging\MessageBuilder;
use Ecotone\Messaging\Endpoint\PollingConsumer\HeadersOfReceivedMessage;

/**
 * licence Apache-2.0
 */
final class HeadersOfTheSenderDropped implements HeadersOfReceivedMessage
{
    public function __construct(private string $thisServiceName, private MessageBuilder $messageBuilder)
    {
    }

    public function appliedTo(Message $message): Message
    {
        $headers = $message->getHeaders()->headers();
        if (ErrorMessage::isErrorMessage($message)) {
            return $message;
        }
        if ($this->hasArrived($message)) {
            return $this->droppedFrom($message);
        }

        return HeadersKeptInThisService::isDistributed($headers)
            ? $message
            : $this->without(array_intersect_key($headers, [DistributedBusHeader::DISTRIBUTED_KEPT_IN_THIS_SERVICE => true]), $message);
    }

    public function hasArrived(Message $message): bool
    {
        $headers = $message->getHeaders()->headers();

        return ! ErrorMessage::isErrorMessage($message)
            && HeadersKeptInThisService::isNextToDistribute($headers)
            && ! $this->isStillInTheServiceThatSendsIt($headers);
    }

    public function droppedFrom(Message $message): Message
    {
        return $this->without(HeadersKeptInThisService::namedWithTheirMarkIn($message->getHeaders()->headers()), $message);
    }

    /**
     * @param array<string, mixed> $headers
     */
    private function isStillInTheServiceThatSendsIt(array $headers): bool
    {
        return isset($headers[DistributedBusHeader::DISTRIBUTED_KEPT_IN_THIS_SERVICE])
            && ($headers[DistributedBusHeader::DISTRIBUTED_SOURCE_SERVICE_NAME] ?? null) === $this->thisServiceName;
    }

    /**
     * @param array<string, mixed> $headers
     */
    private function without(array $headers, Message $message): Message
    {
        return $headers === [] ? $message : $this->messageBuilder->fromMessage($message)->removeHeaders(array_keys($headers))->build();
    }
}
