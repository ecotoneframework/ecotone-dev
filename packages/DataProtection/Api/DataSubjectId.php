<?php

/**
 * licence Enterprise
 *
 * Use requires an Ecotone Enterprise licence (see LICENSE-ENTERPRISE; trial: https://ecotone.tech/pricing).
 */
declare(strict_types=1);

namespace Ecotone\Api\DataProtection;

use Attribute;

#[Attribute(Attribute::TARGET_PROPERTY)]
final readonly class DataSubjectId
{
}
