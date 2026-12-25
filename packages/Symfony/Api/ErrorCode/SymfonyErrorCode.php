<?php

declare(strict_types=1);

namespace Ecotone\Api\Symfony\ErrorCode;

use Ecotone\Api\ErrorCode\ErrorCode;

/**
 * licence Apache-2.0
 */
enum SymfonyErrorCode: int implements ErrorCode
{
    public const GROUP = 71;

    case ConnectionPoolSizeOnManagerRegistry = 71001;
    case ConnectionPoolSizeNotPositive = 71002;
    case ConnectionPoolWaitOnManagerRegistry = 71003;
    case ConnectionPoolWaitNegative = 71004;
    case ConnectionNotManagerRegistryBased = 71005;
    case MessengerDoesNotSupportMessageRelease = 71006;
    case RequiredReferenceMissing = 71007;
    case CompiledContainerMissing = 71008;
    case MessengerTransportReturnedSeveralMessages = 71009;
    case ConnectionWithoutDbalInstalled = 71010;
}
