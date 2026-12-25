<?php

declare(strict_types=1);

namespace Ecotone\Api\Attribute;

use Attribute;
use Ecotone\Api\ErrorCode\HandlerAttributeErrorCode;
use Ecotone\Messaging\Support\Assert;

#[Attribute(Attribute::TARGET_CLASS)]
/**
 * licence Apache-2.0
 */
final class AggregateType
{
    private string $name;

    public function __construct(string $name)
    {
        Assert::notNullAndEmpty($name, "Aggregate type can't be empty", code: HandlerAttributeErrorCode::AggregateTypeEmpty);

        $this->name = $name;
    }

    public function getName(): string
    {
        return $this->name;
    }
}
