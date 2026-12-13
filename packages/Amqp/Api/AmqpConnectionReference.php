<?php

declare(strict_types=1);

namespace Ecotone\Api\Amqp;

use Ecotone\Api\ExtensionObject\ConnectionReference;

/**
 * licence Apache-2.0
 */
final class AmqpConnectionReference extends ConnectionReference
{
    public const DEFAULT = AmqpConnectionFactory::class;

    public static function defaultConnection(): self
    {
        return new self(self::DEFAULT, null);
    }
}
