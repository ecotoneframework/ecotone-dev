<?php

declare(strict_types=1);

namespace Ecotone\Api\ErrorCode;

/**
 * licence Apache-2.0
 */
enum HandlerAttributeErrorCode: int implements ErrorCode
{
    public const GROUP = 11;

    case HeaderNameEmpty = 11001;
    case AddHeaderNeedsEitherValueOrExpression = 11002;
    case AggregateTypeEmpty = 11003;
    case ChannelNameEmpty = 11004;
    case AsynchronousExecutionAttributeOfWrongType = 11005;
    case ClassReferenceNameEmpty = 11006;
    case HandlerIdentifierMappingDefinedTwice = 11007;
    case DeduplicatedHeaderNameAndExpressionBothGiven = 11008;
    case DelayedTimeAndNamedDurationsBothGiven = 11009;
    case DelayedRetryNegativeInitialDelay = 11010;
    case DelayedRetryMultiplierNotPositive = 11011;
    case DelayedRetryMaxRetriesNotPositive = 11012;
    case DelayedRetryEmptyDeadLetterChannel = 11013;
    case HeaderAttributeNameEmpty = 11014;
    case IdentifierMethodPropertyNameEmpty = 11015;
    case NamedEventNameEmpty = 11016;
    case RelatedAggregateClassNameEmpty = 11017;
    case ScheduledRequestChannelNameEmpty = 11018;
    case EndpointIdEqualsInputChannelName = 11019;
    case ServiceContextWithConstructorParameters = 11020;
    case ServiceContextReturnedNonObject = 11021;
    case ServiceConfigurationGivenMoreThanOnce = 11022;
    case AsynchronousEndpointWithoutEndpointId = 11023;
    case AsynchronousExecutionRefused = 11024;
    case CollectedHandlerWithoutEndpointId = 11025;
    case CollectedHandlerWithSeveralHandlerAttributes = 11026;
    case CollectedHandlerAlsoGathered = 11027;
    case CollectedHandlerOnAggregateOrSaga = 11028;
    case CollectedHandlerOnQueryHandler = 11029;
    case CollectedWithoutHandlerAttribute = 11030;
    case CollectedInternalHandlerWithoutInputChannel = 11031;
    case CollectedCommandHandlerWithoutRoutingKey = 11032;
    case CollectedEventHandlerWithoutListenTo = 11033;
    case CollectedHandlerNotAsynchronous = 11034;
    case CollectedHandlerWithoutReleaseLimit = 11035;
    case CollectedMaxSizeNotPositive = 11036;
    case CollectedMaxWaitNotPositive = 11037;
    case CollectedHandlerFirstParameterNotCollectedMessages = 11038;
    case ConverterWithoutSingleParameter = 11039;
    case ConverterReturningVoid = 11040;
    case ConverterWithUnionTypeParameter = 11041;
    case DelayedOnChannelThatDoesNotDelay = 11042;
    case DelayedExceedsChannelMaximumDelay = 11043;
    case TimeToLiveOnChannelThatDoesNotExpire = 11044;
    case DelayedDeliveryDelayOfWrongType = 11045;
    case DelayedDeliveryDelayNotIntegerOrDuration = 11046;
    case DelayedDeliveryDelayStringWithoutUtcOffset = 11047;
    case DelayedRetryOnInboundChannelAdapter = 11048;
    case DelayedRetryWithErrorChannelOnHandler = 11049;
    case DelayedRetryWithErrorChannelOnGateway = 11050;
    case ExtensionObjectRegisteredTwice = 11051;
    case GatheredHandlerWithoutEndpointId = 11052;
    case SplitterGatheringWithoutEndpointId = 11053;
    case GatheredWithoutHandlerAttribute = 11054;
    case GatheredHandlerFirstParameterNotGatheredParts = 11055;
    case GatheredHandlerWithoutSplitter = 11056;
    case GatheredHandlerNotAsynchronous = 11057;
    case SplitterGatherChannelWithoutGatheredHandler = 11058;
    case GatheredOrCollectedTimeoutOnChannelThatDoesNotDelay = 11059;
    case GatheredOrCollectedTimeoutExceedsChannelMaximumDelay = 11060;
    case GatheredOrCollectedDurableStorageMissing = 11061;
    case GatheredProjectionRunDurableStorageMissing = 11062;
    case GatheredChannelDurableStorageMissing = 11063;
    case GatheredProjectionRunChannelNotRegistered = 11064;
    case GatheredProjectionBatchCompletionChannelNotRegistered = 11065;
    case GatewayHeaderWithExpression = 11066;
    case OrchestratorGatewayWithTooFewParameters = 11068;
    case OrchestratorGatewayWithTooManyParameters = 11069;
    case OrchestratorGatewayFirstParameterNotArray = 11070;
    case OrchestratorGatewayThirdParameterNotArray = 11071;
    case OrchestratorOnAggregateOrSaga = 11072;
    case OrchestratorWithoutReturnType = 11073;
    case OrchestratorReturningVoid = 11074;
    case OrchestratorReturningUnionType = 11075;
    case OrchestratorReturningNullableType = 11076;
    case OrchestratorNotReturningArray = 11077;
    case ConverterClosureExpressionNotSupported = 11078;
    case PollerNotConnectedWithEndpoint = 11079;
    case ServiceActivatorOnAggregateOrSaga = 11080;
    case SplitterOnQueryHandler = 11081;
    case SplitterOnProjection = 11082;
    case SplitterWithInputChannelNameOnHandler = 11083;
    case SplitterSettingBelongingToHandler = 11084;
    case SplitterWithRequiredInterceptorNamesOnHandler = 11085;
    case SplitterWithChangingHeadersAttribute = 11086;
    case SplitterOnHandlerChangingHeaders = 11087;
    case SplitterOnAggregateOrSagaFactory = 11088;
    case SplitterOnEventSourcedEventsReturn = 11089;
    case SplitterWithoutIterableReturnType = 11090;
    case SplitterGatheringHandlerWithoutEndpointId = 11091;
    case SplitterHandlerWithoutOutputChannel = 11092;
    case DefaultTimeToLiveOnChannelThatDoesNotExpire = 11093;
}
