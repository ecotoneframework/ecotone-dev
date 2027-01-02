<?php

declare(strict_types=1);

namespace Ecotone\Api\ErrorCode;

/**
 * licence Apache-2.0
 */
enum ModellingErrorCode: int implements ErrorCode
{
    public const GROUP = 30;

    case EventStreamEventNotOfEventType = 30001;
    case AggregateVersionDeclaredOnSeveralProperties = 30002;
    case AggregateReturnedUndeclaredNextState = 30003;
    case EventSourcedAggregateWithoutVersionProperty = 30004;
    case AggregateFactoryMethodNotReturningObject = 30005;
    case AggregateParameterConverterOfWrongType = 30006;
    case NextStateNotReturnedByAroundInterceptor = 30007;
    case NextStateOfAnotherClass = 30008;
    case NextStateWithChangedIdentifiers = 30009;
    case AggregateIdentifierHeaderMissing = 30010;
    case AggregateIdentifierValueMissing = 30011;
    case AggregateNotFoundWithoutIdentifiers = 30012;
    case AggregateNotFound = 30013;
    case NextStateFactorySharingMessageHasOutputChannel = 30014;
    case ImmutableEventsOnEventSourcedAggregate = 30015;
    case ImmutableEventsOnNonReadonlyClass = 30016;
    case ImmutableEventsBesideAnotherAggregateEventsMethod = 30017;
    case NextStateRepositoryCannotReplaceLoadedObject = 30018;
    case NextStateNotTheOnlyResult = 30019;
    case NextStateOnNonReadonlyClass = 30020;
    case NextStateWithSplitter = 30021;
    case NextStateWithOutputChannel = 30022;
    case NextStateWithOwnAggregateEventsMethod = 30023;
    case AggregateNotRegistered = 30024;
    case AggregateEventsMethodReturningVoid = 30025;
    case IdentifierMethodWithParameters = 30026;
    case PureEventSourcedAggregateNotReturningIterable = 30027;
    case AggregateInstanceMissingForRecordedEvents = 30028;
    case CalledAggregateClassHeaderMissing = 30029;
    case AggregateWithoutIdentifierAfterCall = 30030;
    case EventSourcedAggregateNotReturningEvents = 30031;
    case EventSourcedAggregateReturnedNonObjectEvent = 30032;
    case AggregateIdentifierObjectWithoutToString = 30033;
    case AggregateIdentifierIsArray = 30034;
    case AggregatePayloadConversionFailed = 30035;
    case AggregateWithoutIdentifiers = 30036;
    case AggregateMetadataIdentifierMappingToUnknownIdentifier = 30037;
    case AggregateIdentifierMappingToUnknownIdentifier = 30038;
    case RepositoryAttributeOnInterface = 30039;
    case NamedEventNameNotUnique = 30040;
    case AggregateFactoryAndActionHandlersAmbiguous = 30041;
    case AggregateMultipleFactoryMethodsOnSameRoute = 30042;
    case AggregateQueryHandlerWithUnionType = 30043;
    case RepositoryGatewayInvalidReturnType = 30044;
    case SavingRepositoryWithoutAggregateParameter = 30045;
    case SavingRepositoryWithoutEventsParameter = 30046;
    case RepositoryForUnknownAggregate = 30047;
    case SavingRepositoryWithoutAggregateTypeHint = 30048;
    case FetchingRepositoryWithoutIdentifierParameter = 30049;
    case RoutingEventWithoutMessagingConfiguration = 30050;
    case AggregateMagicMethodAsHandler = 30051;
    case AggregateCommandHandlerWithUnionType = 30052;
    case SplitterSharingRouteWithFactory = 30054;
    case AggregateActionHandlerOfUnknownType = 30055;
    case AggregateRepositoryClassNotFound = 30056;
    case AggregateRepositoryBuilderNotFound = 30057;
    case InstantRetryOnNonCommandBusInterface = 30058;
    case InstantRetryNotOnInboundChannelAdapter = 30059;
    case BusRoutingKeyNotString = 30060;
    case BusRoutingKeyMissing = 30061;
    case BusRoutingCatchAllRouteAlreadyRegistered = 30062;
    case BusRoutingClassAliasAlreadyRegistered = 30063;
    case BusRoutingKeyAliasAlreadyRegistered = 30064;
    case BusRoutingAlreadyOptimized = 30065;
    case BusRoutingChannelAlreadyRegistered = 30066;
    case BusRoutingKeyWithMultipleChannels = 30067;
    case CommandHandlerNotFound = 30068;
    case QueryHandlerNotFound = 30069;
    case EventFromRepositoryNotDeserialized = 30070;
    case EventSourcedConstructorWithParameters = 30071;
    case EventSourcedConstructorNotPublic = 30072;
    case ApplyMethodStatic = 30073;
    case ApplyMethodWithoutParameters = 30074;
    case ApplyMethodWithoutEventTypeHint = 30075;
    case EventSourcedAggregateWithoutApplyMethod = 30076;
    case InitialStateOnUnsupportedClass = 30077;
    case ApplyMethodInvalidReturnType = 30078;
    case ApplyMethodsMixingStyles = 30079;
    case InitialStateDeclaredMoreThanOnce = 30080;
    case InitialStateWithoutApplyMethod = 30081;
    case InitialStateBesideApplyChangingTheObject = 30082;
    case ApplyReturningNextStateNotStaticTakingState = 30083;
    case ApplyReturningNextStateOnNonReadonlyClass = 30084;
    case ApplyReturningNextStateWithoutInitialState = 30085;
    case ApplyReturningNextStateWithVersionProperty = 30086;
    case InitialStateMethodInvalidSignature = 30087;
    case RepositoryNotAvailableForAggregate = 30088;
    case EventSourcedAggregateWithSeveralIdentifiers = 30089;
    case OneOfSeveralAggregateIdentifiersMissing = 30090;
    case NextStepMappingGivesNoIdentifier = 30091;
}
