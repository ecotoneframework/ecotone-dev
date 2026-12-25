<?php

declare(strict_types=1);

namespace Ecotone\Api\ErrorCode;

/**
 * licence Apache-2.0
 */
enum MessagingSystemErrorCode: int implements ErrorCode
{
    public const GROUP = 10;

    case CombinedChannelReferenceNameMissing = 10001;
    case CombinedChannelsEmpty = 10002;
    case CombinedChannelNotAName = 10003;
    case CoroutineChannelCoroutinesBelowOne = 10004;
    case DistributedServiceMapAnnotationNotObject = 10005;
    case DistributedServiceNotInServiceMap = 10006;
    case DynamicChannelInternalChannelNotABuilder = 10007;
    case MediaTypePrimaryTypeEmpty = 10008;
    case MediaTypeSubtypeEmpty = 10009;
    case MediaTypeWithoutType = 10010;
    case MediaTypeWithoutSubtype = 10011;
    case MediaTypeParameterNotFound = 10012;
    case RetryMaxAttemptsNotPositive = 10013;
    case RetryMaxDelayNotPositive = 10014;
    case RetryMultiplierNotPositive = 10015;
    case RetryInitialDelayNegative = 10016;
    case ServiceNameInvalid = 10017;
    case LogContextHeaderNameEmpty = 10018;
    case TestConvertedChannelNameEmpty = 10019;
    case AnnotationOfTypeNotFound = 10020;
    case AnnotatedMethodNotResolvable = 10021;
    case AnnotatedPropertyNotResolvable = 10022;
    case AnnotationFinderWithoutCatalogAndNamespaces = 10023;
    case AnnotationFinderUnreadablePath = 10024;
    case AnnotationNotSingleOnClass = 10025;
    case RootCatalogNotFound = 10026;
    case HandlerAttributeOnNonPublicMethod = 10027;
    case AttributeNotFoundForClass = 10028;
    case ExtensionObjectNotAnObject = 10029;
    case MessageChannelNotFound = 10030;
    case RequiredReferenceMissing = 10031;
    case DefinitionArgumentNotDumpable = 10032;
    case DefinitionAlreadyRegistered = 10033;
    case DefinitionNotFound = 10034;
    case AttributeNotSerializable = 10035;
    case EndpointAlreadyRegistered = 10036;
    case EndpointRunnerNotImplementingInterface = 10037;
    case EndpointAnnotationNotAttributeDefinition = 10038;
    case ReferenceIdEmpty = 10039;
    case ChannelResolverGivenNonMessageChannel = 10040;
    case ChannelNotResolvable = 10041;
    case ChannelResolverGivenNonNamedChannel = 10042;
    case ModuleMessagingGivenNonModule = 10043;
    case ConsumerWithoutConfiguration = 10044;
    case PollingMetadataForMissingEndpoint = 10045;
    case PollingMetadataForMissingErrorChannel = 10046;
    case RequiredInterceptorNotFound = 10047;
    case OutboxForwardingSourceChannelNotEnabled = 10048;
    case OutboxSourceChannelReusedInCombinedChannel = 10049;
    case AsynchronousChannelNotConfigured = 10050;
    case AsynchronousEndpointNotRegistered = 10051;
    case AsynchronousChannelNotPollable = 10052;
    case BatchForwardingOutboxAsExecutionChannel = 10053;
    case BatchForwardingOutboxAsOutputChannel = 10054;
    case BatchForwardingAlreadyRegistered = 10055;
    case MessageHandlerWithoutInputChannel = 10056;
    case EndpointIdNotUnique = 10057;
    case EndpointIdSameAsInputChannel = 10058;
    case EndpointIdSameAsChannelName = 10059;
    case MessageChannelNameEmpty = 10060;
    case MessageChannelRegisteredTwice = 10061;
    case ConsumerEndpointIdNotUnique = 10062;
    case GatewayRegisteredTwice = 10063;
    case GatewayRequestChannelNotFound = 10064;
    case MessageHandlerOutputChannelNotFound = 10065;
    case ReferenceNotCompilable = 10066;
    case MessageHandlerInputChannelNotFound = 10067;
    case EndpointNotFound = 10068;
    case ContainerReplacedWithDifferentType = 10069;
    case UnknownPackageName = 10070;
    case ModuleReferenceNotFound = 10071;
    case DumpedContainerNotLoadable = 10072;
    case ExternalReferenceNotFound = 10073;
    case DistributedServiceMapExcludeAndIncludePublishingServices = 10074;
    case ExecutionPollingCoroutinesBelowOne = 10075;
    case PollingMetadataCoroutinesBelowOne = 10076;
    case UnrecognisedConfigurationKey = 10077;
    case MultipleServiceConfigurationsInExtensionObjects = 10078;
    case ServiceConfigurationInExtensionObjectsAndServiceContext = 10079;
    case ErrorChannelAndDelayedRetryOnAsynchronousHandler = 10080;
    case ErrorChannelDirectlyOnAsynchronousHandler = 10081;
    case DelayedRetryDirectlyOnAsynchronousHandler = 10082;
    case GatewayNotRegistered = 10083;
    case ConsoleCommandNotRegistered = 10084;
    case PriorityTypeNotSupported = 10085;
    case CachedContainerStale = 10086;
    case CachedContainerDeleted = 10087;
}
