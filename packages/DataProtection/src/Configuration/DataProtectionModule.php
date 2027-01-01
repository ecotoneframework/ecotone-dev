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
use Ecotone\Api\Attribute\Apply;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\ModuleAnnotation;
use Ecotone\Api\DataProtection\ChannelProtectionConfiguration;
use Ecotone\Api\DataProtection\DataProtectionConfiguration;
use Ecotone\Api\DataProtection\DataSubjectId;
use Ecotone\Api\DataProtection\DataSubjects;
use Ecotone\Api\DataProtection\EncryptionKeys;
use Ecotone\Api\DataProtection\ErrorCode\DataProtectionErrorCode;
use Ecotone\Api\DataProtection\Key;
use Ecotone\Api\DataProtection\Sensitive;
use Ecotone\Api\DataProtection\WithEncryptionKey;
use Ecotone\Api\ErrorCode\LicenceErrorCode;
use Ecotone\Api\ExtensionObject\CombinedMessageChannel;
use Ecotone\Api\ExtensionObject\DynamicMessageChannelBuilder;
use Ecotone\Api\ExtensionObject\MessageChannelBuilder;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\DataProtection\Channel\OutboundDecryptionChannelBuilder;
use Ecotone\DataProtection\Channel\OutboundEncryptionChannelBuilder;
use Ecotone\DataProtection\Channel\ProtectedMessagesRefusingChannelBuilder;
use Ecotone\DataProtection\Conversion\DataProtectionConversionServiceDecorator;
use Ecotone\DataProtection\Conversion\JsonDecryptionConverter;
use Ecotone\DataProtection\Conversion\JsonEncryptionConverter;
use Ecotone\DataProtection\Conversion\RedactingConversionService;
use Ecotone\DataProtection\Conversion\WholePayloadDecryptionConverter;
use Ecotone\DataProtection\Conversion\WholePayloadEncryptionConverter;
use Ecotone\DataProtection\Conversion\XMLDecryptionConverter;
use Ecotone\DataProtection\Conversion\XMLEncryptionConverter;
use Ecotone\DataProtection\Conversion\XPhpDecryptionConverter;
use Ecotone\DataProtection\Conversion\XPhpEncryptionConverter;
use Ecotone\DataProtection\Protection\ConfiguredEncryptionKeys;
use Ecotone\DataProtection\Protection\DataProtector;
use Ecotone\DataProtection\Protection\EncryptedValues;
use Ecotone\DataProtection\Protection\EncryptedValuesWithoutKeys;
use Ecotone\DataProtection\Protection\FieldProtection;
use Ecotone\DataProtection\Subject\InMemorySubjectKeyStore;
use Ecotone\DataProtection\Subject\SubjectKeys;
use Ecotone\Messaging\Attribute\IdentifiedAnnotation;
use Ecotone\Messaging\Channel\MessageChannelWithSerializationBuilder;
use Ecotone\Messaging\Config\Annotation\ModuleConfiguration\ConsoleCommandModule;
use Ecotone\Messaging\Config\Annotation\ModuleConfiguration\ExtensionObjectResolver;
use Ecotone\Messaging\Config\Annotation\ModuleConfiguration\NoExternalConfigurationModule;
use Ecotone\Messaging\Config\Configuration;
use Ecotone\Messaging\Config\ConfigurationException;
use Ecotone\Messaging\Config\Container\Definition;
use Ecotone\Messaging\Config\Container\InterfaceToCallReference;
use Ecotone\Messaging\Config\Container\Reference;
use Ecotone\Messaging\Config\ModuleReferenceSearchService;
use Ecotone\Messaging\Conversion\AutoCollectionConversionService;
use Ecotone\Messaging\DataProtection\ProtectedValues;
use Ecotone\Messaging\DataProtection\SubjectKeyStore;
use Ecotone\Messaging\DataProtection\SubjectKeyStoreRegistration;
use Ecotone\Messaging\Handler\ClassPropertyDefinition;
use Ecotone\Messaging\Handler\InterfaceToCallRegistry;
use Ecotone\Messaging\Handler\Logger\LoggedPayloadConversionRegistration;
use Ecotone\Messaging\Handler\Type;
use Ecotone\Messaging\Handler\Type\GenericType;
use Ecotone\Messaging\Handler\Type\TypeContext;
use Ecotone\Messaging\Handler\TypeResolver;
use Ecotone\Messaging\Support\Assert;
use Ecotone\Messaging\Support\LicensingException;
use Ecotone\Modelling\MessageHandling\Distribution\Pulse\PulseFeature;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionProperty;
use ReflectionUnionType;
use stdClass;
use Traversable;

#[ModuleAnnotation]
final class DataProtectionModule extends NoExternalConfigurationModule
{
    public const FORGET_SUBJECT_COMMAND_NAME = 'ecotone:data-protection:forget-subject';
    private const PROPERTY_TYPE_HINT_AS_ECOTONE_1_READ_IT = '#@var[\s]*([^\n\$\s]*)#';
    private const SYMFONY_MESSENGER_CHANNEL_BUILDER = 'Ecotone\\Api\\Symfony\\SymfonyMessengerMessageChannelBuilder';

    /**
     * @param array<class-string, DataProtectorConfig> $dataProtectorConfigs
     * @param array<class-string, string[]> $channelsOfAsynchronousMessageTypes
     */
    public function __construct(private array $dataProtectorConfigs, private array $channelsOfAsynchronousMessageTypes)
    {
    }

    public static function create(AnnotationFinder $annotationRegistrationService, InterfaceToCallRegistry $interfaceToCallRegistry): static
    {
        $markedClasses = array_values(array_unique([
            ...$annotationRegistrationService->findAnnotatedClasses(Sensitive::class),
            ...$annotationRegistrationService->findClassesWithAnnotatedProperties(Sensitive::class),
            ...$annotationRegistrationService->findClassesWithAnnotatedProperties(DataSubjectId::class),
        ]));
        $channelsOfMessageClasses = self::channelsOfMessageClassesOfHandlers($annotationRegistrationService, $interfaceToCallRegistry);
        $described = [];
        foreach ([...$markedClasses, ...array_filter(array_keys($channelsOfMessageClasses), static fn (string $messageType): bool => Type::create($messageType)->isClassNotInterface())] as $class) {
            $described = self::describedWithTheClassesItHolds(class: $class, interfaceToCallRegistry: $interfaceToCallRegistry, described: $described);
        }
        $protectedClasses = self::classesReachingAMarker($described);
        self::refusePropertiesTypedByAParentOfAProtectedClass($described, $protectedClasses);
        self::refuseSensitivePropertiesHoldingADataSubject($described);

        return new self(
            dataProtectorConfigs: array_combine(
                $protectedClasses,
                array_map(static fn (string $class): DataProtectorConfig => self::protectorConfigOf(class: $class, described: $described, protectedClasses: $protectedClasses), $protectedClasses),
            ),
            channelsOfAsynchronousMessageTypes: array_filter($channelsOfMessageClasses),
        );
    }

