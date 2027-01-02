<?php

declare(strict_types=1);

namespace Ecotone\Messaging\Handler\Logger;

use function class_exists;

use Ecotone\Api\Messaging\Message;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\EventSourcing\Mapping\EventMapper;
use Ecotone\Modelling\Config\MessageBusChannel;

use function is_object;

/**
 * licence Apache-2.0
 */
final class FailedMessageDescription
{
    public function __construct(private EventMapper $eventMapper)
    {
    }

    /**
     * @return array{message_type?: string, routing_key?: string}
     */
    public function of(Message $message): array
    {
        $messageType = $this->messageTypeOf($message);
        $description = $messageType === null ? [] : ['message_type' => $messageType];
        if ($messageType !== null && class_exists($this->eventMapper->mapNameToEventType($messageType))) {
            return $description;
        }

        return $message->getHeaders()->containsKey(MessageBusChannel::ROUTING_KEY_HEADER)
            ? [...$description, 'routing_key' => (string) $message->getHeaders()->get(MessageBusChannel::ROUTING_KEY_HEADER)]
            : $description;
    }

    private function messageTypeOf(Message $message): ?string
    {
        if ($message->getHeaders()->containsKey(MessageHeaders::TYPE_ID)) {
            return (string) $message->getHeaders()->get(MessageHeaders::TYPE_ID);
        }

        return is_object($message->getPayload()) ? $this->eventMapper->mapEventToName($message->getPayload()) : null;
    }
}
