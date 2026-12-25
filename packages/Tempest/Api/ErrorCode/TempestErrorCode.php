<?php

declare(strict_types=1);

namespace Ecotone\Api\Tempest\ErrorCode;

use Ecotone\Api\ErrorCode\ErrorCode;

/**
 * licence Apache-2.0
 */
enum TempestErrorCode: int implements ErrorCode
{
    public const GROUP = 72;

    case ConnectionWithoutDbalInstalled = 72001;
    case VersionedModelNotSupported = 72002;
    case TenantActivatedWhileAnotherIsActive = 72003;
}
