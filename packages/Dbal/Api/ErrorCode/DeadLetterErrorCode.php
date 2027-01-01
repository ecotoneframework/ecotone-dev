<?php

declare(strict_types=1);

namespace Ecotone\Api\Dbal\ErrorCode;

use Ecotone\Api\ErrorCode\ErrorCode;

/**
 * licence Apache-2.0
 */
enum DeadLetterErrorCode: int implements ErrorCode
{
    public const GROUP = 51;

    case DeadLetterRecordNotConfirmed = 51007;
    case DeadLetterMessageNotFound = 51008;
    case DeadLetterReplayToUnknownChannel = 51009;
    case DeadLetterReplayToNonAsynchronousChannel = 51010;
    case DeadLetterReplayWithoutTargetChannel = 51011;
    case PartitionDeadLetterWithDeadLetterOff = 51012;
    case PartitionDeadLetterOnSynchronousHandler = 51013;
    case PartitionDeadLetterOnClassWithoutAsynchronousHandler = 51014;
    case PartitionDeadLetterOnProjectionEventHandler = 51015;
    case PartitionDeadLetterProjectionNotPartitionedAndAsynchronous = 51016;
    case PartitionDeadLetterKeyNamedOnProjection = 51017;
    case PartitionDeadLetterProjectionReadsTaggedStream = 51018;
    case PartitionDeadLetterKeySourcesDiffer = 51019;
    case PartitionDeadLetterKeyFromHeaderAndExpression = 51020;
    case PartitionDeadLetterKeyNotNamed = 51021;
    case PartitionDeadLetterWithoutDbalDeadLetterChannel = 51022;
    case PartitionHeldInDeadLetter = 51023;
    case PartitionKeyNotCalculated = 51024;
    case PartitionReplayConflict = 51025;
}
