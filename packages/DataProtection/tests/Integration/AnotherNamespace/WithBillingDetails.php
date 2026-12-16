<?php

declare(strict_types=1);

namespace Test\Ecotone\DataProtection\Integration\AnotherNamespace;

use Ecotone\Api\DataProtection\Sensitive;

/**
 * licence Apache-2.0
 */
trait WithBillingDetails
{
    /** @var BillingAddress|string */
    #[Sensitive]
    public mixed $billing;
}
