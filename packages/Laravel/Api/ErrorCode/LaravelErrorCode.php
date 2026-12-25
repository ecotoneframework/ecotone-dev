<?php

declare(strict_types=1);

namespace Ecotone\Api\Laravel\ErrorCode;

use Ecotone\Api\ErrorCode\ErrorCode;

/**
 * licence Apache-2.0
 */
enum LaravelErrorCode: int implements ErrorCode
{
    public const GROUP = 70;

    case EloquentSaveCancelled = 70001;
    case EloquentVersionNotIncreased = 70002;
    case QueueDoesNotSupportMessageRelease = 70003;
    case ConnectionWithoutDbalInstalled = 70004;
    case TenantActivatedWhileAnotherIsActive = 70005;
    case QueueSyncModeNotSupported = 70006;
}
