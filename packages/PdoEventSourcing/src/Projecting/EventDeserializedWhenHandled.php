<?php

/*
 * licence Apache-2.0
 */
declare(strict_types=1);

namespace Ecotone\EventSourcing\Projecting;

use Ecotone\Api\EventSourcing\Event;
use Ecotone\EventSourcing\EventSerializer;

final class EventDeserializedWhenHandled extends Event
{
    public function __construct(
        private Event $storedEvent,
        private EventSerializer $eventSerializer,
    ) {
        parent::__construct(eventName: $storedEvent->eventName, payload: $storedEvent->getPayload(), metadata: $storedEvent->metadata);
    }

    public function getPayload(): array|object
    {
        return $this->eventSerializer->deserialize(eventName: $this->eventName, payload: $this->storedEvent->getPayload(), metadata: $this->metadata, deserialize: true)->getPayload();
    }
}
