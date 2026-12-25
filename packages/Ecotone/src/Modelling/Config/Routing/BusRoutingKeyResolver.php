<?php

/*
 * licence Apache-2.0
 */
declare(strict_types=1);

namespace Ecotone\Modelling\Config\Routing;

use Ecotone\Api\ErrorCode\ModellingErrorCode;
use Ecotone\Api\Messaging\Message;
use Ecotone\Messaging\Support\InvalidArgumentException;

use function gettype;
use function is_object;
use function is_string;

class BusRoutingKeyResolver
{
    public function __construct(private string $routingKeyHeader)
    {
    }

    public function resolve(Message $message): string
    {
        if ($message->getHeaders()->containsKey($this->routingKeyHeader)) {
            $routingKey = $message->getHeaders()->get($this->routingKeyHeader);
            if (! is_string($routingKey)) {
                throw InvalidArgumentException::create(sprintf('Routing key should be a string, but got %s', gettype($routingKey)), ModellingErrorCode::BusRoutingKeyNotString);
            }
        } else {
            $payload = $message->getPayload();
            if (! is_object($payload)) {
                throw InvalidArgumentException::create(sprintf('Routing key should be provided in the message header \''. $this->routingKeyHeader . '\' or the payload should be an object, but got %s', gettype($payload)), ModellingErrorCode::BusRoutingKeyMissing);
            }
            $routingKey = get_class($payload);
        }

        return $routingKey;
    }
}
