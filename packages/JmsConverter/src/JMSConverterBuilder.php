<?php

namespace Ecotone\JMSConverter;

use DateTimeInterface;
use Ecotone\Api\JMSConverter\JMSConverterConfiguration;
use Ecotone\Messaging\Config\Container\CompilableBuilder;
use Ecotone\Messaging\Config\Container\Definition;
use Ecotone\Messaging\Config\Container\MessagingContainerBuilder;
use Ecotone\Messaging\Config\Container\Reference;
use Ecotone\Messaging\Config\ServiceCacheConfiguration;
use Ecotone\Messaging\Conversion\Converter;
use JMS\Serializer\Builder\DefaultDriverFactory;
use JMS\Serializer\EventDispatcher\EventDispatcher;
use JMS\Serializer\GraphNavigatorInterface;
use JMS\Serializer\Handler\DateHandler;
use JMS\Serializer\Handler\EnumHandler;
use JMS\Serializer\Handler\HandlerRegistry;
use JMS\Serializer\Naming\CamelCaseNamingStrategy;
use JMS\Serializer\Naming\IdenticalPropertyNamingStrategy;
use JMS\Serializer\SerializerBuilder;

/**
 * licence Apache-2.0
 */
class JMSConverterBuilder implements CompilableBuilder
{
    public const DATE_TIME_FORMAT_WITH_MICROSECONDS = 'Y-m-d\\TH:i:s.uP';

    /**
     * @param JMSHandlerAdapterBuilder[] $converterHandlerBuilders
     */
    public function __construct(private array $converterHandlerBuilders, private JMSConverterConfiguration $jmsConverterConfiguration)
    {
    }

    /**
     * @param JMSHandlerAdapter[] $convertersHandlers
     */
    public static function buildJMSConverter(JMSConverterConfiguration $jmsConverterConfiguration, ServiceCacheConfiguration $serviceCacheConfiguration, array $convertersHandlers): Converter
    {
        $driverFactory = new DefaultDriverFactory(
            $jmsConverterConfiguration->namingStrategy === JMSConverterConfiguration::IDENTICAL_PROPERTY_NAMING_STRATEGY
                ? new IdenticalPropertyNamingStrategy()
                : new CamelCaseNamingStrategy()
        );
        $driverFactory->enableEnumSupport($jmsConverterConfiguration->enableEnumSupport);

        $builder = SerializerBuilder::create()
            ->setMetadataDriverFactory(new TraitFilesTrackingDriverFactory($driverFactory))
            ->setDocBlockTypeResolver(true)
            ->enableEnumSupport($jmsConverterConfiguration->enableEnumSupport)
            ->addDefaultHandlers()
            ->configureHandlers(function (HandlerRegistry $registry) use ($convertersHandlers, $jmsConverterConfiguration) {
                $registry->registerSubscribingHandler(new DateHandler(self::DATE_TIME_FORMAT_WITH_MICROSECONDS, 'UTC', true, [self::DATE_TIME_FORMAT_WITH_MICROSECONDS, DateTimeInterface::ATOM]));
                foreach ($convertersHandlers as $converterHandler) {
                    foreach (['json', 'xml'] as $format) {
                        $registry->registerHandler(
                            direction: $converterHandler->getDirection(),
                            typeName: $converterHandler->getRelatedClass(),
                            format: $format,
                            handler: $converterHandler->getSerializerClosure(),
                        );
                    }
                }
                if ($jmsConverterConfiguration->enableEnumSupport) {
                    $enumHandler = ConverterAwareEnumHandler::create($convertersHandlers, new EnumHandler());
                    $registry->registerHandler(direction: GraphNavigatorInterface::DIRECTION_SERIALIZATION, typeName: ConverterAwareEnumHandler::JMS_ENUM_TYPE, format: 'json', handler: $enumHandler->serializeToJson(...));
                    $registry->registerHandler(direction: GraphNavigatorInterface::DIRECTION_SERIALIZATION, typeName: ConverterAwareEnumHandler::JMS_ENUM_TYPE, format: 'xml', handler: $enumHandler->serializeToXml(...));
                    $registry->registerHandler(direction: GraphNavigatorInterface::DIRECTION_DESERIALIZATION, typeName: ConverterAwareEnumHandler::JMS_ENUM_TYPE, format: 'json', handler: $enumHandler->deserializeFromJson(...));
                    $registry->registerHandler(direction: GraphNavigatorInterface::DIRECTION_DESERIALIZATION, typeName: ConverterAwareEnumHandler::JMS_ENUM_TYPE, format: 'xml', handler: $enumHandler->deserializeFromXml(...));
                }
            })
            ->addDefaultListeners()
            ->configureListeners(function (EventDispatcher $dispatcher) use ($jmsConverterConfiguration) {
                if ($jmsConverterConfiguration->enableEnumSupport) {
                    $dispatcher->addListener('serializer.pre_deserialize', ConverterAwareEnumHandler::readEnumClassAsEnum(...));
                }
            });

        if ($serviceCacheConfiguration->shouldUseCache()) {
            $builder
                ->setCacheDir($serviceCacheConfiguration->getPath() . DIRECTORY_SEPARATOR . 'jms')
                ->setDebug($jmsConverterConfiguration->metadataCacheFreshnessCheck === true);
        }

        return new JMSConverter($builder->build(), $jmsConverterConfiguration);
    }

    public function compile(MessagingContainerBuilder $builder): Definition
    {
        $configuration = new Definition(JMSConverterConfiguration::class, [
            'namingStrategy' => $this->jmsConverterConfiguration->namingStrategy,
            'defaultNullSerialization' => $this->jmsConverterConfiguration->defaultNullSerialization,
            'enableEnumSupport' => $this->jmsConverterConfiguration->enableEnumSupport,
            'metadataCacheFreshnessCheck' => $this->jmsConverterConfiguration->metadataCacheFreshnessCheck,
        ]);
        $converterHandlers = [];
        foreach ($this->converterHandlerBuilders as $converterHandlerBuilder) {
            $converterHandlers[] = $converterHandlerBuilder->compile($builder);
        }
        return new Definition(JMSConverter::class, [
            $configuration,
            Reference::to(ServiceCacheConfiguration::class),
            $converterHandlers,
        ], [self::class, 'buildJMSConverter']);
    }
}
