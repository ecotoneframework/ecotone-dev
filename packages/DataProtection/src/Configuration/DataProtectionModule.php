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
use Ecotone\Api\JMSConverter\JMSConverterConfiguration;
use Ecotone\DataProtection\Channel\OutboundDecryptionChannelBuilder;
use Ecotone\DataProtection\Channel\OutboundEncryptionChannelBuilder;
use Ecotone\DataProtection\Conversion\DataProtectionConversionServiceDecorator;
use Ecotone\DataProtection\Conversion\JsonDecryptionConverter;
use Ecotone\DataProtection\Conversion\JsonEncryptionConverter;
use Ecotone\DataProtection\Conversion\XMLDecryptionConverter;
use Ecotone\DataProtection\Conversion\XMLEncryptionConverter;
use Ecotone\DataProtection\Conversion\XPhpDecryptionConverter;
use Ecotone\DataProtection\Conversion\XPhpEncryptionConverter;
use Ecotone\DataProtection\Protection\ConfiguredEncryptionKeys;
use Ecotone\DataProtection\Protection\DataProtector;
use Ecotone\Messaging\Channel\MessageChannelWithSerializationBuilder;
use Ecotone\Messaging\Config\Annotation\ModuleConfiguration\ExtensionObjectResolver;
use Ecotone\Messaging\Config\Annotation\ModuleConfiguration\NoExternalConfigurationModule;
use Ecotone\Messaging\Config\Configuration;
use Ecotone\Messaging\Config\ConfigurationException;
use Ecotone\Messaging\Config\Container\Definition;
use Ecotone\Messaging\Config\Container\Reference;
use Ecotone\Messaging\Config\ModuleReferenceSearchService;
use Ecotone\Messaging\Conversion\AutoCollectionConversionService;
use Ecotone\Messaging\Handler\ClassPropertyDefinition;
use Ecotone\Messaging\Handler\InterfaceToCallRegistry;
use Ecotone\Messaging\Handler\Type;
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
        $dataProtectorConfigs = self::resolveProtectorConfigsFromAnnotatedClasses([], $annotationRegistrationService->findAnnotatedClasses(Sensitive::class), $interfaceToCallRegistry);
        $dataProtectorConfigs = self::resolveProtectorConfigsFromAnnotatedClasses($dataProtectorConfigs, $annotationRegistrationService->findClassesWithAnnotatedProperties(Sensitive::class), $interfaceToCallRegistry);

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

        Assert::isTrue(ExtensionObjectResolver::contains(JMSConverterConfiguration::class, $extensionObjects), sprintf('%s package require %s package to be enabled. Did you forget to define %s?', ModulePackageList::DATA_PROTECTION_PACKAGE, ModulePackageList::JMS_CONVERTER_PACKAGE, JMSConverterConfiguration::class));

        $dataProtectionConfiguration = ExtensionObjectResolver::resolveUnique(DataProtectionConfiguration::class, $extensionObjects, new stdClass());
        $channelProtectionConfigurations = ExtensionObjectResolver::resolve(ChannelProtectionConfiguration::class, $extensionObjects);

        $messagingConfiguration->registerServiceDefinition(
            ConfiguredEncryptionKeys::class,
            new Definition(ConfiguredEncryptionKeys::class, [
                array_map(static fn (Key $key): string => $key->saveToAsciiSafeString(), $dataProtectionConfiguration->keys),
                $dataProtectionConfiguration->defaultKey,
            ])
        );
        $messagingConfiguration->registerServiceDefinition(DataProtector::class, new Definition(DataProtector::class, [Reference::to(ConfiguredEncryptionKeys::class)]));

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

        $converters = [];
        $encryptionConverters = [JsonEncryptionConverter::class, JsonDecryptionConverter::class, XPhpEncryptionConverter::class, XPhpDecryptionConverter::class, XMLEncryptionConverter::class, XMLDecryptionConverter::class];
        foreach ($this->dataProtectorConfigs as $protectorConfig) {
            foreach ($encryptionConverters as $converterClass) {
                $converters[] = new Definition(
                    $converterClass,
                    [
                        $protectorConfig->supportedType,
                        Reference::to(DataProtector::class),
                        $dataProtectionConfiguration->keyNamed($protectorConfig->encryptionKey, sprintf('#[WithEncryptionKey] on %s', $protectorConfig->supportedType->toString())),
                        $protectorConfig->encryptionKey === null ? $dataProtectionConfiguration->keyOfEcotone1Values : $protectorConfig->encryptionKey,
                        $protectorConfig->sensitiveProperties,
                        $protectorConfig->scalarProperties,
                        $protectorConfig->sensitivePropertyNames,
                    ]
                );
            }
        }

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
                static fn (DataProtectorConfig $config): string => sprintf('%s: %s', PulseFeature::shortNameOf($config->supportedType->toString()), $config->sensitiveProperties === [] ? 'every property' : implode(', ', $config->sensitiveProperties)),
                $this->dataProtectorConfigs,
            ),
        ];

        return [new PulseFeature(
            package: ModulePackageList::DATA_PROTECTION_PACKAGE,
            name: 'Data protection',
            enabled: $dataProtection !== null,
            settings: $dataProtection === null ? [] : ['Keys' => implode(', ', array_keys($dataProtection->keys)), 'Default key' => $dataProtection->defaultKey],
            handlers: $protected,
            hint: $dataProtection === null
                ? 'No DataProtectionConfiguration is registered, so messages are sent through channels unencrypted, also those of classes marked #[Sensitive].'
                : sprintf('The payloads and headers listed here, of protected channels and of classes marked #[Sensitive], are encrypted with key %s (unless they name another) before they leave the service, and decrypted when they are consumed, so the broker and the database only ever store them encrypted.', $dataProtection->defaultKey),
            configuration: "DataProtectionConfiguration::create('primary', Key::createNewRandomKey()) and ChannelProtectionConfiguration::create('orders')",
        )];
    }

    public function getModulePackageName(): string
    {
        return ModulePackageList::DATA_PROTECTION_PACKAGE;
    }

    private static function resolveProtectorConfigsFromAnnotatedClasses(array $dataProtectorConfigs, array $sensitiveMessages, InterfaceToCallRegistry $interfaceToCallRegistry): array
    {
        foreach ($sensitiveMessages as $message) {
            if (array_key_exists($message, $dataProtectorConfigs)) {
                continue;
            }

            $classDefinition = $interfaceToCallRegistry->getClassDefinitionFor($messageType = Type::create($message));
            $isClassSensitive = $classDefinition->findSingleClassAnnotation(Type::create(Sensitive::class)) !== null;
            $encryptionKey = $classDefinition->findSingleClassAnnotation(Type::create(WithEncryptionKey::class))?->encryptionKey();

            $propertiesToProtect = $classDefinition->getPropertiesWithAnnotation(Type::create(Sensitive::class));
            if ($propertiesToProtect !== [] && $isClassSensitive) {
                throw ConfigurationException::create('#[Sensitive] attribute can be used only on class level, not on property level.');
            }

            if ($propertiesToProtect === []) {
                $propertiesToProtect = $classDefinition->getProperties();
            }

            $scalarProperties = array_values(array_filter($propertiesToProtect, static fn (ClassPropertyDefinition $property): bool => $property->getType()->isScalar()));

            $nameMapper = static fn (ClassPropertyDefinition $property): string => $property->getName();
            $sensitiveNameMapper = static function (ClassPropertyDefinition $property): string {
                $name = $property->findAnnotation(Type::create(Sensitive::class))?->sensitiveName ?? '';

                return $name ?: $property->getName();
            };

            $sensitiveProperties = array_map($nameMapper, $propertiesToProtect);
            $scalarProperties = array_map($nameMapper, $scalarProperties);
            $sensitivePropertyNames = array_combine($sensitiveProperties, array_map($sensitiveNameMapper, $propertiesToProtect));

            $dataProtectorConfigs[$message] = new DataProtectorConfig(supportedType: $messageType, encryptionKey: $encryptionKey, sensitiveProperties: $sensitiveProperties, scalarProperties: $scalarProperties, sensitivePropertyNames: $sensitivePropertyNames);
        }

        return $dataProtectorConfigs;
    }

    private function verifyLicense(Configuration $messagingConfiguration): void
    {
        if ($messagingConfiguration->isRunningForEnterpriseLicence()) {
            return;
        }

        throw LicensingException::create('Data Protection module is available only with Ecotone Enterprise Licence. See https://docs.ecotone.tech/enterprise for details.');
    }
}
