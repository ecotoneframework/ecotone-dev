<?php

declare(strict_types=1);

namespace Ecotone\JMSConverter;

use JMS\Serializer\DeserializationContext;
use JMS\Serializer\EventDispatcher\PreDeserializeEvent;
use JMS\Serializer\GraphNavigatorInterface;
use JMS\Serializer\Handler\EnumHandler;
use JMS\Serializer\Handler\HandlerRegistryInterface;
use JMS\Serializer\SerializationContext;
use JMS\Serializer\Visitor\DeserializationVisitorInterface;
use JMS\Serializer\Visitor\SerializationVisitorInterface;
use JMS\Serializer\XmlSerializationVisitor;
use SimpleXMLElement;
use UnitEnum;

/**
 * licence Apache-2.0
 */
final class ConverterAwareEnumHandler
{
    public const JMS_ENUM_TYPE = 'enum';

    public function __construct(private HandlerRegistryInterface $handlerRegistry, private EnumHandler $defaultEnumHandler)
    {
    }

    public static function readEnumClassAsEnum(PreDeserializeEvent $event): void
    {
        $type = $event->getType()['name'];
        if (enum_exists($type)) {
            $event->setType(self::JMS_ENUM_TYPE, [['name' => $type, 'params' => []]]);
        }
    }

    public function serialize(SerializationVisitorInterface $visitor, UnitEnum $enum, array $type, SerializationContext $context): mixed
    {
        $converter = $this->handlerRegistry->getHandler(GraphNavigatorInterface::DIRECTION_SERIALIZATION, $enum::class, $context->getFormat());
        if ($converter === null) {
            return $this->defaultEnumHandler->serializeEnum($visitor, $enum, $type, $context);
        }

        $converted = $converter($visitor, $enum, $type, $context);

        return $visitor instanceof XmlSerializationVisitor ? $context->getNavigator()->accept($converted) : $converted;
    }

    public function deserialize(DeserializationVisitorInterface $visitor, mixed $data, array $type, DeserializationContext $context): mixed
    {
        $enumType = $type['params'][0]['name'] ?? $type['params'][0];
        $converter = $this->handlerRegistry->getHandler(GraphNavigatorInterface::DIRECTION_DESERIALIZATION, $enumType, $context->getFormat());
        if ($converter === null) {
            return $this->defaultEnumHandler->deserializeEnum($visitor, $data, $type);
        }

        return $converter($visitor, $data instanceof SimpleXMLElement && $data->count() === 0 ? (string) $data : $data, $type, $context);
    }
}
