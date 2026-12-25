<?php

declare(strict_types=1);

namespace Ecotone\Api\Amqp\ErrorCode;

use Ecotone\Api\ErrorCode\ErrorCode;

/**
 * licence Apache-2.0
 */
enum AmqpErrorCode: int implements ErrorCode
{
    public const GROUP = 60;

    case ConnectionNotRegistered = 60001;
    case ConfirmationTimeoutNotPositive = 60002;
    case NonBlockingConfirmationWithoutPublisherConfirms = 60003;
    case StreamChannelOverNonLibConnection = 60004;
    case PublisherAcknowledgmentsWithTransactions = 60005;
    case PublishingNotConfirmed = 60006;
    case MessageGroupIdAlreadyUsed = 60007;
    case TransactionOnUnconfiguredConnection = 60008;
    case ExchangeNotDefined = 60009;
    case QueueDeclarationWithoutDefinition = 60010;
    case QueueNotDefined = 60011;
    case StreamQueueDurabilityChange = 60012;
    case StreamQueueExclusivityChange = 60013;
    case StreamQueueAutoDeleteChange = 60014;
    case StreamChannelStartingAtNext = 60015;
    case ConsumerQueueNameEmpty = 60016;
    case HeaderBindingOnNonHeadersExchange = 60017;
    case BrokerConnectionFailed = 60018;
}
