<?php

declare(strict_types=1);

namespace Ecotone\Api\Dbal\ErrorCode;

use Ecotone\Api\ErrorCode\ErrorCode;

/**
 * licence Apache-2.0
 */
enum DeduplicationErrorCode: int implements ErrorCode
{
    public const GROUP = 51;

    case DeduplicationRecordNotConfirmed = 51001;
    case DeduplicationRemovalTimeNotPositive = 51002;
    case DeduplicatedWithWithoutDeduplication = 51003;
    case WithoutDeduplicationOnNoHandler = 51004;
    case WithoutDeduplicationOnSynchronousHandler = 51005;
    case WithoutDeduplicationOnClassWithoutAsynchronousHandler = 51006;
}
