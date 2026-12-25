<?php

declare(strict_types=1);

namespace Ecotone\Api\ErrorCode;

/**
 * licence Apache-2.0
 */
enum ConversionErrorCode: int implements ErrorCode
{
    public const GROUP = 22;

    case ConverterNotFound = 22001;
    case CollectionTypesNotGeneric = 22002;
    case DeserializationWithoutConversionService = 22003;
    case SourceIsNotUuid = 22004;
}
