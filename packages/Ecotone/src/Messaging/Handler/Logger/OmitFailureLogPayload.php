<?php

declare(strict_types=1);

namespace Ecotone\Messaging\Handler\Logger;

use Ecotone\Api\Messaging\Message;

/**
 * licence Apache-2.0
 * @internal
 */
final class OmitFailureLogPayload implements FailureLogPayload
{
    public function contextFor(Message $message): array
    {
        return [];
    }
}
