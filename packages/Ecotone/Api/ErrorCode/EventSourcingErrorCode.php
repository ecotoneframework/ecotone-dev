<?php

declare(strict_types=1);

namespace Ecotone\Api\ErrorCode;

/**
 * licence Apache-2.0
 */
enum EventSourcingErrorCode: int implements ErrorCode
{
    public const GROUP = 40;

    case EventPayloadMissing = 40001;
    case EventCriteriaAggregateWithoutAggregateType = 40002;
    case EventCriteriaLimitBelowOne = 40003;
    case EventCriteriaOrWithLimitedCriterion = 40004;
    case EventCriteriaNarrowingOrCombination = 40005;
    case MetadataMatcherFieldTypeInvalid = 40006;
    case MetadataMatcherOperatorInvalid = 40007;
    case MetadataMatcherValueNotArray = 40008;
    case MetadataMatcherRegexValueNotString = 40009;
    case MetadataMatcherValueNotScalar = 40010;
    case SnapshotWithoutAggregateVersion = 40011;
    case EventStoreOptionalFromNumberBelowOne = 40012;
    case EventStoreCountBelowOne = 40013;
    case EventStoreFromNumberBelowOne = 40014;
    case EventStoreUnexpectedMetadataField = 40015;
    case CounterTagOptOutOfNonAggregate = 40016;
    case CounterTagOptOutOfEventSourcingAggregate = 40017;
    case CounterTagAggregateWithoutAggregateType = 40018;
    case CounterTagNameTooLong = 40019;
    case EventTagNameCollidesWithCounterTag = 40020;
    case CounterTagHandlerWithoutDatabaseTransaction = 40021;
    case FilterOnlyTagUnknown = 40022;
    case DynamicConsistencyBoundaryDisabled = 40023;
    case EventTagClassLevelWithoutValue = 40024;
    case EventTagOnNonPublicMethod = 40025;
    case EventTagNameInvalid = 40026;
    case EventTagPropertyTypeUnsupported = 40027;
    case TagValueBoolean = 40028;
    case TagValueTypeUnsupported = 40029;
    case TagValueEmpty = 40030;
    case TagValueNotUtf8 = 40031;
    case TagValueContainsNulByte = 40032;
    case TagValueTooLong = 40033;
    case TagValueTrailingWhitespace = 40034;
    case NoEventCarriesTag = 40035;
    case EventCriteriaAggregateClassNotFound = 40036;
    case EventCriteriaAggregateIdentifierNotDeclared = 40037;
    case EventCriteriaOverSeveralConnections = 40039;
    case AppendConditionOfOtherConnection = 40041;
    case TaggedReadOfUnknownConnection = 40540;
    case StreamSettingOnAttribute = 40541;
    case EventStoreNameOnAttribute = 40550;
}
