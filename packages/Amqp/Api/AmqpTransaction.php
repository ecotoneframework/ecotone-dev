<?php

namespace Ecotone\Api\Amqp;

use Attribute;

#[Attribute]
/**
 * licence Apache-2.0
 */
class AmqpTransaction
{
    public $connectionReferenceNames = [AmqpConnectionReference::DEFAULT];
}
