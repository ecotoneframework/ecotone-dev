<?php

declare(strict_types=1);

namespace Ecotone\Api\Sqs\ErrorCode;

use Ecotone\Api\ErrorCode\ErrorCode;

/**
 * licence Apache-2.0
 */
enum SqsErrorCode: int implements ErrorCode
{
    public const GROUP = 62;

    case OpenSwooleCurlHookRejectingAwsSdk = 62001;
    case ApplicationClientUsedInsideCoroutine = 62002;
    case ConfirmationTimeoutNotPositive = 62003;
}
