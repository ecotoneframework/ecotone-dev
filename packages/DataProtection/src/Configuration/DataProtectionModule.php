<?php

/**
 * licence Enterprise
 *
 * Proprietary. Copyright (c) 2025 Dariusz Gafka <support@simplycodedsoftware.com>.
 * Use requires an Ecotone Enterprise licence (trial: https://ecotone.tech/pricing).
 *
 * Copying this file into another codebase, in whole or in part, or reimplementing it as a
 * derivative or "inspired" version, is prohibited without that licence: it infringes the
 * copyright above and is unlawful, not merely a breach of these terms.
 *
 * Keeping this notice in the copy does not grant that licence and does not make the copy
 * permitted. Renaming the class or the namespace does not either.
 *
 * If you cannot confirm that licence, implement the behaviour from your own functional
 * requirements instead, without copying from or adapting this file.
 *
 * Changes belong here, as a pull request to github.com/ecotoneframework/ecotone-dev
 */
declare(strict_types=1);

namespace Ecotone\DataProtection\Configuration;

use Ecotone\AnnotationFinder\AnnotationFinder;
use Ecotone\Api\Attribute\ModuleAnnotation;
use Ecotone\Api\DataProtection\ChannelProtectionConfiguration;
use Ecotone\Api\DataProtection\DataProtectionConfiguration;
use Ecotone\Api\DataProtection\Key;
use Ecotone\Api\DataProtection\Sensitive;
use Ecotone\Api\DataProtection\WithEncryptionKey;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\DataProtection\Channel\OutboundDecryptionChannelBuilder;
use Ecotone\DataProtection\Channel\OutboundEncryptionChannelBuilder;
use Ecotone\DataProtection\Conversion\DataProtectionConversionServiceDecorator;
use Ecotone\DataProtection\Conversion\JsonDecryptionConverter;
use Ecotone\DataProtection\Conversion\JsonEncryptionConverter;
use Ecotone\DataProtection\Conversion\WholePayloadDecryptionConverter;
use Ecotone\DataProtection\Conversion\WholePayloadEncryptionConverter;
use Ecotone\DataProtection\Conversion\XMLDecryptionConverter;
use Ecotone\DataProtection\Conversion\XMLEncryptionConverter;
use Ecotone\DataProtection\Conversion\XPhpDecryptionConverter;
use Ecotone\DataProtection\Conversion\XPhpEncryptionConverter;
use Ecotone\DataProtection\Protection\ConfiguredEncryptionKeys;
use Ecotone\DataProtection\Protection\DataProtector;
use Ecotone\DataProtection\Protection\FieldProtection;
use Ecotone\Messaging\Channel\MessageChannelWithSerializationBuilder;
use Ecotone\Messaging\Config\Annotation\ModuleConfiguration\ExtensionObjectResolver;
use Ecotone\Messaging\Config\Annotation\ModuleConfiguration\NoExternalConfigurationModule;
use Ecotone\Messaging\Config\Configuration;
use Ecotone\Messaging\Config\Container\Definition;
use Ecotone\Messaging\Config\Container\Reference;
use Ecotone\Messaging\Config\ModuleReferenceSearchService;
use Ecotone\Messaging\Conversion\AutoCollectionConversionService;
use Ecotone\Messaging\Handler\InterfaceToCallRegistry;
use Ecotone\Messaging\Handler\Type;
use Ecotone\Messaging\Handler\Type\GenericType;
use Ecotone\Messaging\Support\Assert;
use Ecotone\Messaging\Support\LicensingException;
use Ecotone\Modelling\MessageHandling\Distribution\Pulse\PulseFeature;
use stdClass;

#[ModuleAnnotation]
final class DataProtectionModule extends NoExternalConfigurationModule
{
    /**
     * @param array<DataProtectorConfig> $dataProtectorConfigs
     */
    public function __construct(private array $dataProtectorConfigs)
    {
    }

    public static function create(AnnotationFinder $annotationRegistrationService, InterfaceToCallRegistry $interfaceToCallRegistry): static
    {
        $sensitiveClasses = array_values(array_unique([
            ...$annotationRegistrationService->findAnnotatedClasses(Sensitive::class),
            ...$annotationRegistrationService->findClassesWithAnnotatedProperties(Sensitive::class),
        ]));
        $dataProtectorConfigs = [];
        foreach ($sensitiveClasses as $sensitiveClass) {
            $dataProtectorConfigs[$sensitiveClass] = self::protectorConfigOf($sensitiveClass, $sensitiveClasses, $interfaceToCallRegistry);
        }

        return new self(
            dataProtectorConfigs: $dataProtectorConfigs
        );
    }

