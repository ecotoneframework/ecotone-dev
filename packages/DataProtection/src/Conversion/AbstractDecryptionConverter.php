<?php

declare(strict_types=1);

namespace Ecotone\DataProtection\Conversion;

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
abstract class AbstractDecryptionConverter extends AbstractDataProtectionConverter
{
    protected function decrypt(array $data): array
    {
        foreach ($this->sensitiveProperties as $property) {
            $propertyKey = $this->sensitivePropertyNames[$property] ?? $property;
            if (! isset($data[$propertyKey]) || ! $this->dataProtector->isEncrypted($data[$propertyKey])) {
                continue;
            }

            $isStoredAsIs = $this->dataProtector->isEncryptedByEcotone1($data[$propertyKey]) && in_array($property, $this->scalarProperties, true);
            $decrypted = $this->dataProtector->decrypt($data[$propertyKey], $this->keyIdOfEcotone1Values);
            $data[$propertyKey] = $isStoredAsIs ? $decrypted : json_decode($decrypted, true, 512, JSON_THROW_ON_ERROR);
        }

        return $data;
    }
}
