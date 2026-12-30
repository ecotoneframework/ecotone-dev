<?php

declare(strict_types=1);

namespace Ecotone\Api\ErrorCode;

/**
 * licence Apache-2.0
 */
enum LicenceErrorCode: int implements ErrorCode
{
    public const GROUP = 12;

    case OpenSslExtensionMissing = 12001;
    case InvalidLicenceKey = 12002;
    case LicenceExpired = 12003;
    case HighThroughputPublishing = 12004;
    case AmqpStreamChannel = 12005;
    case AmqpConsumer = 12006;
    case Kafka = 12007;
    case BatchMessage = 12008;
    case BatchForwarding = 12009;
    case CoroutineMessageChannel = 12010;
    case ConsumerCoroutines = 12011;
    case DynamicMessageChannel = 12012;
    case ChannelInterceptor = 12013;
    case ChangingHeaders = 12014;
    case GatewayErrorChannel = 12015;
    case GatewayDelayedRetry = 12016;
    case AsynchronousGateway = 12017;
    case AsynchronousErrorChannel = 12018;
    case InstantRetryAttribute = 12019;
    case Orchestrator = 12020;
    case CollectedHandler = 12021;
    case GatherChannel = 12022;
    case ClosureExpression = 12023;
    case FetchAggregateExpression = 12024;
    case ApplyMethodParameters = 12025;
    case DistributedBusWithServiceMap = 12026;
    case Pulse = 12027;
    case FlowVersions = 12028;
    case MessageFlowGraph = 12029;
    case McpServer = 12030;
    case DynamicConsistencyBoundary = 12031;
    case PollingProjection = 12032;
    case StreamingProjection = 12033;
    case ProjectionStateInFlush = 12034;
    case ProjectionNameParameter = 12035;
    case TaggedStreamProjection = 12036;
    case EnterpriseProjectionFeatures = 12037;
    case CustomStreamSource = 12038;
    case CustomPartitionProvider = 12039;
    case CustomProjectionStateStorage = 12040;
    case MultiTenantProjection = 12041;
    case MultiTenancy = 12042;
    case TenantResolver = 12043;
    case LaravelMultiTenantSwitching = 12044;
    case CurrentConnectionObjectManager = 12045;
    case DeduplicatedGateway = 12046;
    case PartitionDeadLetter = 12047;
    case FlowTracking = 12048;
    case DataProtection = 12049;
    case ComposableUnitBoot = 12050;
    case ComposableUnitRegistration = 12051;
    case ComposableCommandHandlerExposure = 12052;
    case EmittingProjectionHeader = 12053;
}