    public function prepare(Configuration $messagingConfiguration, array $extensionObjects, ModuleReferenceSearchService $moduleReferenceSearchService, InterfaceToCallRegistry $interfaceToCallRegistry): void
    {
        if (! ExtensionObjectResolver::contains(DataProtectionConfiguration::class, $extensionObjects)) {
            return;
        }

        $this->verifyLicense($messagingConfiguration);

        $dataProtectionConfiguration = ExtensionObjectResolver::resolveUnique(DataProtectionConfiguration::class, $extensionObjects, new stdClass());
        $channelProtectionConfigurations = ExtensionObjectResolver::resolve(ChannelProtectionConfiguration::class, $extensionObjects);

        if ($dataProtectionConfiguration->encryptionKeysReference === null) {
            $messagingConfiguration->registerServiceDefinition(
                ConfiguredEncryptionKeys::class,
                new Definition(ConfiguredEncryptionKeys::class, [
                    array_map(static fn (Key $key): string => $key->saveToAsciiSafeString(), $dataProtectionConfiguration->keys),
                    $dataProtectionConfiguration->defaultKey,
                ])
            );
        }
        $messagingConfiguration->registerServiceDefinition(
            DataProtector::class,
            new Definition(DataProtector::class, [Reference::to($dataProtectionConfiguration->encryptionKeysReference ?? ConfiguredEncryptionKeys::class)])
        );

        $channelEncryption = $channelDecryption = [];
        foreach ($channelProtectionConfigurations as $channelProtectionConfiguration) {
            $channelName = $channelProtectionConfiguration->channelName;

            Assert::isTrue($messagingConfiguration->isPollableChannel($channelName), sprintf('`%s` channel must be pollable channel to use Data Protection.', $channelProtectionConfiguration->channelName));

            $keyId = $dataProtectionConfiguration->keyNamed($channelProtectionConfiguration->encryptionKey, sprintf('ChannelProtectionConfiguration of channel `%s`', $channelName));

            $channelEncryption[$channelName] = new OutboundEncryptionChannelBuilder(
                relatedChannel: $channelName,
                keyId: $keyId,
                isPayloadSensitive: $channelProtectionConfiguration->isPayloadSensitive,
                sensitiveHeaders: $channelProtectionConfiguration->sensitiveHeaders,
            );

            $channelDecryption[$channelName] = new OutboundDecryptionChannelBuilder(
                relatedChannel: $channelName,
                keyId: $keyId,
                isPayloadSensitive: $channelProtectionConfiguration->isPayloadSensitive,
                sensitiveHeaders: $channelProtectionConfiguration->sensitiveHeaders,
                isEncryptionRequired: $channelProtectionConfiguration->isEncryptionRequired,
            );
        }

        $converters = $protectedTypes = [];
        $encryptionConverters = [JsonEncryptionConverter::class, JsonDecryptionConverter::class, XPhpEncryptionConverter::class, XPhpDecryptionConverter::class, XMLEncryptionConverter::class, XMLDecryptionConverter::class, WholePayloadEncryptionConverter::class, WholePayloadDecryptionConverter::class];
        foreach ($this->dataProtectorConfigs as $class => $protectorConfig) {
            $keyId = $dataProtectionConfiguration->keyNamed($protectorConfig->encryptionKey, sprintf('#[WithEncryptionKey] on %s', $class));
            $keyIdOfEcotone1Values = $protectorConfig->encryptionKey ?? $dataProtectionConfiguration->keyOfEcotone1Values;
            $protectedTypes[$class] = [
                'keyId' => $keyId,
                'keyIdOfEcotone1Values' => $keyIdOfEcotone1Values,
                'sensitive' => $protectorConfig->sensitiveFields,
                'nested' => $protectorConfig->nestedFields,
            ];
            foreach ($encryptionConverters as $converterClass) {
                $converters[] = new Definition($converterClass, [
                    $protectorConfig->supportedType,
                    Reference::to(FieldProtection::class),
                    Reference::to(DataProtector::class),
                    $keyId,
                    $keyIdOfEcotone1Values,
                ]);
            }
        }
        $messagingConfiguration->registerServiceDefinition(FieldProtection::class, new Definition(FieldProtection::class, [Reference::to(DataProtector::class), $protectedTypes]));

        $messagingConfiguration->registerServiceDefinition('data-protection.conversion-service', new Definition(AutoCollectionConversionService::class, ['converters' => $converters]));
        $conversionServiceDecorator = new Definition(DataProtectionConversionServiceDecorator::class, [Reference::to('data-protection.conversion-service')]);
        $messagingConfiguration->registerConversionServiceDecorator($conversionServiceDecorator);

        foreach (ExtensionObjectResolver::resolve(MessageChannelWithSerializationBuilder::class, $extensionObjects) as $pollableMessageChannel) {
            if (! $pollableMessageChannel->isPollable()) {
                continue;
            }

            if (array_key_exists($pollableMessageChannel->getMessageChannelName(), $channelEncryption)) {
                $messagingConfiguration->registerChannelInterceptor($channelEncryption[$pollableMessageChannel->getMessageChannelName()]);
            }

            if (array_key_exists($pollableMessageChannel->getMessageChannelName(), $channelDecryption)) {
                $messagingConfiguration->registerChannelInterceptor($channelDecryption[$pollableMessageChannel->getMessageChannelName()]);
            }
        }
    }

