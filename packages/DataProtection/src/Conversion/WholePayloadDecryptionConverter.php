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

use Ecotone\Api\ExtensionObject\MediaType;
use Ecotone\Messaging\Handler\Type;

final class WholePayloadDecryptionConverter extends AbstractDataProtectionConverter
{
    public function convert($source, Type $sourceType, MediaType $sourceMediaType, Type $targetType, MediaType $targetMediaType)
    {
        return is_string($source) ? $this->dataProtector->decrypt($source, $this->backwardCompatibilityKeyFor1x) : $source;
    }

    public function matches(Type $sourceType, MediaType $sourceMediaType, Type $targetType, MediaType $targetMediaType): bool
    {
        return $targetType->acceptType($this->supportedType)
            && $sourceType->isString()
            && $sourceMediaType->hasParameter('encrypted')
            && ! $sourceMediaType->isCompatibleWith(MediaType::createApplicationJson())
            && ! $sourceMediaType->isCompatibleWith(MediaType::createApplicationXml());
    }
}
