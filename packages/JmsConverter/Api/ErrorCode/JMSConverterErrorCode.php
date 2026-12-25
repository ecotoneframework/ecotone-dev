<?php

declare(strict_types=1);

namespace Ecotone\Api\JMSConverter\ErrorCode;

use Ecotone\Api\ErrorCode\ErrorCode;

/**
 * licence Apache-2.0
 */
enum JMSConverterErrorCode: int implements ErrorCode
{
    public const GROUP = 22;

    case IdenticalConfigurationsRegistered = 22501;
    case SeveralConfigurationsRegistered = 22502;
    case ConverterWithoutClassSide = 22503;
    case ConverterWithClassOnBothSides = 22504;
    case UnsupportedConversion = 22505;
    case ConversionFailed = 22506;
}
