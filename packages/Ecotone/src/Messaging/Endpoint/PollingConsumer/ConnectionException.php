<?php

namespace Ecotone\Messaging\Endpoint\PollingConsumer;

use Ecotone\Api\ErrorCode\ErrorCode;
use Ecotone\Api\ErrorCode\MessagingErrorCode;
use RuntimeException;
use Throwable;

/**
 * licence Apache-2.0
 */
class ConnectionException extends RuntimeException
{
    public function __construct(string $message = '', ErrorCode $code = MessagingErrorCode::ConsumerConnectionFailed, ?Throwable $previous = null)
    {
        parent::__construct($message, $code->value, $previous);
    }

    public static function connectionRetryMessage(int $retryCount, int $delayTimeMs): self
    {
        return new self("Retrying to connect to the Message Channel. Current number of retries: {$retryCount}, Message Consumer will try to reconnect in {$delayTimeMs}ms.", MessagingErrorCode::ConsumerConnectionRetry);
    }
}
