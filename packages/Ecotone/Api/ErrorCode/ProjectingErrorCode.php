<?php

declare(strict_types=1);

namespace Ecotone\Api\ErrorCode;

/**
 * licence Apache-2.0
 */
enum ProjectingErrorCode: int implements ErrorCode
{
    public const GROUP = 42;

    case BackfillCompletionChannelWithoutAsyncChannel = 42001;
    case BackfillPartitionBatchSizeTooSmall = 42002;
    case RebuildCompletionChannelWithoutAsyncChannel = 42003;
    case RebuildPartitionBatchSizeTooSmall = 42004;
    case PartitionHeaderWithoutAutomaticInitialization = 42005;
    case ProjectionBuilderNotRegistered = 42006;
    case AsynchronousProjectionWithSeveralChannels = 42007;
    case PollingWithAsynchronous = 42008;
    case StreamingWithAsynchronous = 42009;
    case PollingWithStreaming = 42010;
    case PollingWithPartitioned = 42011;
    case PartitionedWithStreaming = 42012;
    case PartitionedWithManualKickOff = 42013;
    case AsynchronousRunEndpointIdTaken = 42014;
    case ProjectionWithoutStreamSource = 42015;
    case GlobPatternInEventHandlerRoute = 42016;
    case FromStreamPointingToAggregate = 42017;
    case FromAggregateStreamNotAnAggregate = 42018;
    case ProjectionNotRegistered = 42019;
    case CommitOfInactiveTransaction = 42020;
    case RollbackOfInactiveTransaction = 42021;
    case PartitionProviderNotFound = 42022;
    case EventLoadingBatchSizeTooSmall = 42023;
    case ProjectionNotInitialized = 42024;
    case UnknownProjectionName = 42025;
    case StateStorageNotFound = 42026;
    case StreamSourceNotFound = 42027;
    case TaggedStreamLoadWithoutPartitionKey = 42028;
    case TaggedStreamDeclaredMoreThanOnce = 42029;
    case TaggedStreamCombinedWithOtherSource = 42030;
    case TaggedStreamWithoutPartitioned = 42031;
    case TaggedStreamWithPartitionHeader = 42032;
    case TaggedStreamTagNotDeclared = 42033;
    case TaggedStreamOnFilterOnlyTag = 42034;
    case ProjectionLifecycleWithoutProjection = 42035;
}
