<?php

declare(strict_types=1);

namespace Ecotone\Api\ErrorCode;

/**
 * licence Apache-2.0
 */
enum DistributionErrorCode: int implements ErrorCode
{
    public const GROUP = 31;

    case CommandHandlerNotDistributed = 31001;
    case MessageDistributedToWrongService = 31002;
    case UnknownPayloadType = 31003;
    case CommandSentToSharedChannel = 31004;
    case ReplyWithoutSourceService = 31005;
    case ReplyServiceNotMapped = 31006;
    case ReplyServiceMappedToDifferentChannels = 31007;
    case ServiceMapChannelNotRegistered = 31008;
    case ServiceNameNotProvided = 31009;
}
