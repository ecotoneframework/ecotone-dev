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
use Ecotone\Api\DataProtection\ErrorCode\DataProtectionErrorCode;
use Ecotone\DataProtection\Encryption\Ecotone1Cipher;
use Ecotone\DataProtection\Subject\SubjectKeys;
use Ecotone\Messaging\Support\InvalidArgumentException;

final class DataProtector
{
    private const ECOTONE_1_VERSION_HEADER = 'def50200';
    private const ECOTONE_1_MINIMUM_LENGTH = 168;

    private const SUBJECT_KEY_NAME_PREFIX = 'subject:';

    public function __construct(private EncryptionKeys $keys, private SubjectKeys $subjectKeys)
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

    public function encrypt(string $plaintext, ?string $keyName): string
    {
        $keyName ??= $this->keys->defaultKeyName();

        return SealedValue::seal(plaintext: $plaintext, keyName: $keyName, key: $this->keys->key($keyName));
    }

    public function encryptForSubject(string $plaintext, string $subjectId): string
    {
        return SealedValue::seal(plaintext: $plaintext, keyName: self::SUBJECT_KEY_NAME_PREFIX . $subjectId, key: $this->subjectKeys->issueKeyOf($subjectId));
    }

    public function decrypt(string $value, ?string $backwardCompatibilityKeyFor1x): string
    {
        return $this->decryptUnlessForgotten($value, $backwardCompatibilityKeyFor1x)
            ?? throw InvalidArgumentException::create(sprintf(
                'A value was encrypted for the data subject `%s`, who was forgotten since, so it cannot be read. Only fields marked #[Sensitive] have a replacement to read in its place.',
                substr(SealedValue::keyNameOf($value), strlen(self::SUBJECT_KEY_NAME_PREFIX)),
            ), DataProtectionErrorCode::DataSubjectForgotten);
    }

    public function decryptUnlessForgotten(string $value, ?string $backwardCompatibilityKeyFor1x): ?string
    {
        if (SealedValue::isSealed($value)) {
            $keyName = SealedValue::keyNameOf($value);
            $key = str_starts_with($keyName, self::SUBJECT_KEY_NAME_PREFIX)
                ? $this->subjectKeys->keyOf(substr($keyName, strlen(self::SUBJECT_KEY_NAME_PREFIX)))
                : $this->keys->key($keyName);

            return $key === null ? null : SealedValue::open($value, $key);
        }
        if ($this->isEncryptedByEcotone1($value)) {
            $keyName = $backwardCompatibilityKeyFor1x ?? $this->keys->defaultKeyName();

            return Ecotone1Cipher::decrypt(ciphertext: $value, key: $this->keys->key($keyName), keyName: $keyName);
        }

        return $value;
    }
}
