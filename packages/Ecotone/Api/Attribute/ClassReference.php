<?php

namespace Ecotone\Api\Attribute;

use Attribute;
use Ecotone\Api\ErrorCode\HandlerAttributeErrorCode;
use Ecotone\Messaging\Support\Assert;

#[Attribute(Attribute::TARGET_CLASS)]
/**
 * licence Apache-2.0
 */
class ClassReference
{
    private string $referenceName;

    public function __construct(string $referenceName)
    {
        Assert::notNullAndEmpty($referenceName, 'Reference name can not be empty string', code: HandlerAttributeErrorCode::ClassReferenceNameEmpty);
        $this->referenceName = $referenceName;
    }

    public function getReferenceName(): string
    {
        return $this->referenceName;
    }
}
