<?php

declare(strict_types=1);

namespace Ecotone\Api\EventSourcing\ErrorCode;

use Ecotone\Api\ErrorCode\ErrorCode;

/**
 * licence Apache-2.0
 */
enum DbalProjectingErrorCode: int implements ErrorCode
{
    public const GROUP = 42;

    case StateGatewayWithoutAggregateStream = 42501;
    case StateGatewayWithAmbiguousStream = 42502;
    case PartitionHeaderWithoutAggregateType = 42503;
    case TagTableMissing = 42504;
    case StateTableMissing = 42505;
    case StateVersionColumnMissing = 42506;
    case AggregateStreamWithoutPartitionKey = 42507;
    case StreamFilterNotFound = 42508;
    case MalformedAggregatePartitionKey = 42509;
    case NoMatchingStreamFilter = 42510;
    case LastEventWithoutAggregateVersion = 42511;
    case GlobalStreamWithPartitionKey = 42512;
    case NegativePosition = 42513;
    case MaxGapAbovePosition = 42514;
    case MalformedPosition = 42515;
    case PositionNotAdvancing = 42516;
    case ProjectionStateSharedByTenants = 42517;
}