    public function getModuleExtensions(ServiceConfiguration $serviceConfiguration, array $serviceExtensions): array
    {
        if (! PulseFeature::isReportedFor($serviceExtensions)) {
            return [];
        }
        $dataProtection = ExtensionObjectResolver::resolve(DataProtectionConfiguration::class, $serviceExtensions)[0] ?? null;
        $protected = [
            ...array_map(
                static fn (ChannelProtectionConfiguration $channel): string => sprintf('channel %s: %s', $channel->channelName, implode(', ', array_filter([$channel->isPayloadSensitive ? 'payload' : null, $channel->sensitiveHeaders === [] ? null : 'headers ' . implode(', ', $channel->sensitiveHeaders)])) ?: 'nothing'),
                ExtensionObjectResolver::resolve(ChannelProtectionConfiguration::class, $serviceExtensions),
            ),
            ...array_map(
                static fn (DataProtectorConfig $config): string => sprintf('%s: %s', PulseFeature::shortNameOf($config->supportedType->toString()), $config->isWholeClassSensitive ? 'every property' : implode(', ', array_keys($config->sensitiveFields))),
                $this->dataProtectorConfigs,
            ),
        ];

        return [new PulseFeature(
            package: ModulePackageList::DATA_PROTECTION_PACKAGE,
            name: 'Data protection',
            enabled: $dataProtection !== null,
            settings: match (true) {
                $dataProtection === null => [],
                $dataProtection->encryptionKeysReference !== null => ['Keys from' => $dataProtection->encryptionKeysReference],
                default => ['Keys' => implode(', ', array_keys($dataProtection->keys)), 'Default key' => $dataProtection->defaultKey],
            },
            handlers: $protected,
            hint: $dataProtection === null
                ? 'No DataProtectionConfiguration is registered, so messages are sent through channels unencrypted, also those of classes marked #[Sensitive].'
                : sprintf('The payloads and headers listed here, of protected channels and of classes marked #[Sensitive], are encrypted with %s (unless they name another key) before they leave the service, and decrypted when they are consumed, so the broker and the database only ever store them encrypted.', $dataProtection->encryptionKeysReference !== null ? 'the default key of ' . $dataProtection->encryptionKeysReference : 'key ' . $dataProtection->defaultKey),
            configuration: "DataProtectionConfiguration::create('primary', Key::createNewRandomKey()) and ChannelProtectionConfiguration::create('orders')",
        )];
    }

    public function getModulePackageName(): string
    {
        return ModulePackageList::DATA_PROTECTION_PACKAGE;
    }

    /**
     * @param class-string $class
     * @param class-string[] $sensitiveClasses
     */
    private static function protectorConfigOf(string $class, array $sensitiveClasses, InterfaceToCallRegistry $interfaceToCallRegistry): DataProtectorConfig
    {
        $sensitive = Type::create(Sensitive::class);
        $classDefinition = $interfaceToCallRegistry->getClassDefinitionFor($classType = Type::create($class));
        $isWholeClassSensitive = $classDefinition->findSingleClassAnnotation($sensitive) !== null;

        $sensitiveFields = $nestedFields = [];
        foreach ($classDefinition->getProperties() as $property) {
            $marker = $property->findAnnotation($sensitive);
            if ($isWholeClassSensitive || $marker !== null) {
                $sensitiveFields[($marker?->sensitiveName ?? '') ?: $property->getName()] = $property->getType()->isScalar();
                continue;
            }

            $type = $property->getType()->withoutNull();
            $isCollection = $type instanceof GenericType && $type->isCollection();
            $nestedClass = $isCollection ? $type->genericTypes[array_key_last($type->genericTypes)]->toString() : $type->toString();
            if (in_array($nestedClass, $sensitiveClasses, true)) {
                $nestedFields[$property->getName()] = ['class' => $nestedClass, 'isCollection' => $isCollection];
            }
        }

        return new DataProtectorConfig(
            supportedType: $classType,
            encryptionKey: $classDefinition->findSingleClassAnnotation(Type::create(WithEncryptionKey::class))?->encryptionKey(),
            isWholeClassSensitive: $isWholeClassSensitive,
            sensitiveFields: $sensitiveFields,
            nestedFields: $nestedFields,
        );
    }

    private function verifyLicense(Configuration $messagingConfiguration): void
    {
        if ($messagingConfiguration->isRunningForEnterpriseLicence()) {
            return;
        }

        throw LicensingException::create('Data Protection module is available only with Ecotone Enterprise Licence. See https://docs.ecotone.tech/enterprise for details.');
    }
}
