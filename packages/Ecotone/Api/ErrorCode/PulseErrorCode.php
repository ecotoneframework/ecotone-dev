<?php

declare(strict_types=1);

namespace Ecotone\Api\ErrorCode;

/**
 * licence Apache-2.0
 */
enum PulseErrorCode: int implements ErrorCode
{
    public const GROUP = 80;

    case FlowVersionLabelMissing = 80001;
    case FlowVersionsQueryIdMissing = 80002;
    case FlowVersionsNotConfigured = 80003;
    case GatheringGroupIdInvalid = 80004;
    case ConfigurationRegisteredMoreThanOnce = 80005;
    case ServiceNameMissing = 80006;
    case SnapshotSectionCollidesWithCoreKey = 80007;
    case SnapshotSectionRegisteredTwice = 80008;
    case ReplyChannelDiffersFromServiceMap = 80009;
    case ReplyChannelIsRequestChannel = 80010;
    case ReplyChannelNotRegisteredAndRequestChannelUnknown = 80011;
    case ReplyChannelNotRegisteredAndBuilderNotRecreatable = 80012;
    case SnapshotTenantNotAdvertised = 80013;
    case SnapshotKnownSectionsInvalid = 80014;
    case SnapshotRequestedByUnknownService = 80015;
}
