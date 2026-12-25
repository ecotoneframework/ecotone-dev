<?php

declare(strict_types=1);

namespace Ecotone\Api\ErrorCode;

/**
 * licence Apache-2.0
 */
enum TracingErrorCode: int implements ErrorCode
{
    public const GROUP = 81;

    case TracingConfigurationRegisteredMoreThanOnce = 81001;
    case ExecutionRecordingNotSwitchedOn = 81002;
    case NoCurrentTrace = 81003;
    case TracingIdMalformed = 81004;
    case TracingIdAndTraceparentBothPresent = 81005;
    case TracingIdSentInsideFlow = 81006;
}
