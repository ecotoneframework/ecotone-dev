<?php

declare(strict_types=1);

namespace Ecotone\Api\Attribute;

use Attribute;

/**
 * licence Apache-2.0
 *
 * @link https://docs.ecotone.tech/modelling/event-sourcing/setting-up-projections/execution-modes#polling
 */
#[Attribute(Attribute::TARGET_CLASS)]
class Polling
{
    public function __construct(
        public readonly string $endpointId,
    ) {
    }
}
