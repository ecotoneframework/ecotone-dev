<?php

declare(strict_types=1);

namespace Ecotone\Api\Dbal\ErrorCode;

use Ecotone\Api\ErrorCode\ErrorCode;

/**
 * licence Apache-2.0
 */
enum DatabaseErrorCode: int implements ErrorCode
{
    public const GROUP = 50;

    case ConnectionPoolWaitSecondsNotNumeric = 50001;
    case TableManagerNotFoundForFeature = 50002;
    case SetupManagerNotRegisteredForConnection = 50003;
    case AmbiguousDefaultConnection = 50004;
    case OutboxForwardingRequiresSourceAndTarget = 50005;
    case OutboxForwardingChannelNamesNotStrings = 50006;
    case OutboxForwardingSourceEqualsTarget = 50007;
    case OutboxForwardingBatchSizeNotPositive = 50008;
    case OutboxForwardingEndpointIdEmpty = 50009;
    case OutboxForwardingSharedSourceConfiguredDifferently = 50010;
    case ConnectionParameterWithoutCurrentConnection = 50011;
    case CurrentConnectionParameterTypeMismatch = 50012;
    case CurrentConnectionOutsideTenantTransaction = 50013;
    case CurrentConnectionAmbiguous = 50014;
    case PublisherReferenceNameDuplicated = 50015;
    case FlowTestConnectionMissingForChannel = 50016;
    case ConnectionPoolWaitNegative = 50017;
    case ConnectionPoolSizeNotPositive = 50018;
    case ConnectionPoolPostgresBlocksCoroutines = 50019;
    case ConnectionPoolExhausted = 50020;
    case MissingTable = 50021;
    case MissingColumns = 50022;
    case TableManagerNotFoundForFeatures = 50023;
    case FlowTestSetupConnectionMissing = 50024;
    case BusinessMethodUnsupportedFetchMode = 50025;
    case BusinessMethodWithoutReturnType = 50026;
    case BusinessMethodWriteReturnTypeInvalid = 50027;
    case BusinessMethodQueryReturnsVoid = 50028;
    case BusinessMethodParameterDefinedTwiceInAttribute = 50029;
    case BusinessMethodParameterNameMissing = 50030;
    case BusinessMethodParameterExpressionMissing = 50031;
    case BusinessMethodParameterAttributeRepeated = 50032;
    case BusinessMethodParameterDefinedTwice = 50033;
    case TransactionOpenedByAnotherExecution = 50034;
    case TransactionReconnectProtectionMissing = 50035;
    case TransactionOnUnconfiguredConnection = 50036;
    case DocumentStoreDocumentNotAdded = 50037;
    case DocumentStoreInsertNotConfirmed = 50038;
    case DocumentStoreDocumentToUpdateNotFound = 50039;
    case DocumentStoreDocumentNotFound = 50040;
    case DocumentStoreDocumentNotUpdated = 50041;
    case DocumentStoreVersionColumnMissing = 50042;
    case DocumentStoreDocumentNotConvertible = 50043;
    case ObjectManagerNotFoundForConnection = 50044;
    case ManagerRegistryConnectionUsedByAnotherExecution = 50045;
    case ManagerRegistryMethodNotSupported = 50046;
    case MultiTenantMappingMissing = 50047;
    case MultiTenantHeaderMissing = 50048;
    case MultiTenantConnectionNotManagerRegistry = 50049;
    case MultiTenantConnectionNotDbal = 50050;
    case MultiTenantReferenceNotConnectionFactory = 50051;
    case MultiTenantAnotherTenantActive = 50052;
    case TenantResolverMisplaced = 50053;
    case MultiTenantConfigurationDuplicated = 50054;
    case TenantResolverExpressionResultInvalid = 50055;
    case ObjectManagerIdentityCollision = 50056;
    case ObjectManagerConnectionNotManagerRegistry = 50057;
    case CurrentConnectionObjectManagerWithoutOrm = 50058;
    case DocumentStoreAggregateIdTooLong = 50059;
    case MultiTenantHeaderInvalid = 50061;
}
