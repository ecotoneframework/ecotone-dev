<?php

declare(strict_types=1);

namespace Ecotone\Api\ErrorCode;

/**
 * licence Apache-2.0
 */
enum TestSupportErrorCode: int implements ErrorCode
{
    public const GROUP = 83;

    case GatewayRegistrationContainerWithoutSet = 83001;
    case TestConfigurationInExtensionObjects = 83002;
    case InitialTimeConflictsWithPinnedTime = 83003;
    case TimeMovedBackwards = 83004;
    case StaticPsrClockNotRegistered = 83005;
    case ClockNotRegistered = 83006;
    case AggregateNotEventSourced = 83007;
    case ProjectionNameNotString = 83008;
    case ReferenceNotFound = 83009;
    case NoDatabaseTablesToSetUp = 83010;
    case ChannelNotPollable = 83011;
    case EntrypointHeaderInDirectMessage = 83012;
    case ConversionNotPossible = 83013;
    case ConverterMissing = 83014;
    case WaitingStepWithoutPinnedClock = 83015;
    case WaitingStepAlreadyRegistered = 83016;
}
