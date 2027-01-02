<?php

declare(strict_types=1);

namespace Ecotone\Api\EventSourcing\ErrorCode;

use Ecotone\Api\ErrorCode\ErrorCode;

/**
 * licence Apache-2.0
 */
enum DbalEventSourcingErrorCode: int implements ErrorCode
{
    public const GROUP = 40;

    case GapTrackingMaxPositionsBehindBelowOne = 40501;
    case GapTrackingCutOffNotPositive = 40502;
    case StreamWithoutName = 40503;
    case StreamNameEmpty = 40504;
    case LegacyStreamNameEmpty = 40505;
    case AggregateSavedOnOtherConnectionThanEventStore = 40506;
    case DbalModuleNotEnabled = 40507;
    case StreamNotDeclared = 40508;
    case FlowTestWithoutEventStoreConnection = 40509;
    case EmitOutsideProjection = 40511;
    case UndeclaredStreamReadByProjection = 40512;
    case UndeclaredStreamAppendedTo = 40513;
    case EventStreamTableMissing = 40514;
    case StreamDeletedInsideTransaction = 40515;
    case LegacyAggregateConstraintRejectedEvent = 40516;
    case FromVersionBelowOne = 40517;
    case AggregatelessEventInPartitionedStream = 40518;
    case StreamConnectionNotRegistered = 40519;
    case BackfilledEventNotDeserializable = 40520;
    case TagTablesMissing = 40521;
    case TagVersionNotRestored = 40522;
    case TaggedAppendWithoutTransaction = 40523;
    case TagBackfillWithoutTransaction = 40524;
    case AggregateIdentifierMissing = 40525;
    case ConcurrentAppendUniqueConstraintViolated = 40526;
    case TagVersionLockedByConcurrentTransaction = 40527;
    case EmitToStreamWithoutStream = 40529;
    case StreamDeclaredOnProjection = 40530;
    case EmitToStreamOutsideProjection = 40531;
    case StreamConfiguredTwice = 40537;
    case DefaultStreamConfiguredByName = 40538;
    case StreamSettingOnEventSourcingConfiguration = 40539;
    case StreamTableOnDefaultConnection = 40542;
    case CounterMigrationWithoutTransaction = 40543;
    case CounterMigrationWithoutCompositeAggregate = 40544;
    case ConflictingAggregateCounters = 40545;
    case AggregateCounterChangedDuringMigration = 40546;
    case InvalidCompositeCounter = 40547;
    case StreamTableConfiguredTwice = 40548;
    case DefaultStreamTableNameEmpty = 40549;
    case EventStoreNameOnEventSourcingConfiguration = 40551;
    case DefaultStreamTableOnEventSourcingConfiguration = 40552;
}
