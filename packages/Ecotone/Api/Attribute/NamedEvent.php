<?php

namespace Ecotone\Api\Attribute;

use Attribute;
use Ecotone\Api\ErrorCode\HandlerAttributeErrorCode;
use Ecotone\Messaging\Support\Assert;

#[Attribute]
/**
 * licence Apache-2.0
 */
class NamedEvent
{
    private string $name;

    public function __construct(string $name)
    {
        Assert::notNullAndEmpty($name, 'Name for event should not be empty, otherwise remove attribute.', code: HandlerAttributeErrorCode::NamedEventNameEmpty);

        $this->name = $name;
    }

    public function getName(): string
    {
        return $this->name;
    }
}
