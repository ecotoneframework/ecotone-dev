<?php

declare(strict_types=1);

namespace Ecotone\Api\Kafka\ErrorCode;

use Ecotone\Api\ErrorCode\ErrorCode;

/**
 * licence Apache-2.0
 */
enum KafkaErrorCode: int implements ErrorCode
{
    public const GROUP = 61;

    case TopicDoesNotExist = 61001;
    case PublisherConfigurationNotFound = 61003;
    case ConsumerConfigurationNotFound = 61004;
    case DestinationCheckFailed = 61005;
    case MessageDeliveryFailed = 61006;
    case MessageSendFailed = 61007;
    case UnhandledConsumerError = 61008;
    case ConsumerTopicsEmpty = 61010;
    case ConfirmationTimeoutShorterThanDeliveryTimeouts = 61011;
    case MessageTimeoutNotLongerThanLinger = 61012;
    case MessageTimeoutNeverEnds = 61013;
}
