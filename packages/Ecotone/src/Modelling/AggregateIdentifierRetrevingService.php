<?php

declare(strict_types=1);

namespace Ecotone\Modelling;

use Ecotone\Api\Messaging\Message;
use Ecotone\Messaging\Handler\MessageProcessor;

/**
 * licence Apache-2.0
 */
final class AggregateIdentifierRetrevingService implements MessageProcessor
{
    public function __construct(private MessageProcessor $resolver)
    {
    }

    public function process(Message $message): ?Message
    {
        return $this->resolver->process($message);
    }
}
