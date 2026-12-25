<?php

declare(strict_types=1);

namespace Ecotone\Api\Redis\ErrorCode;

use Ecotone\Api\ErrorCode\ErrorCode;

/**
 * licence Apache-2.0
 */
enum RedisErrorCode: int implements ErrorCode
{
    public const GROUP = 63;

    case ApplicationClientUsedInsideCoroutine = 63001;
    case PublishingNotConfirmed = 63002;
    case DelayedPublishingNotConfirmed = 63003;
    case BatchPublishingNotConfirmed = 63004;
}
