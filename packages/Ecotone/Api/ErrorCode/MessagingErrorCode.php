<?php

declare(strict_types=1);

namespace Ecotone\Api\ErrorCode;

/**
 * licence Apache-2.0
 */
enum MessagingErrorCode: int implements ErrorCode
{
    public const GROUP = 20;

    case BatchPublishingNotEnabled = 20001;
    case CacheDirectoryNotCreatable = 20002;
    case CacheFileNotReplaceable = 20003;
    case CacheFileNotWritable = 20004;
    case ChannelDestinationDoesNotExist = 20005;
    case ChannelDirectSharedByHandlers = 20006;
    case ChannelInMemoryAcknowledgeRequiresPollableChannel = 20007;
    case ChannelInterceptorExpectsPollableChannel = 20008;
    case ChannelInterceptorExpectsSubscribableChannel = 20009;
    case ChannelInterceptorOfWrongType = 20010;
    case ChannelManagerNotFound = 20011;
    case ChannelMessageAlreadyAcknowledged = 20012;
    case ChannelNotManagedForDeletion = 20013;
    case ChannelNotManagedForInitialization = 20014;
    case ChannelPayloadConverterMissing = 20015;
    case ChannelPayloadNotConvertibleForSending = 20016;
    case ChannelRequeueLoopDetected = 20017;
    case ChannelStreamingReceiveNotSupported = 20018;
    case ChannelWithoutHandler = 20019;
    case CollectorChannelAlreadyTaken = 20020;
    case CollectorWithoutChannelNames = 20021;
    case CollectorWithoutTargetChannel = 20022;
    case ConcurrencyAggregateVersionAlreadyRecorded = 20023;
    case ConcurrencyDataSubjectKeyCreatedElsewhere = 20024;
    case ConcurrencyEventIdAlreadyRecorded = 20025;
    case ConcurrencyGatheredGroupChanged = 20026;
    case ConcurrencyMessageAlreadyHandled = 20027;
    case ConcurrencyStaleAggregate = 20028;
    case ConcurrencyStaleDocument = 20029;
    case ConcurrencyStaleProjection = 20030;
    case ConfigurationVariableNotFound = 20031;
    case ConsumerAcknowledgeAlreadySent = 20032;
    case ConsumerChannelNotSubscribable = 20033;
    case ConsumerConnectionFailed = 20034;
    case ConsumerConnectionRetry = 20035;
    case ConsumerCoroutinesBelowOne = 20036;
    case ConsumerCoroutinesExtensionMissing = 20037;
    case ConsumerCoroutinesOnScheduledEndpoint = 20038;
    case ConsumerCoroutinesOnStream = 20039;
    case ConsumerCoroutinesWithOneAtATimeHandler = 20040;
    case ConsumerInboundAdapterReturnsVoid = 20041;
    case ConsumerInboundAdapterWithParameters = 20042;
    case ConsumerInboundAdapterWithoutEndpointId = 20043;
    case ConsumerMemoryLimitIncorrect = 20044;
    case ConsumerMessageNotDelivered = 20045;
    case ConsumerTimeLimitIncorrect = 20046;
    case CoroutineChannelChained = 20047;
    case CoroutineChannelExtensionMissing = 20048;
    case CoroutineChannelHandlerNeedsOneCoroutine = 20049;
    case CoroutineChannelHasNoSeparateConsumer = 20050;
    case CoroutineChannelPollingCoroutinesConfigured = 20051;
    case CoroutineChannelProjectionBatchReportsNeedOneCoroutine = 20052;
    case CoroutineChannelSendOutsideCoroutine = 20053;
    case CoroutineChannelUnsupportedDeliveryAttribute = 20054;
    case CoroutineChannelUnsupportedPollingSetting = 20055;
    case DatabaseTransactionLostOnReconnect = 20056;
    case DatabaseTransactionLostWhileSending = 20057;
    case DocumentAlreadyExists = 20058;
    case DocumentStringIsNotJson = 20059;
    case DynamicChannelHeaderMissing = 20060;
    case DynamicChannelHeaderValueNotMapped = 20061;
    case DynamicChannelInternalChannelNotPollable = 20062;
    case DynamicChannelNoChannelToPollFrom = 20063;
    case DynamicChannelNoChannelToSendTo = 20064;
    case DynamicChannelNotPollable = 20065;
    case DynamicChannelSkipDecisionNotBoolean = 20066;
    case DynamicChannelWithoutReceivingStrategy = 20067;
    case DynamicChannelWithoutSendingStrategy = 20068;
    case ErrorMessageFromNonGenericMessage = 20069;
    case GenericMessagePayloadIsAnotherMessage = 20070;
    case GenericMessageWithNullPayload = 20071;
    case HeaderDoesNotExist = 20072;
    case HeaderNameEmpty = 20073;
    case HeaderNameNotString = 20074;
    case HeaderNotExistingRetrieved = 20075;
    case HeaderRoutingSlipNotSet = 20076;
    case HeaderTimestampMissing = 20077;
    case LoggingLevelUnknown = 20078;
    case MessageBuilderWithoutPayload = 20079;
    case MessagePayloadIsAnotherMessage = 20080;
    case MessageRejected = 20081;
    case MessageWithNullPayload = 20082;
    case PublishingConfirmationAwaitFailed = 20083;
    case PublishingDeliveriesFailed = 20084;
    case PublishingNotConfiguredForDeferred = 20085;
    case SchedulingCronExpressionIncorrect = 20086;
    case SchedulingDurationFromCalendarInterval = 20087;
    case SchedulingInvalidDateFormat = 20088;
    case SchedulingTimestampOutOfRange = 20089;
    case DocumentToUpdateNotFound = 20090;
    case DocumentNotFound = 20091;
    case SchedulingCronExpressionValueIncorrect = 20092;
    case ConfirmationTimeoutNotPositive = 20093;
    case TenantActivatedWhileAnotherIsActive = 20094;
    case MessageGroupIdAlreadyUsed = 20095;
    case CoroutineChannelTakesNoBatchMessage = 20096;
    case HeaderValueOfWrongType = 20097;
    case CoroutineChannelOfUnsentMessageUnknown = 20098;
    case CoroutineChannelIsItsOwnErrorChannel = 20099;
}
