<?php

declare(strict_types=1);

namespace Ecotone\Modelling;

use Ecotone\Api\Messaging\Message;
use Ecotone\Messaging\Handler\MessageProcessor;

/**
 * licence Apache-2.0
 */
final class ResolveNextStepIdentifier implements MessageProcessor
{
    public function __construct(
        private AggregateIdentifierRetrevingService $identifiers,
        private NextStepIdentifierMapping $mapping,
    ) {
    }

    public function process(Message $message): Message
    {
        return $this->identifiers->processNextStep($message, $this->mapping);
    }
}
