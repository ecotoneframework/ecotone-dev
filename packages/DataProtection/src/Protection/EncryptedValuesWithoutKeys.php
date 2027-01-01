<?php

declare(strict_types=1);

namespace Ecotone\DataProtection\Protection;

use Ecotone\Api\DataProtection\ErrorCode\DataProtectionErrorCode;
use Ecotone\Messaging\DataProtection\ProtectedValues;
use Ecotone\Messaging\Support\InvalidArgumentException;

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
final class EncryptedValuesWithoutKeys implements ProtectedValues
{
    public function readable(mixed $value, string $headerName): mixed
    {
        if (SealedValue::isSealed($value)) {
            throw InvalidArgumentException::create(sprintf(
                'The value of the `%s` header was encrypted with the key `%s`, and this application configures no keys, so it cannot be read. Register a DataProtectionConfiguration that holds this key, for example DataProtectionConfiguration::create(\'%s\', $key).',
                $headerName,
                SealedValue::keyNameOf($value),
                SealedValue::keyNameOf($value),
            ), DataProtectionErrorCode::KeyOfEncryptedValueNotConfigured);
        }

        return $value;
    }

    public function isSensitive(string $headerName): bool
    {
        return false;
    }
}