    public function prepare(Configuration $messagingConfiguration, array $extensionObjects, ModuleReferenceSearchService $moduleReferenceSearchService, InterfaceToCallRegistry $interfaceToCallRegistry): void
    {
        if (! ExtensionObjectResolver::contains(DataProtectionConfiguration::class, $extensionObjects)) {
            $this->refuseDataSubjectsWithoutDataProtection();
            $messagingConfiguration->registerServiceDefinition(ProtectedValues::class, new Definition(EncryptedValuesWithoutKeys::class));

            return;
        }
        $this->verifyLicense($messagingConfiguration);
        $dataProtectionConfiguration = ExtensionObjectResolver::resolveUnique(className: DataProtectionConfiguration::class, extensionObjects: $extensionObjects, default: new stdClass());

        $this->registerEncryptionKeys($messagingConfiguration, $dataProtectionConfiguration);
        $this->registerDataSubjects(messagingConfiguration: $messagingConfiguration, dataProtectionConfiguration: $dataProtectionConfiguration, extensionObjects: $extensionObjects);
        $this->registerForgetSubjectCommand($messagingConfiguration, $interfaceToCallRegistry);
        $this->registerFieldProtection($messagingConfiguration, $dataProtectionConfiguration);
        $this->registerChannelProtection(messagingConfiguration: $messagingConfiguration, dataProtectionConfiguration: $dataProtectionConfiguration, extensionObjects: $extensionObjects);
    }

    private function registerEncryptionKeys(Configuration $messagingConfiguration, DataProtectionConfiguration $dataProtectionConfiguration): void
    {
        $dataProtectionConfiguration->keyNamed($dataProtectionConfiguration->backwardCompatibilityKeyFor1x, 'DataProtectionConfiguration::withBackwardCompatibilityKeyFor1x()');
        if ($dataProtectionConfiguration->encryptionKeysReference !== null) {
            $messagingConfiguration->requireReference(
                $dataProtectionConfiguration->encryptionKeysReference,
                sprintf(
                    "DataProtectionConfiguration::createWithKeysFrom('%s') takes the encryption keys from the service `%s`, which is not registered. Register a service implementing %s under that id in your container, or configure the keys with DataProtectionConfiguration::create().",
                    $dataProtectionConfiguration->encryptionKeysReference,
                    $dataProtectionConfiguration->encryptionKeysReference,
                    EncryptionKeys::class,
                ),
            );

            return;
        }

        $messagingConfiguration->registerServiceDefinition(
            ConfiguredEncryptionKeys::class,
            new Definition(ConfiguredEncryptionKeys::class, [
                array_map(static fn (Key $key): string => $key->saveToAsciiSafeString(), $dataProtectionConfiguration->keys),
                $dataProtectionConfiguration->defaultKey,
            ])
        );
    }

    private function registerDataSubjects(Configuration $messagingConfiguration, DataProtectionConfiguration $dataProtectionConfiguration, array $extensionObjects): void
    {
        $encryptionKeys = Reference::to($dataProtectionConfiguration->encryptionKeysReference ?? ConfiguredEncryptionKeys::class);
        $subjectKeyStore = ExtensionObjectResolver::resolveUnique(className: SubjectKeyStoreRegistration::class, extensionObjects: $extensionObjects, default: new SubjectKeyStoreRegistration(InMemorySubjectKeyStore::class));
        $this->refuseDataSubjectsThatCannotBeProtected($subjectKeyStore->serviceReference === InMemorySubjectKeyStore::class && ! $messagingConfiguration->isRunningForTest());

        $messagingConfiguration->registerServiceDefinition(InMemorySubjectKeyStore::class, new Definition(InMemorySubjectKeyStore::class));
        $messagingConfiguration->registerServiceDefinition(SubjectKeyStore::class, Reference::to($subjectKeyStore->serviceReference));
        $messagingConfiguration->registerServiceDefinition(SubjectKeys::class, new Definition(SubjectKeys::class, [Reference::to(SubjectKeyStore::class), $encryptionKeys]));
        $messagingConfiguration->registerServiceDefinition(DataSubjects::class, Reference::to(SubjectKeys::class));
        $messagingConfiguration->registerServiceDefinition(DataProtector::class, new Definition(DataProtector::class, [$encryptionKeys, Reference::to(SubjectKeys::class)]));
        $sensitiveHeaders = array_merge(...array_map(
            static fn (ChannelProtectionConfiguration $channelProtection): array => array_values($channelProtection->sensitiveHeaders),
            ExtensionObjectResolver::resolve(ChannelProtectionConfiguration::class, $extensionObjects),
        ));
        $messagingConfiguration->registerServiceDefinition(
            ProtectedValues::class,
            new Definition(EncryptedValues::class, [Reference::to(DataProtector::class), $dataProtectionConfiguration->backwardCompatibilityKeyFor1x, array_values(array_unique($sensitiveHeaders))])
        );
    }

    private function registerForgetSubjectCommand(Configuration $messagingConfiguration, InterfaceToCallRegistry $interfaceToCallRegistry): void
    {
        [$forgetSubjectHandler, $forgetSubjectCommand] = ConsoleCommandModule::prepareConsoleCommandForReference(
            reference: Reference::to(SubjectKeys::class),
            interfaceToCallReference: new InterfaceToCallReference(SubjectKeys::class, 'forget'),
            commandName: self::FORGET_SUBJECT_COMMAND_NAME,
            interfaceToCallRegistry: $interfaceToCallRegistry,
            description: 'Forgets a data subject: deletes the key their sensitive fields are encrypted with, so those fields read as their replacement',
        );
        $messagingConfiguration->registerMessageHandler($forgetSubjectHandler)->registerConsoleCommand($forgetSubjectCommand);
    }

