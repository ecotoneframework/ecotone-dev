<?php

namespace Ecotone\Api\Attribute;

use Attribute;
use Ecotone\Api\ErrorCode\HandlerAttributeErrorCode;
use Ecotone\Messaging\Support\Assert;

#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD)]
/**
 * licence Apache-2.0
 */
class RemoveHeader
{
    private string $headerName;

    public function __construct(string $name)
    {
        Assert::notNullAndEmpty($name, 'Name of the header can not be empty', code: HandlerAttributeErrorCode::HeaderNameEmpty);

        $this->headerName = $name;
    }

    public function getHeaderName(): string
    {
        return $this->headerName;
    }
}
