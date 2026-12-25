<?php

declare(strict_types=1);

namespace Ecotone\Api\Messaging;

use Ecotone\Api\ErrorCode\MessagingErrorCode;
use RuntimeException;
use Throwable;

/**
 * licence Apache-2.0
 */
final class RejectMessageException extends RuntimeException
{
    public function __construct(string $message = '', ?Throwable $previous = null)
    {
        parent::__construct($message, MessagingErrorCode::MessageRejected->value, $previous);
    }
}
