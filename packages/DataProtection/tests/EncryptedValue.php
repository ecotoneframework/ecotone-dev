<?php

declare(strict_types=1);

namespace Test\Ecotone\DataProtection;

use Ecotone\Api\DataProtection\Key;
use Ecotone\DataProtection\Protection\SealedValue;

/**
 * licence Apache-2.0
 * @internal
 */
final class EncryptedValue
{
    public static function decrypt(string $value, Key $key): string
    {
        return SealedValue::open($value, $key);
    }
}
