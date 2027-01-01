<?php

declare(strict_types=1);

namespace Ecotone\Messaging\DataProtection;

/**
 * licence Apache-2.0
 */
interface ProtectedValues
{
    public function readable(mixed $value): mixed;
}
