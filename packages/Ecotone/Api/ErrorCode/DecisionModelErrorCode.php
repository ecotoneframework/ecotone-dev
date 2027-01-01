<?php

declare(strict_types=1);

namespace Ecotone\Api\ErrorCode;

/**
 * licence Apache-2.0
 */
enum DecisionModelErrorCode: int implements ErrorCode
{
    public const GROUP = 41;

    case ConcurrentAppendConflictOnTag = 41001;
    case AggregateChangedSinceLoaded = 41002;
    case AggregateIdentifierNotResolvedFromMessage = 41003;
    case ModelScopedOnlyByFilterOnlyTags = 41004;
    case SnapshotsForNonDecisionModel = 41005;
    case SagaFetchedIntoBoundaryHandler = 41006;
    case AggregateWithoutCounterTagFetchedIntoBoundaryHandler = 41007;
    case ModelInjectedMoreThanOnce = 41008;
    case AggregateBackedModelOnOtherConnection = 41009;
    case ModelEventRecordedOnOtherConnection = 41010;
    case BoundaryScopedOnlyByAggregatesWithoutCounterTag = 41011;
    case BoundaryScopedOnlyByFilterOnlyTags = 41012;
    case BoundaryDeclaredTwiceForMessage = 41013;
    case BoundaryNotStatic = 41014;
    case BoundaryWithoutMessageParameter = 41015;
    case BoundaryReturnTypeInvalid = 41016;
    case BoundaryWithFetchParameter = 41017;
    case BoundaryWithDecisionModelParameter = 41018;
    case BoundaryParameterUnresolvable = 41019;
    case BoundaryScopesQueryHandler = 41020;
    case BoundaryScopesNoHandler = 41021;
    case FetchedAggregateRecordedEvents = 41022;
    case ModelParameterNotObjectType = 41023;
    case ModelWithoutApplyMethod = 41024;
    case ModelScopedByNoTag = 41025;
    case ModelHandledEventMissingTag = 41026;
    case ModelEventsDeclareDifferentTagLiterals = 41027;
    case ModelScopedByAggregateAndTags = 41028;
    case ModelBackingAggregateNotLoadable = 41029;
    case ModelEventsNotRecordedByBackingAggregate = 41030;
    case ModelBackedBySaga = 41031;
    case ModelBackedByStateBasedAggregate = 41032;
    case ModelBackedByNonEventSourcingAggregate = 41033;
    case ModelConstructorWithParameters = 41034;
    case ModelConstructorNotPublic = 41035;
    case ModelDeclaredAsAggregateOrSaga = 41036;
    case ModelOwnsHandler = 41037;
    case ApplyMethodWithoutEventParameter = 41039;
    case ApplyMethodEventNotConcreteClass = 41040;
    case ModelNotBackedByAggregate = 41041;
    case ModelDefinitionNotFound = 41042;
    case ModelParameterNotLoaded = 41043;
    case TagNotResolvedFromMessage = 41044;
    case TagResolvedToSeveralValues = 41045;
    case TagResolvedValueInvalid = 41046;
    case MessageWithoutAggregateIdentifierProperty = 41047;
    case MessageWithoutTagProperty = 41048;
    case SnapshotConverterMissing = 41049;
    case SnapshotConverterReturnedNonString = 41050;
    case SnapshotDocumentStoreNotRegistered = 41051;
    case FetchedAggregateOnOtherConnection = 41052;
}
