<?php

declare(strict_types=1);

namespace Ecotone\Messaging\DataProtection;

/**
 * licence Apache-2.0
 */
final class NoProtectedValues implements ProtectedValues
{
    public function readable(mixed $value, string $headerName): mixed
    {
        return $value;
    }

    public function isSensitive(string $headerName): bool
    {
        return false;
    }
}
