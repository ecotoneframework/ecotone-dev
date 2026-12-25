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

namespace Ecotone\DataProtection\Conversion;

use Ecotone\Api\DataProtection\ErrorCode\DataProtectionErrorCode;
use Ecotone\Api\ExtensionObject\MediaType;
use Ecotone\Messaging\Handler\Type;
use Ecotone\Messaging\Support\InvalidArgumentException;

final class WholePayloadEncryptionConverter extends AbstractDataProtectionConverter
{
    public function convert($source, Type $sourceType, MediaType $sourceMediaType, Type $targetType, MediaType $targetMediaType)
    {
        if (! is_string($source)) {
            return $source;
        }
        if ($this->fieldProtection->holdsDataSubject($this->supportedType->toString())) {
            throw InvalidArgumentException::create(sprintf(
                '%s holds a #[DataSubjectId], its own or of a nested object, and was serialized as %s, a format without fields, so its sensitive fields cannot be encrypted with the key of their data subject. Serialize it as JSON or XML: install ecotone/jms-converter, or register a #[Converter] for it, and send it through a channel whose media type is application/json.',
                $this->supportedType->toString(),
                strtok($targetMediaType->toString(), ';'),
            ), DataProtectionErrorCode::DataSubjectSerializedWithoutFields);
        }

        return $this->dataProtector->encrypt($source, $this->keyName);
    }

    public function matches(Type $sourceType, MediaType $sourceMediaType, Type $targetType, MediaType $targetMediaType): bool
    {
        return $sourceType->acceptType($this->supportedType)
            && $targetType->isString()
            && $targetMediaType->hasParameter('encrypted')
            && ! $targetMediaType->isCompatibleWith(MediaType::createApplicationJson())
            && ! $targetMediaType->isCompatibleWith(MediaType::createApplicationXml());
    }
}
