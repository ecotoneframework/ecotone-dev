<?php

namespace Ecotone\Api\Modelling;

use Ecotone\Api\ErrorCode\ErrorCode;
use Ecotone\Api\ErrorCode\ModellingErrorCode;
use Ecotone\Messaging\MessagingException;
use Throwable;

/**
 * licence Apache-2.0
 */
class AggregateNotFoundException extends MessagingException
{
    public function __construct(string $message, ErrorCode $code = ModellingErrorCode::AggregateNotFound, ?Throwable $previous = null)
    {
        parent::__construct($message, $code, $previous);
    }

    public static function create(string $message, ErrorCode $code = ModellingErrorCode::AggregateNotFound): static
    {
        return parent::create($message, $code);
    }
}
