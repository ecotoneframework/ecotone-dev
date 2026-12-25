<?php

declare(strict_types=1);

namespace Ecotone\DataProtection\Conversion;

use Ecotone\Api\DataProtection\ErrorCode\DataProtectionErrorCode;
use Ecotone\Api\ExtensionObject\MediaType;
use Ecotone\Messaging\Handler\Type;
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
class XMLEncryptionConverter extends AbstractEncryptionConverter
{
    public function convert($source, Type $sourceType, MediaType $sourceMediaType, Type $targetType, MediaType $targetMediaType)
    {
        $collection = $this->fieldProtection->collectionOfProtectedObjectsIn($this->supportedType->toString());
        if ($collection !== null) {
            throw InvalidArgumentException::create(sprintf(
                '%s was serialized as XML, and %s holds a collection of objects with sensitive fields, which cannot be found in XML to be encrypted. Serialize %s as JSON, through a channel whose media type is application/json%s.',
                $this->supportedType->toString(),
                $collection,
                $this->supportedType->toString(),
                $this->fieldProtection->holdsDataSubject($this->supportedType->toString()) ? '' : sprintf(', or mark %s with #[Sensitive] to encrypt the collection as a whole', $collection),
            ), DataProtectionErrorCode::SensitiveCollectionSerializedAsXml);
        }

        $data = XmlHelper::xmlToArray($source);
        $data = $this->encrypt($data);

        return XmlHelper::arrayToXml($data);
    }

    public function matches(Type $sourceType, MediaType $sourceMediaType, Type $targetType, MediaType $targetMediaType): bool
    {
        return $sourceType->acceptType($this->supportedType) && $targetType->isString() && $targetMediaType->isCompatibleWith(MediaType::createApplicationXml()) && $targetMediaType->hasParameter('encrypted');
    }
}