    private function registerFieldProtection(Configuration $messagingConfiguration, DataProtectionConfiguration $dataProtectionConfiguration): void
    {
        $converters = $protectedTypes = [];
        $encryptionConverters = [JsonEncryptionConverter::class, JsonDecryptionConverter::class, XPhpEncryptionConverter::class, XPhpDecryptionConverter::class, XMLEncryptionConverter::class, XMLDecryptionConverter::class, WholePayloadEncryptionConverter::class, WholePayloadDecryptionConverter::class];
        foreach ($this->dataProtectorConfigs as $class => $protectorConfig) {
            $keyName = $dataProtectionConfiguration->keyNamed($protectorConfig->encryptionKey, sprintf('#[WithEncryptionKey] on %s', $class));
            $backwardCompatibilityKeyFor1x = $protectorConfig->encryptionKey ?? $dataProtectionConfiguration->backwardCompatibilityKeyFor1x;
            $protectedTypes[$class] = [
                'keyName' => $keyName,
                'backwardCompatibilityKeyFor1x' => $backwardCompatibilityKeyFor1x,
                'subjectField' => $protectorConfig->subjectField,
                'sensitive' => $protectorConfig->sensitiveFields,
                'nested' => $protectorConfig->nestedFields,
                'holdsDataSubject' => $this->firstOf(class: $class, find: static fn (DataProtectorConfig $config): ?string => $config->subjectField, visited: []) !== null,
                'collectionOfProtectedObjects' => $this->firstOf(class: $class, find: static fn (DataProtectorConfig $config): ?string => array_key_first(array_filter($config->nestedFields, static fn (array $nested): bool => $nested['isCollection'])), visited: []),
            ];
            foreach ($encryptionConverters as $converterClass) {
                $converters[] = new Definition($converterClass, [
                    $protectorConfig->supportedType,
                    Reference::to(FieldProtection::class),
                    Reference::to(DataProtector::class),
                    $keyName,
                    $backwardCompatibilityKeyFor1x,
                ]);
            }
        }
        $messagingConfiguration->registerServiceDefinition(FieldProtection::class, new Definition(FieldProtection::class, [Reference::to(DataProtector::class), $protectedTypes]));

        $messagingConfiguration->registerServiceDefinition('data-protection.conversion-service', new Definition(AutoCollectionConversionService::class, ['converters' => $converters]));
        $conversionServiceDecorator = new Definition(DataProtectionConversionServiceDecorator::class, [Reference::to('data-protection.conversion-service'), Reference::to(FieldProtection::class)]);
        $messagingConfiguration->registerConversionServiceDecorator($conversionServiceDecorator);
        $messagingConfiguration->registerServiceDefinition(DataProtectionConversionServiceDecorator::class, $conversionServiceDecorator);
        $messagingConfiguration->registerServiceDefinition(RedactingConversionService::class, new Definition(RedactingConversionService::class, [Reference::to(DataProtectionConversionServiceDecorator::class)]));
    }

    private function registerChannelProtection(Configuration $messagingConfiguration, DataProtectionConfiguration $dataProtectionConfiguration, array $extensionObjects): void
    {
        $channelsSerializingTheirMessages = array_map(
            static fn (MessageChannelWithSerializationBuilder $channel): string => $channel->getMessageChannelName(),
            array_filter(ExtensionObjectResolver::resolve(MessageChannelWithSerializationBuilder::class, $extensionObjects), static fn (MessageChannelWithSerializationBuilder $channel): bool => $channel->isPollable()),
        );
        $this->refuseProtectedClassesOnSymfonyMessengerChannels($messagingConfiguration, $extensionObjects);
        foreach (ExtensionObjectResolver::resolve(ChannelProtectionConfiguration::class, $extensionObjects) as $channelProtectionConfiguration) {
            $channelName = $channelProtectionConfiguration->channelName;
            Assert::isTrue($messagingConfiguration->isPollableChannel($channelName), sprintf('`%s` channel must be pollable channel to use Data Protection.', $channelName), code: DataProtectionErrorCode::ProtectedChannelNotPollable);
            if (! in_array($channelName, $channelsSerializingTheirMessages, true)) {
                throw ConfigurationException::create(sprintf(
                    'ChannelProtectionConfiguration protects channel `%s`, which does not serialize its messages itself: a dynamic, coroutine or Symfony Messenger channel hands them on as they are, so it has no serialized payload or header to encrypt. For a dynamic channel protect the channels it sends to. A Symfony Messenger channel leaves serialization to its Symfony transport, where #[Sensitive] and #[DataSubjectId] are not applied either: send what has to be protected through a channel Ecotone serializes, as an in-memory queue, DBAL, AMQP, SQS, Redis, Kafka or Laravel queue channel is.',
                    $channelName,
                ), DataProtectionErrorCode::ProtectedChannelNotSerializingMessages);
            }
            $keyName = $dataProtectionConfiguration->keyNamed($channelProtectionConfiguration->encryptionKey, sprintf('ChannelProtectionConfiguration of channel `%s`', $channelName));

            $messagingConfiguration->registerChannelInterceptor(new OutboundEncryptionChannelBuilder(
                relatedChannel: $channelName,
                keyName: $keyName,
                isPayloadSensitive: $channelProtectionConfiguration->isPayloadSensitive,
                sensitiveHeaders: $channelProtectionConfiguration->sensitiveHeaders,
            ));
            $messagingConfiguration->registerChannelInterceptor(new OutboundDecryptionChannelBuilder(
                relatedChannel: $channelName,
                backwardCompatibilityKeyFor1x: $keyName ?? $dataProtectionConfiguration->backwardCompatibilityKeyFor1x,
                isPayloadSensitive: $channelProtectionConfiguration->isPayloadSensitive,
                sensitiveHeaders: $channelProtectionConfiguration->sensitiveHeaders,
                isEncryptionRequired: $channelProtectionConfiguration->isEncryptionRequired,
            ));
        }
    }

