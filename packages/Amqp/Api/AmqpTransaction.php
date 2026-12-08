<?php

namespace Ecotone\Api\Amqp;

use Attribute;

#[Attribute]
/**
 * licence Apache-2.0
 */
final class AmqpTransaction
{
    public function __construct(public readonly array $connectionReferenceNames = [AmqpConnectionReference::DEFAULT])
    {
    }
}
