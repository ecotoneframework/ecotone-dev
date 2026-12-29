<?php

declare(strict_types=1);

namespace Ecotone\Api\ErrorCode;

/**
 * licence Apache-2.0
 */
enum ComposableErrorCode: int implements ErrorCode
{
    public const GROUP = 32;

    case CommandHandledByApplicationAndUnit = 32001;
    case UnitGivenUnitConfiguration = 32002;
    case UnitNameInvalid = 32003;
    case HandlerNameUsedTwiceInUnit = 32004;
    case UnitWithoutHandler = 32005;
    case UnitHandlersOnSeveralTransports = 32006;
    case HandlerNamedAsQueueChannel = 32007;
    case UnitSendsToQueueOfAnotherParticipant = 32008;
    case UnitOutputChannelUnknown = 32009;
    case GatewayToUnitExpectsReply = 32010;
    case UnitCommandHandlerWithoutRoutingKey = 32011;
    case UnitEventHandlerWithoutNameOrEndpointId = 32012;
    case UnitEventHandlerPatternNotPublishable = 32013;
    case UnitHandlerNameInvalid = 32014;
    case ProjectionInUnit = 32015;
    case DistributedHandlerInUnit = 32016;
    case UnitHandlerNotAsynchronous = 32017;
    case UnitHandlerOnSeveralQueues = 32018;
    case UnitHandlerQueueChannelMissing = 32019;
    case UnitHandlerQueueOnUnsupportedTransport = 32020;
    case ServiceNameInvalid = 32021;
    case UnitTransportMismatch = 32022;
    case UnitHandlerMessageTypeUndecodable = 32023;
    case UnitConfigurationNotJson = 32024;
    case UnitConfigurationNotAnObject = 32025;
    case UnitConfigurationSectionMissing = 32026;
    case UnitConfigurationSectionMalformed = 32027;
    case UnitConfigurationSubscriptionIncomplete = 32028;
    case UnitsCannotBeRegistered = 32029;
    case MessageCannotReturnFromUnit = 32030;
    case MessageToParticipantWithoutRoutingSlip = 32031;
    case HeaderCannotCrossParticipants = 32032;
    case PayloadNotConvertibleToJson = 32033;
    case PayloadPhpSerialized = 32034;
    case RoutingSlipNotAList = 32035;
    case RoutingSlipEndsWithQueue = 32036;
    case FirstHandlerNotExported = 32037;
    case LaterHandlerNotExported = 32038;
    case RoutingSlipNamesUnknownWord = 32039;
    case UnitQueueChannelNotRegistered = 32040;
    case ExposedEndpointNotACommandHandler = 32041;
    case ExposedHandlerWithoutRoutingKey = 32042;
    case ExposedHandlerTwice = 32043;
    case ExposedSynchronousHandlerWithoutChannel = 32044;
    case ExposedHandlerRunsOnAnotherChannel = 32045;
    case ExposedChannelNotShareable = 32046;
    case ExposedHandlersOnSeveralTransports = 32047;
    case ExposedHandlerNamedAsQueueChannel = 32048;
    case ExposedHandlerMessageTypeUndecodable = 32049;
    case UnitExposesCommandHandler = 32050;
    case ApplicationGivenApplicationCommands = 32051;
    case ApplicationCommandsNotJson = 32052;
    case ApplicationCommandsNotAnObject = 32053;
    case ApplicationCommandsSectionMissing = 32054;
    case ApplicationCommandsSectionMalformed = 32055;
    case ApplicationCommandsCannotBeRegistered = 32056;
    case PrintedEndpointNotExposed = 32057;
    case GatewayToApplicationExpectsReply = 32058;
}
