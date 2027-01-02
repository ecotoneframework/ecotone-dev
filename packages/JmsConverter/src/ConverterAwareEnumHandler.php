<?php

declare(strict_types=1);

namespace Ecotone\JMSConverter;

use Closure;

use function enum_exists;

use JMS\Serializer\DeserializationContext;
use JMS\Serializer\EventDispatcher\PreDeserializeEvent;
use JMS\Serializer\Exception\RuntimeException as SerializerFailure;
use JMS\Serializer\GraphNavigatorInterface;
use JMS\Serializer\Handler\EnumHandler;
use JMS\Serializer\SerializationContext;
use JMS\Serializer\Visitor\DeserializationVisitorInterface;
use JMS\Serializer\Visitor\SerializationVisitorInterface;
use SimpleXMLElement;
use UnitEnum;
use ValueError;

/**
 * licence Apache-2.0
 */
final class ConverterAwareEnumHandler
{
    public const JMS_ENUM_TYPE = 'enum';

    /**
     * @param array<class-string, Closure> $serializers
     * @param array<class-string, Closure> $deserializers
     */
    private function __construct(
        private array $serializers,
        private array $deserializers,
        private EnumHandler $defaultEnumHandler,
    ) {
    }

    /**
     * @param JMSHandlerAdapter[] $convertersHandlers
     */
    public static function create(array $convertersHandlers, EnumHandler $defaultEnumHandler): self
    {
        $serializers = [];
        $deserializers = [];
        foreach ($convertersHandlers as $converterHandler) {
            if (! enum_exists($converterHandler->getRelatedClass())) {
                continue;
            }

            if ($converterHandler->getDirection() === GraphNavigatorInterface::DIRECTION_SERIALIZATION) {
                $serializers[$converterHandler->getRelatedClass()] = $converterHandler->getSerializerClosure();
            } else {
                $deserializers[$converterHandler->getRelatedClass()] = $converterHandler->getSerializerClosure();
            }
        }

        return new self(serializers: $serializers, deserializers: $deserializers, defaultEnumHandler: $defaultEnumHandler);
    }

    public static function readEnumClassAsEnum(PreDeserializeEvent $event): void
    {
        $type = $event->getType()['name'];
        if (enum_exists($type)) {
            $event->setType(self::JMS_ENUM_TYPE, [['name' => $type, 'params' => []]]);
        }
    }

    public function serializeToJson(SerializationVisitorInterface $visitor, UnitEnum $enum, array $type, SerializationContext $context): mixed
    {
        $converter = $this->serializers[$enum::class] ?? null;

        return $converter === null
            ? $this->defaultEnumHandler->serializeEnum(visitor: $visitor, enum: $enum, type: $type, context: $context)
            : $converter($visitor, $enum);
    }

    public function serializeToXml(SerializationVisitorInterface $visitor, UnitEnum $enum, array $type, SerializationContext $context): mixed
    {
        $converter = $this->serializers[$enum::class] ?? null;

        return $converter === null
            ? $this->defaultEnumHandler->serializeEnum(visitor: $visitor, enum: $enum, type: $type, context: $context)
            : $context->getNavigator()->accept($converter($visitor, $enum));
    }

    public function deserializeFromJson(DeserializationVisitorInterface $visitor, mixed $data, array $type, DeserializationContext $context): mixed
    {
        $converter = $this->deserializers[$this->enumClassOf($type)] ?? null;

        return $converter === null
            ? $this->deserializeDefault(visitor: $visitor, data: $data, type: $type)
            : $converter($visitor, $data);
    }

    public function deserializeFromXml(DeserializationVisitorInterface $visitor, SimpleXMLElement $data, array $type, DeserializationContext $context): mixed
    {
        $converter = $this->deserializers[$this->enumClassOf($type)] ?? null;

        return $converter === null
            ? $this->deserializeDefault(visitor: $visitor, data: $data, type: $type)
            : $converter($visitor, $data->count() === 0 ? (string) $data : $data);
    }

    private function deserializeDefault(DeserializationVisitorInterface $visitor, mixed $data, array $type): ?UnitEnum
    {
        try {
            return $this->defaultEnumHandler->deserializeEnum(visitor: $visitor, data: $data, type: $type);
        } catch (ValueError) {
            throw new SerializerFailure('Invalid enum backing value');
        }
    }

    private function enumClassOf(array $type): string
    {
        return $type['params'][0]['name'] ?? $type['params'][0];
    }
}
