<?php

declare(strict_types=1);

namespace Ecotone\Api\Dbal\ErrorCode;

use Ecotone\Api\ErrorCode\ErrorCode;

/**
 * licence Apache-2.0
 */
enum DbalPulseErrorCode: int implements ErrorCode
{
    public const GROUP = 80;

    case PulseChannelOnMultiTenantConnection = 80501;
    case ChannelDepthOnNonDbalConnection = 80502;
    case DelayedMessagesQueryIdMissing = 80503;
    case DelayedMessagesPayloadNotJsonObject = 80504;
    case DelayedMessagesChannelMissing = 80505;
    case DelayedMessagesChannelNotDbal = 80506;
    case DelayedMessagesSearchInvalid = 80507;
    case DelayedMessagesPageInvalid = 80508;
    case DelayedMessagesPerPageInvalid = 80509;
    case TrackingAlreadyRecorded = 80510;
    case ProjectionNotInitialized = 80511;
    case ProjectionRequestPayloadNotJsonObject = 80512;
    case ProjectionNameMissing = 80513;
    case ProjectionNotFound = 80514;
    case ProjectionTracingIdInvalid = 80515;
    case TrackingsQueryIdMissing = 80516;
    case TrackingsPayloadNotJsonObject = 80517;
    case TrackingsSinceInvalid = 80518;
    case TrackingsLimitInvalid = 80519;
    case TrackingsFieldNotText = 80520;
    case DeadLetterPayloadNotJsonObject = 80521;
    case DeadLetterUnknownField = 80522;
    case DeadLetterDeleteWithTargetChannel = 80523;
    case DeadLetterTargetChannelInvalid = 80524;
    case DeadLetterSelectorAmbiguous = 80525;
    case DeadLetterMessageIdsInvalid = 80526;
    case DeadLetterFilterNotJsonObject = 80527;
    case DeadLetterFilterEmpty = 80528;
    case DeadLetterFilterUnknownCondition = 80529;
    case DeadLetterFilterConditionEmpty = 80530;
    case DeadLetterFilterRangeInverted = 80531;
    case DeadLetterFilterDateInvalid = 80532;
    case DeadLettersNotConfigured = 80533;
    case TraceListFlowTypeMissing = 80534;
    case TraceListPageInvalid = 80535;
    case TraceListPerPageInvalid = 80536;
    case TraceIdMissing = 80537;
    case TraceQueryIdMissing = 80538;
    case TracePayloadNotJsonObject = 80539;
    case TracesNotConfigured = 80540;
}