    public function getModuleExtensions(ServiceConfiguration $serviceConfiguration, array $serviceExtensions): array
    {
        $redaction = ExtensionObjectResolver::contains(DataProtectionConfiguration::class, $serviceExtensions) ? [new LoggedPayloadConversionRegistration(RedactingConversionService::class)] : [];
        if (! PulseFeature::isReportedFor($serviceExtensions)) {
            return $redaction;
        }
        $dataProtection = ExtensionObjectResolver::resolve(DataProtectionConfiguration::class, $serviceExtensions)[0] ?? null;
        $protected = [
            ...array_map(
                static fn (ChannelProtectionConfiguration $channel): string => sprintf('channel %s: %s', $channel->channelName, implode(', ', array_filter([$channel->isPayloadSensitive ? 'payload' : null, $channel->sensitiveHeaders === [] ? null : 'headers ' . implode(', ', $channel->sensitiveHeaders)])) ?: 'nothing'),
                ExtensionObjectResolver::resolve(ChannelProtectionConfiguration::class, $serviceExtensions),
            ),
            ...array_map(
                static fn (DataProtectorConfig $config): string => sprintf('%s: %s', PulseFeature::shortNameOf($config->supportedType->toString()), $config->isWholeClassSensitive ? 'every property' : implode(', ', array_keys($config->sensitiveFields))),
                array_filter($this->dataProtectorConfigs, static fn (DataProtectorConfig $config): bool => $config->isWholeClassSensitive || $config->sensitiveFields !== []),
            ),
        ];

        return [...$redaction, new PulseFeature(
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

    private function refuseProtectedClassesOnSymfonyMessengerChannels(Configuration $messagingConfiguration, array $extensionObjects): void
    {
        $channelsReachedThrough = [];
        $symfonyMessengerChannels = [];
        foreach (array_filter($extensionObjects, 'is_object') as $extensionObject) {
            if ($extensionObject instanceof MessageChannelBuilder && self::isASymfonyMessengerChannel($extensionObject)) {
                $symfonyMessengerChannels[] = $extensionObject->getMessageChannelName();
            }
            if ($extensionObject instanceof DynamicMessageChannelBuilder) {
                $channelsReachedThrough[$extensionObject->getMessageChannelName()] = [
                    ...$extensionObject->receivingChannelNames,
                    ...$extensionObject->sendingChannelNames,
                    ...array_map(static fn (MessageChannelBuilder $channel): string => $channel->getMessageChannelName(), $extensionObject->internalMessageChannels),
                ];
                foreach ($extensionObject->internalMessageChannels as $internalChannel) {
                    if (! self::isASymfonyMessengerChannel($internalChannel)) {
                        continue;
                    }
                    if ($internalChannel->getMessageChannelName() === $extensionObject->getMessageChannelName()) {
                        $symfonyMessengerChannels[] = $internalChannel->getMessageChannelName();
                        continue;
                    }
                    if ($this->dataProtectorConfigs !== []) {
                        throw ConfigurationException::create(sprintf(
                            'The dynamic channel `%s` holds the Symfony Messenger channel `%s` as an internal channel, where a message with sensitive fields cannot be refused, and a Symfony Messenger channel stores such a message unencrypted. Register `%s` as a channel of its own in a #[ServiceContext] and name it in the dynamic channel, or give the dynamic channel an internal channel Ecotone serializes, as a DBAL, AMQP, SQS, Redis, Kafka or Laravel queue channel is.',
                            $extensionObject->getMessageChannelName(),
                            $internalChannel->getMessageChannelName(),
                            $internalChannel->getMessageChannelName(),
                        ), DataProtectionErrorCode::DynamicChannelHoldingSymfonyMessengerChannel);
                    }
                }
            }
            if ($extensionObject instanceof CombinedMessageChannel) {
                $channelsReachedThrough[$extensionObject->getReferenceName()] = $extensionObject->combinedChannels;
            }
        }

        foreach (array_unique($symfonyMessengerChannels) as $symfonyMessengerChannel) {
            $messagingConfiguration->registerChannelInterceptor(new ProtectedMessagesRefusingChannelBuilder($symfonyMessengerChannel));
        }

        foreach ($this->channelsOfAsynchronousMessageTypes as $messageType => $channels) {
            $messengerChannels = array_values(array_intersect(self::withTheChannelsTheyLeadTo($channels, $channelsReachedThrough), $symfonyMessengerChannels));
            $protectedClasses = array_values(array_filter(array_keys($this->dataProtectorConfigs), static fn (string $protectedClass): bool => is_a($protectedClass, $messageType, true)));
            if ($messengerChannels !== [] && $protectedClasses !== []) {
                throw ConfigurationException::create(sprintf(
                    '%s has sensitive fields and is handled asynchronously on the Symfony Messenger channel `%s`. A Symfony Messenger channel leaves serialization to its Symfony transport, so those fields would be stored unencrypted there and a data subject could not be forgotten. Handle %s on a channel Ecotone serializes, as a DBAL, AMQP, SQS, Redis, Kafka or Laravel queue channel is.',
                    $protectedClasses[0],
                    $messengerChannels[0],
                    $protectedClasses[0],
                ), DataProtectionErrorCode::SensitiveMessageHandledOnSymfonyMessengerChannel);
            }
        }
    }

    private static function isASymfonyMessengerChannel(MessageChannelBuilder $channel): bool
    {
        return get_class($channel) === self::SYMFONY_MESSENGER_CHANNEL_BUILDER;
    }

    /**
     * @param string[] $channels
     * @param array<string, string[]> $channelsReachedThrough
     * @return string[]
     */
    private static function withTheChannelsTheyLeadTo(array $channels, array $channelsReachedThrough): array
    {
        $reached = [];
        while ($channels !== []) {
            $channel = array_pop($channels);
            if (in_array($channel, $reached, true)) {
                continue;
            }
            $reached[] = $channel;
            $channels = [...$channels, ...($channelsReachedThrough[$channel] ?? [])];
        }

        return $reached;
    }

    /**
     * @return array<class-string, string[]>
     */
    private static function channelsOfMessageClassesOfHandlers(AnnotationFinder $annotationFinder, InterfaceToCallRegistry $interfaceToCallRegistry): array
    {
        $channelsOfMessageClasses = [];
        foreach ([IdentifiedAnnotation::class, Apply::class] as $handlerAttribute) {
            foreach ($annotationFinder->findAnnotatedMethods($handlerAttribute) as $handler) {
                $method = $interfaceToCallRegistry->getFor($handler->getClassName(), $handler->getMethodName());
                if (! $method->hasFirstParameter()) {
                    continue;
                }
                $channels = array_merge([], ...array_map(static fn (Asynchronous $asynchronous): array => $asynchronous->getChannelName(), $handler->hasAnnotation(Asynchronous::class) ? $handler->getAnnotationsByImportanceOrder(Asynchronous::class) : []));
                $messageType = $method->getFirstParameter()->getTypeDescriptor()->withoutNull();
                foreach ($messageType->isUnionType() ? $messageType->getUnionTypes() : [$messageType] as $type) {
                    if (! $type instanceof GenericType && $type->isClassOrInterface()) {
                        $channelsOfMessageClasses[$type->toString()] = array_values(array_unique([...($channelsOfMessageClasses[$type->toString()] ?? []), ...$channels]));
                    }
                }
            }
        }

        return $channelsOfMessageClasses;
    }

    /**
     * @param class-string $class
     * @param array<class-string, array<string, mixed>> $described
     * @return array<class-string, array<string, mixed>>
     */
    private static function describedWithTheClassesItHolds(string $class, InterfaceToCallRegistry $interfaceToCallRegistry, array $described): array
    {
        $toDescribe = [$class];
        while ($toDescribe !== []) {
            $next = array_pop($toDescribe);
            if (array_key_exists($next, $described)) {
                continue;
            }
            $described[$next] = self::describe($next, $interfaceToCallRegistry);
            foreach ([...$described[$next]['held'], ...$described[$next]['sensitiveHeld']] as $held) {
                $toDescribe = [...$toDescribe, ...$held['classes']];
            }
        }

        return $described;
    }

    /**
     * @param array<class-string, array<string, mixed>> $described
     * @return class-string[]
     */
    private static function classesReachingAMarker(array $described): array
    {
        $protected = array_keys(array_filter($described, static fn (array $class): bool => $class['isMarked']));
        do {
            $found = array_keys(array_filter(
                $described,
                static fn (array $class, string $name): bool => ! in_array($name, $protected, true)
                    && array_filter($class['held'], static fn (array $held): bool => array_intersect($held['classes'], $protected) !== []) !== [],
                ARRAY_FILTER_USE_BOTH,
            ));
            $protected = [...$protected, ...$found];
        } while ($found !== []);

        return $protected;
    }

    /**
     * @param class-string $class
     * @return array<string, mixed>
     */
    private static function describe(string $class, InterfaceToCallRegistry $interfaceToCallRegistry): array
    {
        $sensitive = Type::create(Sensitive::class);
        $dataSubjectId = Type::create(DataSubjectId::class);
        $classDefinition = $interfaceToCallRegistry->getClassDefinitionFor($classType = Type::create($class));
        $classMarker = $classDefinition->findSingleClassAnnotation($sensitive);
        if ($classMarker?->replacement !== null) {
            throw ConfigurationException::create(sprintf(
                '%s is marked #[Sensitive(replacement: ...)] as a whole class, where a replacement has no field to stand in for. Put #[Sensitive(replacement: ...)] on the properties that need one, and keep #[Sensitive] without a replacement on the class.',
                $class,
            ), DataProtectionErrorCode::SensitiveReplacementOnClass);
        }

        $subjectField = null;
        $sensitiveFields = $held = $sensitiveHeld = $fieldsWithoutValueOnceForgotten = $scalarSensitiveProperties = [];
        foreach ($classDefinition->getProperties() as $property) {
            $marker = $property->findAnnotation($sensitive);
            if ($property->hasAnnotation($dataSubjectId)) {
                self::refuseSecondOrSensitiveDataSubjectId(class: $class, property: $property->getName(), subjectFieldSoFar: $subjectField, isAlsoSensitive: $marker !== null);
                $subjectField = $property->getName();
                continue;
            }
            if ($classMarker !== null || $marker !== null) {
                $isScalar = $property->getType()->isScalar();
                if ($isScalar && $marker?->replacement !== null) {
                    self::refuseReplacementOfAnotherType(class: $class, property: $property, replacement: $marker->replacement);
                }
                $sensitiveFields[($marker?->sensitiveName ?? '') ?: $property->getName()] = ['isScalar' => $isScalar, 'replacement' => $marker?->replacement];
                if (self::wasAScalarForEcotone1($class, $property->getName())) {
                    $scalarSensitiveProperties[] = $property->getName();
                }
                if ($marker?->replacement === null && ! $property->isNullable()) {
                    $fieldsWithoutValueOnceForgotten[] = $property->getName();
                }
                $sensitiveHeld = [...$sensitiveHeld, ...self::whatAPropertyCanHold($property)];
                continue;
            }

            $held = [...$held, ...self::whatAPropertyCanHold($property)];
        }
        foreach ($sensitiveFields as $field => $sensitiveField) {
            $sensitiveFields[$field]['isStoredAsIsByEcotone1'] = in_array($field, $scalarSensitiveProperties, true);
        }

        return [
            'type' => $classType,
            'encryptionKey' => $classDefinition->findSingleClassAnnotation(Type::create(WithEncryptionKey::class))?->encryptionKey(),
            'isWholeClassSensitive' => $classMarker !== null,
            'isMarked' => $classMarker !== null || $subjectField !== null || $sensitiveFields !== [],
            'subjectField' => $subjectField,
            'sensitiveFields' => $sensitiveFields,
            'fieldsWithoutValueOnceForgotten' => $fieldsWithoutValueOnceForgotten,
            'held' => $held,
            'sensitiveHeld' => $sensitiveHeld,
        ];
    }

    private static function wasAScalarForEcotone1(string $class, string $property): bool
    {
        [$reflection, $context] = self::reflectionAndTypeContextOf($class, $property);
        $nativeType = $reflection->getType();
        preg_match(self::PROPERTY_TYPE_HINT_AS_ECOTONE_1_READ_IT, (string) $reflection->getDocComment(), $typeHint);

        return Type::createWithDocBlock(
            match (true) {
                $nativeType instanceof ReflectionUnionType => implode('|', array_map(strval(...), $nativeType->getTypes())),
                $nativeType instanceof ReflectionNamedType => $nativeType->getName(),
                default => '',
            },
            $typeHint[1] ?? null,
            $context,
        )->isScalar();
    }

    /**
     * @return array{ReflectionProperty, TypeContext}
     */
    private static function reflectionAndTypeContextOf(string $class, string $property): array
    {
        $declaringClass = new ReflectionClass($class);
        while (! $declaringClass->hasProperty($property) && $declaringClass->getParentClass() !== false) {
            $declaringClass = $declaringClass->getParentClass();
        }
        $contextClass = new ReflectionClass($class);
        while (($trait = array_values(array_filter($contextClass->getTraits(), static fn (ReflectionClass $trait): bool => $trait->hasProperty($property)))[0] ?? null) !== null) {
            $contextClass = $trait;
        }

        return [
            $declaringClass->getProperty($property),
            TypeResolver::create()->getTypeContext(thisClass: $contextClass, analyzedClass: $contextClass, declaringClass: $declaringClass),
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function whatAPropertyCanHold(ClassPropertyDefinition $property): array
    {
        $found = self::classesIn($property->getType()->withoutNull(), 0);
        if ($found === []) {
            return [];
        }
        $namesOf = static fn (array $classes): array => array_values(array_unique(array_column($classes, 'type')));
        $onlyClasses = static fn (array $types): array => array_values(array_filter($types, static fn (string $type): bool => Type::create($type)->isClassNotInterface()));

        return [$property->getName() => [
            'found' => $found,
            'resolvedType' => $property->getType()->withoutNull(),
            'classes' => $onlyClasses($namesOf($found)),
            'declaredTypes' => $namesOf($found),
            'type' => $property->getType()->toString(),
        ]];
    }

    private static function canAlsoHoldAnArray(Type $type): bool
    {
        if ($type->isUnionType()) {
            $members = $type->getUnionTypes();
            $holdingAClass = array_filter($members, static fn (Type $member): bool => self::classesIn($member, 0) !== []);
            $arrays = array_filter($members, static fn (Type $member): bool => self::classesIn($member, 0) === [] && ($member->isIterable() || ($member instanceof GenericType && $member->type->isIterable())));

            return ($holdingAClass !== [] && $arrays !== []) || array_filter($holdingAClass, static fn (Type $member): bool => self::canAlsoHoldAnArray($member)) !== [];
        }
        if (! $type instanceof GenericType || count($type->genericTypes) > 2) {
            return false;
        }
        if ($type->type->isClassOrInterface() && ! is_a($type->type->toString(), Traversable::class, true)) {
            return false;
        }

        return self::canAlsoHoldAnArray($type->genericTypes[array_key_last($type->genericTypes)]);
    }

    private static function isOneOfSeveralClasses(Type $type, string $protectedClass): bool
    {
        if ($type->isUnionType()) {
            $membersHoldingAClass = array_filter($type->getUnionTypes(), static fn (Type $member): bool => self::classesIn($member, 0) !== []);
            if (count($membersHoldingAClass) > 1 && in_array($protectedClass, array_column(self::classesIn($type, 0), 'type'), true)) {
                return true;
            }

            return array_filter($membersHoldingAClass, static fn (Type $member): bool => self::isOneOfSeveralClasses($member, $protectedClass)) !== [];
        }
        if (! $type instanceof GenericType || $type->type->toString() === $protectedClass || count($type->genericTypes) > 2) {
            return false;
        }
        if ($type->type->isClassOrInterface() && ! is_a($type->type->toString(), Traversable::class, true)) {
            return false;
        }

        return self::isOneOfSeveralClasses($type->genericTypes[array_key_last($type->genericTypes)], $protectedClass);
    }

    /**
     * @return list<array{type: string, depth: int, isACollectionItself: bool}>
     */
    private static function classesIn(Type $type, int $depth): array
    {
        if ($type->isUnionType()) {
            return array_merge([], ...array_map(static fn (Type $member): array => self::classesIn($member, $depth), $type->getUnionTypes()));
        }
        if (! $type instanceof GenericType) {
            return $type->isClassOrInterface() ? [['type' => $type->toString(), 'depth' => $depth, 'isACollectionItself' => false]] : [];
        }
        $isACollectionClass = $type->type->isClassOrInterface() && is_a($type->type->toString(), Traversable::class, true);
        if ($type->type->isClassOrInterface() && ! $isACollectionClass) {
            return self::classesIn($type->type, $depth);
        }

        return [
            ...($isACollectionClass ? [['type' => $type->type->toString(), 'depth' => $depth, 'isACollectionItself' => true]] : []),
            ...(count($type->genericTypes) <= 2 ? self::classesIn($type->genericTypes[array_key_last($type->genericTypes)], $depth + 1) : []),
        ];
    }

    /**
     * @param class-string $class
     * @param array<class-string, array<string, mixed>> $described
     * @param class-string[] $visited
     */
    private static function holdsADataSubject(string $class, array $described, array $visited): bool
    {
        if (! array_key_exists($class, $described) || in_array($class, $visited, true)) {
            return false;
        }
        if ($described[$class]['subjectField'] !== null) {
            return true;
        }
        foreach ([...$described[$class]['held'], ...$described[$class]['sensitiveHeld']] as $held) {
            foreach ($held['classes'] as $heldClass) {
                if (self::holdsADataSubject(class: $heldClass, described: $described, visited: [...$visited, $class])) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param string[] $declaredTypes
     * @param array<class-string, array<string, mixed>> $described
     * @return class-string|null
     */
    private static function classWithADataSubjectAmong(array $declaredTypes, array $described): ?string
    {
        foreach ($declaredTypes as $declaredType) {
            foreach (array_keys($described) as $heldClass) {
                if (is_a($heldClass, $declaredType, true) && self::holdsADataSubject(class: $heldClass, described: $described, visited: [])) {
                    return $heldClass;
                }
            }
        }

        return null;
    }

    /**
     * @param array<class-string, array<string, mixed>> $described
     */
    private static function refuseSensitivePropertiesHoldingADataSubject(array $described): void
    {
        foreach ($described as $class => $describedClass) {
            foreach ($describedClass['sensitiveHeld'] as $property => $held) {
                $heldClass = self::classWithADataSubjectAmong($held['declaredTypes'], $described);
                if ($heldClass !== null) {
                    throw ConfigurationException::create(sprintf(
                        '%s::$%s is encrypted as a whole with the key of %s, by #[Sensitive] on the property or on its class, and it can hold %s, which has a data subject of its own: forgetting that data subject would leave it readable. Leave %s::$%s without #[Sensitive] and type it with %s, so its sensitive fields are encrypted with the key of its data subject, or move #[DataSubjectId] to %s.',
                        $class,
                        $property,
                        $class,
                        $heldClass,
                        $class,
                        $property,
                        $heldClass,
                        $class,
                    ), DataProtectionErrorCode::WholeEncryptedPropertyHoldingDataSubject);
                }
            }
        }
    }

    /**
     * @param class-string $class
     * @param array<class-string, array<string, mixed>> $described
     * @param class-string[] $protectedClasses
     */
    private static function protectorConfigOf(string $class, array $described, array $protectedClasses): DataProtectorConfig
    {
        $allDescribed = $described;
        $described = $allDescribed[$class];
        $nestedFields = [];
        foreach ($described['held'] as $property => $held) {
            $protectedFound = [];
            foreach ($held['found'] as $found) {
                if (in_array($found['type'], $protectedClasses, true)) {
                    $protectedFound[$found['type'] . '@' . $found['depth']] = $found;
                }
            }
            $protectedFound = array_values($protectedFound);
            if ($protectedFound === []) {
                continue;
            }
            $protectedNames = array_values(array_unique(array_column($protectedFound, 'type')));
            $markerAsAWayOut = self::classWithADataSubjectAmong($held['declaredTypes'], $allDescribed) !== null
                ? 'Type'
                : sprintf('Mark %s::$%s with #[Sensitive] to encrypt it as a whole, or type', $class, $property);
            $tooDeep = array_values(array_filter($protectedFound, static fn (array $found): bool => $found['depth'] > 1));
            $protectedCollections = array_values(array_filter($protectedFound, static fn (array $found): bool => $found['isACollectionItself']));
            $protectedInsideACollection = $protectedCollections === [] ? [] : array_values(array_filter($protectedFound, static fn (array $found): bool => $found['depth'] > $protectedCollections[0]['depth']));
            if ($protectedInsideACollection !== []) {
                throw ConfigurationException::create(sprintf(
                    '%s::$%s is typed %s, and both the collection %s and its elements %s have sensitive fields, which cannot be told apart in the serialized message. %s the property so that only one of the two has sensitive fields.',
                    $class,
                    $property,
                    $held['type'],
                    $protectedCollections[0]['type'],
                    $protectedInsideACollection[0]['type'],
                    $markerAsAWayOut,
                ), DataProtectionErrorCode::CollectionAndElementsBothSensitive);
            }
            if (self::classWithADataSubjectAmong($protectedNames, $allDescribed) !== null && self::canAlsoHoldAnArray($held['resolvedType'])) {
                throw ConfigurationException::create(sprintf(
                    '%s::$%s is typed %s, and %s has a data subject. A message holding an array there cannot be told from that object once serialized, and would be refused for having no data subject id. Type the property with %s alone.',
                    $class,
                    $property,
                    $held['type'],
                    $protectedNames[0],
                    $protectedNames[0],
                ), DataProtectionErrorCode::ArrayOrDataSubjectUnionProperty);
            }
            if (count($protectedFound) > 1 || self::isOneOfSeveralClasses($held['resolvedType'], $protectedFound[0]['type'])) {
                throw ConfigurationException::create(sprintf(
                    '%s::$%s is typed %s, and %s has sensitive fields, which cannot be found in the serialized message, as it does not say which class of the union it holds. %s the property with a single class.',
                    $class,
                    $property,
                    $held['type'],
                    implode(' and ', $protectedNames),
                    $markerAsAWayOut,
                ), DataProtectionErrorCode::UnionPropertyWithSensitiveClass);
            }
            if ($tooDeep !== []) {
                throw ConfigurationException::create(sprintf(
                    '%s::$%s is typed %s, a collection of collections of %s, whose sensitive fields are encrypted one collection deep only. %s the property as one collection of %s.',
                    $class,
                    $property,
                    $held['type'],
                    $tooDeep[0]['type'],
                    $markerAsAWayOut,
                    $tooDeep[0]['type'],
                ), DataProtectionErrorCode::NestedCollectionOfSensitiveObjects);
            }
            $nestedFields[$property] = ['class' => $protectedFound[0]['type'], 'isCollection' => $protectedFound[0]['depth'] === 1];
        }

        return new DataProtectorConfig(
            supportedType: $described['type'],
            encryptionKey: $described['encryptionKey'],
            isWholeClassSensitive: $described['isWholeClassSensitive'],
            subjectField: $described['subjectField'],
            sensitiveFields: $described['sensitiveFields'],
            nestedFields: $nestedFields,
            fieldsWithoutValueOnceForgotten: $described['fieldsWithoutValueOnceForgotten'],
        );
    }

    /**
     * @param array<class-string, array<string, mixed>> $described
     * @param class-string[] $protectedClasses
     */
    private static function refusePropertiesTypedByAParentOfAProtectedClass(array $described, array $protectedClasses): void
    {
        foreach ($described as $class => $describedClass) {
            foreach ($describedClass['held'] as $property => $held) {
                foreach ($held['declaredTypes'] as $declaredType) {
                    foreach ($protectedClasses as $protectedClass) {
                        if ($protectedClass !== $declaredType && is_a($protectedClass, $declaredType, true)) {
                            throw ConfigurationException::create(sprintf(
                                '%s::$%s is typed %s, and %s, which has sensitive fields, is one of the classes it can hold. Those fields cannot be found in the serialized message, as it does not say which class the property holds. %s',
                                $class,
                                $property,
                                $held['type'],
                                $protectedClass,
                                self::classWithADataSubjectAmong($held['declaredTypes'], $described) !== null
                                    ? sprintf('Type the property with %s.', $protectedClass)
                                    : sprintf('Mark %s::$%s with #[Sensitive] to encrypt it as a whole, or type the property with %s.', $class, $property, $protectedClass),
                            ), DataProtectionErrorCode::PropertyHoldingSensitiveSubclass);
                        }
                    }
                }
            }
        }
    }

    private static function refuseReplacementOfAnotherType(string $class, ClassPropertyDefinition $property, mixed $replacement): void
    {
        $type = $property->getType()->withoutNull();
        $accepted = array_map(static fn (Type $member): string => $member->toString(), $type->isUnionType() ? $type->getUnionTypes() : [$type]);
        if (in_array(get_debug_type($replacement), $accepted, true) || (is_int($replacement) && in_array('float', $accepted, true))) {
            return;
        }

        throw ConfigurationException::create(sprintf(
            '%s::$%s is %s, and its #[Sensitive(replacement: ...)] is %s, which cannot be put in it once the data subject is forgotten. Give a replacement of the type of the property.',
            $class,
            $property->getName(),
            $property->getType()->toString(),
            get_debug_type($replacement),
        ), DataProtectionErrorCode::SensitiveReplacementOfWrongType);
    }

    private static function refuseSecondOrSensitiveDataSubjectId(string $class, string $property, ?string $subjectFieldSoFar, bool $isAlsoSensitive): void
    {
        if ($subjectFieldSoFar !== null) {
            throw ConfigurationException::create(sprintf(
                '%s marks both $%s and $%s with #[DataSubjectId]. A class has one data subject, whose key encrypts all of its sensitive fields: keep #[DataSubjectId] on one property, and move the fields of the other subject to a nested class with its own #[DataSubjectId].',
                $class,
                $subjectFieldSoFar,
                $property,
            ), DataProtectionErrorCode::SeveralDataSubjectIds);
        }
        if ($isAlsoSensitive) {
            throw ConfigurationException::create(sprintf(
                '%s marks $%s with both #[DataSubjectId] and #[Sensitive]. The id of a data subject has to stay readable, as it says which key decrypts the other fields: remove #[Sensitive] from $%s, and use an id that is not personal data itself.',
                $class,
                $property,
                $property,
            ), DataProtectionErrorCode::DataSubjectIdMarkedSensitive);
        }
    }

    private function refuseDataSubjectsWithoutDataProtection(): void
    {
        foreach ($this->dataProtectorConfigs as $class => $config) {
            if ($config->subjectField !== null) {
                throw ConfigurationException::create(sprintf(
                    "%s marks $%s with #[DataSubjectId], and no DataProtectionConfiguration is registered, so its sensitive fields would be stored unencrypted and could not be forgotten. Return DataProtectionConfiguration::create('primary', \$key) or DataProtectionConfiguration::createWithKeysFrom(...) from a #[ServiceContext] method, or remove #[DataSubjectId].",
                    $class,
                    $config->subjectField,
                ), DataProtectionErrorCode::DataSubjectWithoutConfiguration);
            }
        }
    }

    /**
     * @param class-string $class
     * @param callable(DataProtectorConfig): ?string $find
     * @param class-string[] $visited
     */
    private function firstOf(string $class, callable $find, array $visited): ?string
    {
        $found = $find($this->dataProtectorConfigs[$class]);
        if ($found !== null) {
            return $class . '::$' . $found;
        }
        foreach ($this->dataProtectorConfigs[$class]->nestedFields as $nested) {
            if (in_array($nested['class'], $visited, true)) {
                continue;
            }
            $found = $this->firstOf(class: $nested['class'], find: $find, visited: [...$visited, $class]);
            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    private function refuseDataSubjectsThatCannotBeProtected(bool $areSubjectKeysLostWithTheProcess): void
    {
        foreach ($this->dataProtectorConfigs as $class => $config) {
            if ($config->subjectField === null) {
                continue;
            }

            $classesOfSubject = $this->classesEncryptedForTheSubjectOf($class, []);
            if (array_filter($classesOfSubject, fn (string $classOfSubject): bool => $this->dataProtectorConfigs[$classOfSubject]->sensitiveFields !== []) === []) {
                throw ConfigurationException::create(sprintf(
                    '%s marks $%s with #[DataSubjectId] and has no sensitive field to encrypt with the key of that data subject. Mark the properties holding personal data with #[Sensitive], or remove #[DataSubjectId].',
                    $class,
                    $config->subjectField,
                ), DataProtectionErrorCode::DataSubjectWithoutSensitiveFields);
            }
            foreach ($classesOfSubject as $classOfSubject) {
                foreach ($this->dataProtectorConfigs[$classOfSubject]->fieldsWithoutValueOnceForgotten as $property) {
                    throw ConfigurationException::create(sprintf(
                        '%s::$%s is a sensitive field of a data subject and cannot be null, so there is nothing to put in it once the data subject is forgotten. Give it a replacement with #[Sensitive(replacement: ...)], or make the property nullable.',
                        $classOfSubject,
                        $property,
                    ), DataProtectionErrorCode::NonNullableSensitiveFieldWithoutReplacement);
                }
            }
            if ($areSubjectKeysLostWithTheProcess) {
                throw ConfigurationException::create(sprintf(
                    "%s marks $%s with #[DataSubjectId], so its sensitive fields are encrypted with a key kept per data subject, and those keys need durable storage outside flow testing: a key lost with the process leaves everything encrypted with it unreadable. Install ecotone/dbal and enable its module: add ModulePackageList::DBAL_PACKAGE to EcotoneLite::bootstrap(..., enabledModules: [...]), or 'dbal' to enabledModulePackageNames (the Symfony bundle option, config/ecotone.php key in Laravel, or EcotoneConfig argument in Tempest). Before the first message, run ecotone:migration:database:setup --initialize --feature=data_subject_keys, or generate SQL for your migrations with ecotone:migration:database:setup --sql --feature=data_subject_keys. Use EcotoneLite::bootstrapFlowTesting() for in-memory flow tests, or remove #[DataSubjectId].",
                    $class,
                    $config->subjectField,
                ), DataProtectionErrorCode::SubjectKeysWithoutDurableStorage);
            }
        }
    }

    /**
     * @param class-string $class
     * @param class-string[] $visited
     * @return class-string[]
     */
    private function classesEncryptedForTheSubjectOf(string $class, array $visited): array
    {
        $visited[] = $class;
        foreach ($this->dataProtectorConfigs[$class]->nestedFields as $nested) {
            if (in_array($nested['class'], $visited, true) || $this->dataProtectorConfigs[$nested['class']]->subjectField !== null) {
                continue;
            }
            $visited = $this->classesEncryptedForTheSubjectOf($nested['class'], $visited);
        }

        return $visited;
    }

    private function verifyLicense(Configuration $messagingConfiguration): void
    {
        if ($messagingConfiguration->isRunningForEnterpriseLicence()) {
            return;
        }

        throw LicensingException::create('Data Protection module is available only with Ecotone Enterprise Licence. See https://docs.ecotone.tech/enterprise for details.', LicenceErrorCode::DataProtection);
    }
}
