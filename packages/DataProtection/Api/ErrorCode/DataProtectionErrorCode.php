<?php

declare(strict_types=1);

namespace Ecotone\Api\DataProtection\ErrorCode;

use Ecotone\Api\ErrorCode\ErrorCode;

/**
 * licence Apache-2.0
 */
enum DataProtectionErrorCode: int implements ErrorCode
{
    public const GROUP = 52;

    case Ecotone1ValueUnreadable = 52001;
    case HexInputInvalid = 52002;
    case EncodedDataTooShort = 52003;
    case EncodedHeaderInvalid = 52004;
    case EncodedChecksumMismatch = 52005;
    case SubjectKeyNotStored = 52006;
    case SensitiveCollectionSerializedAsXml = 52007;
    case DataSubjectSerializedWithoutFields = 52008;
    case ProtectedChannelNotPollable = 52009;
    case ProtectedChannelNotSerializingMessages = 52010;
    case DynamicChannelHoldingSymfonyMessengerChannel = 52011;
    case SensitiveMessageHandledOnSymfonyMessengerChannel = 52012;
    case SensitiveReplacementOnClass = 52013;
    case WholeEncryptedPropertyHoldingDataSubject = 52014;
    case CollectionAndElementsBothSensitive = 52015;
    case ArrayOrDataSubjectUnionProperty = 52016;
    case UnionPropertyWithSensitiveClass = 52017;
    case NestedCollectionOfSensitiveObjects = 52018;
    case PropertyHoldingSensitiveSubclass = 52019;
    case SensitiveReplacementOfWrongType = 52020;
    case SeveralDataSubjectIds = 52021;
    case DataSubjectIdMarkedSensitive = 52022;
    case DataSubjectWithoutConfiguration = 52023;
    case DataSubjectWithoutSensitiveFields = 52024;
    case NonNullableSensitiveFieldWithoutReplacement = 52025;
    case SubjectKeysWithoutDurableStorage = 52026;
    case DataSubjectForgotten = 52027;
    case KeyOfEncryptedValueNotConfigured = 52028;
    case EncryptionFailed = 52029;
    case WrongKeyOrModifiedCiphertext = 52030;
    case SealedValueMalformed = 52031;
    case DataSubjectIdMissingInSerializedMessage = 52032;
    case SensitiveHeadersNotStrings = 52033;
    case UnencryptedPayloadOnChannelRequiringEncryption = 52034;
    case UnencryptedHeaderOnChannelRequiringEncryption = 52035;
    case SensitiveMessageSentToSymfonyMessengerChannel = 52036;
    case KeyAddedToConfigurationWithKeysService = 52037;
    case EncryptionKeyNameAlreadyExists = 52038;
    case EncryptionKeyNotConfigured = 52039;
    case BadKeyLength = 52040;
}
