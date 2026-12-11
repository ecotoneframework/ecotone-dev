<?php

/**
 * licence Enterprise
 *
 * Use requires an Ecotone Enterprise licence (see LICENSE-ENTERPRISE; trial: https://ecotone.tech/pricing).
 */
declare(strict_types=1);

namespace Ecotone\Api\DataProtection;

interface EncryptionKeys
{
    public function defaultKeyId(): string;

    public function key(string $keyId): Key;
}
