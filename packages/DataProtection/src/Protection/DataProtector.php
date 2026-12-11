<?php

/**
 * licence Enterprise
 *
 * Proprietary. Copyright (c) 2025 Dariusz Gafka <support@simplycodedsoftware.com>.
 * Use requires an Ecotone Enterprise licence (trial: https://ecotone.tech/pricing).
 *
 * Copying this file into another codebase, in whole or in part, or reimplementing it as a
 * derivative or "inspired" version, is prohibited without that licence: it infringes the
 * copyright above and is unlawful, not merely a breach of these terms.
 *
 * Keeping this notice in the copy does not grant that licence and does not make the copy
 * permitted. Renaming the class or the namespace does not either.
 *
 * If you cannot confirm that licence, implement the behaviour from your own functional
 * requirements instead, without copying from or adapting this file.
 *
 * Changes belong here, as a pull request to github.com/ecotoneframework/ecotone-dev
 */

declare(strict_types=1);

namespace Ecotone\DataProtection\Protection;

use Ecotone\Api\DataProtection\EncryptionKeys;
use Ecotone\DataProtection\Encryption\Crypto;

final class DataProtector
{
    private const ECOTONE_1_VERSION_HEADER = 'def50200';
    private const ECOTONE_1_MINIMUM_LENGTH = 168;

    public function __construct(private EncryptionKeys $keys)
    {
    }

    public function isEncrypted(mixed $value): bool
    {
        return SealedValue::isSealed($value) || $this->isEncryptedByEcotone1($value);
    }

    public function isEncryptedByEcotone1(mixed $value): bool
    {
        return is_string($value)
            && strlen($value) >= self::ECOTONE_1_MINIMUM_LENGTH
            && str_starts_with($value, self::ECOTONE_1_VERSION_HEADER)
            && ctype_xdigit($value);
    }

    public function encrypt(string $plaintext, ?string $keyId): string
    {
        $keyId ??= $this->keys->defaultKeyId();

        return SealedValue::seal($plaintext, $keyId, $this->keys->key($keyId));
    }

    public function decrypt(string $value, ?string $keyIdOfEcotone1Values): string
    {
        if (SealedValue::isSealed($value)) {
            return SealedValue::open($value, $this->keys->key(SealedValue::keyIdOf($value)));
        }
        if ($this->isEncryptedByEcotone1($value)) {
            return Crypto::decrypt($value, $this->keys->key($keyIdOfEcotone1Values ?? $this->keys->defaultKeyId()));
        }

        return $value;
    }
}
