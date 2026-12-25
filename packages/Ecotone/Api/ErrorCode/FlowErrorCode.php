<?php

declare(strict_types=1);

namespace Ecotone\Api\ErrorCode;

/**
 * licence Apache-2.0
 */
enum FlowErrorCode: int implements ErrorCode
{
    public const GROUP = 82;

    case ConsoleCommandNameEmpty = 82001;
    case GraphEdgeStartsAtUnknownNode = 82002;
    case GraphEdgeEndsAtUnknownNode = 82003;
    case GraphNodeNotFound = 82004;
    case McpFlowToolArgumentMissing = 82005;
    case ConsoleCommandReturnTypeInvalid = 82006;
    case ConsoleCommandHeaderParameterNameReserved = 82007;
    case ConsoleCommandParameterNotFound = 82008;
    case ConsoleCommandHeaderNotIterable = 82009;
    case ConsoleCommandHeaderFormatInvalid = 82010;
    case ConsoleCommandArgumentMissing = 82011;
    case FlowDumpFormatUnknown = 82012;
    case FlowDumpFrameworkTracingLevelMissing = 82013;
    case FlowVersionsConfigurationRegisteredMoreThanOnce = 82014;
    case FlowVersionsLocationIsStreamAddress = 82015;
    case FlowVersionsLocationIsRelative = 82016;
    case FlowCompareFormatUnknown = 82017;
    case FlowChangedSinceStoredVersion = 82018;
    case FlowCompareWithoutStoredVersion = 82019;
    case FlowVersionLabelInvalid = 82020;
    case FlowVersionAlreadyStored = 82021;
    case FlowVersionLocationNotCreatable = 82022;
    case FlowVersionNotWritable = 82023;
    case FlowVersionNotStored = 82024;
    case FlowVersionFileNotJson = 82025;
    case FlowVersionFileIncomplete = 82026;
    case FlowVersionFileLabelMismatch = 82027;
    case FlowVersionFileFormatTooNew = 82028;
    case FlowVersionFileGraphUnreadable = 82029;
    case FlowVersionsLocationNotConfigured = 82030;
    case SymfonyConsoleNotInstalled = 82031;
    case ProjectionNameOrAllOptionMissing = 82032;
}
