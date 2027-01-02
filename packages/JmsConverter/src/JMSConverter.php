<?php

namespace Ecotone\JMSConverter;

use Doctrine\Instantiator\Exception\ExceptionInterface as InstantiationException;
use Ecotone\Api\ExtensionObject\MediaType;
use Ecotone\Api\JMSConverter\ErrorCode\JMSConverterErrorCode;
use Ecotone\Api\JMSConverter\JMSConverterConfiguration;
use Ecotone\Messaging\Conversion\ConversionException;
use Ecotone\Messaging\Conversion\Converter;
use Ecotone\Messaging\Handler\Type;
use Ecotone\Messaging\Support\InvalidArgumentException as EcotoneInvalidArgumentException;
use JMS\Serializer\Context;
use JMS\Serializer\DeserializationContext;
use JMS\Serializer\Exception\Exception as SerializerException;
use JMS\Serializer\Exception\NonCastableTypeException;
use JMS\Serializer\Exception\XmlErrorException;
use JMS\Serializer\Metadata\PropertyMetadata;
use JMS\Serializer\SerializationContext;
use JMS\Serializer\Serializer;
use JMS\Serializer\SerializerInterface;

/**
 * licence Apache-2.0
 */
class JMSConverter implements Converter
{
    public const SERIALIZE_NULL_PARAMETER = 'serializeNull';

    private SerializerInterface $serializer;
    private JMSConverterConfiguration $jmsConverterConfiguration;

    public function __construct(Serializer $serializer, JMSConverterConfiguration $jmsConverterConfiguration)
    {
        $this->serializer = $serializer;
        $this->jmsConverterConfiguration = $jmsConverterConfiguration;
    }

    public function convert($source, Type $sourceType, MediaType $sourceMediaType, Type $targetType, MediaType $targetMediaType)
    {
        $serializeNulls = $targetMediaType->hasParameter(self::SERIALIZE_NULL_PARAMETER) ? $targetMediaType->getParameter(self::SERIALIZE_NULL_PARAMETER) === 'true' : $this->jmsConverterConfiguration->defaultNullSerialization;

        $context = new SerializationContext();
        if ($serializeNulls) {
            $context->setSerializeNull(true);
        }

        try {
            if ($sourceMediaType->isCompatibleWithParsed(MediaType::APPLICATION_X_PHP) && $targetMediaType->isCompatibleWithParsed(MediaType::APPLICATION_X_PHP)) {
                if ($sourceType->isIterable() && ! $targetType->isArrayButNotClassBasedCollection()) {
                    $context = DeserializationContext::create();

                    return $this->serializer->fromArray($source, $targetType->toString(), $context);
                } elseif ($targetType->isIterable()) {
                    return $this->serializer->toArray($source, $context);
                } else {
                    throw $this->unsupportedConversion("Can't convert from {$sourceMediaType}:{$sourceType} to {$targetMediaType}:{$targetType}");
                }
            }

            if ($targetMediaType->isCompatibleWithParsed(MediaType::APPLICATION_X_PHP)) {
                $context = DeserializationContext::create();
                if ($sourceMediaType->isCompatibleWithParsed(MediaType::APPLICATION_JSON)) {
                    return $this->serializer->deserialize($source, $targetType->toString(), 'json', $context);
                } elseif ($sourceMediaType->isCompatibleWithParsed(MediaType::APPLICATION_XML)) {
                    return $this->serializer->deserialize($source, $targetType->toString(), 'xml', $context);
                } else {
                    throw $this->unsupportedConversion("Can't convert from {$sourceMediaType}:{$sourceType} to {$targetMediaType}:{$targetType}");
                }
            } else {
                if ($targetMediaType->isCompatibleWithParsed(MediaType::APPLICATION_JSON)) {
                    return $this->serializer->serialize($source, 'json', $context);
                } elseif ($targetMediaType->isCompatibleWithParsed(MediaType::APPLICATION_XML)) {
                    return $this->serializer->serialize($source, 'xml', $context);
                } else {
                    throw $this->unsupportedConversion("Can't convert from {$sourceMediaType}:{$sourceType} to {$targetMediaType}:{$targetType}");
                }
            }
        } catch (SerializerException|InstantiationException $exception) {
            $reason = $this->failureDescription($exception, $context);
            throw ConversionException::create("Can't convert from {$sourceMediaType}:{$sourceType} to {$targetMediaType}:{$targetType}. {$reason}", JMSConverterErrorCode::ConversionFailed);
        }
    }

    private function unsupportedConversion(string $message): ConversionException
    {
        return ConversionException::createFromPreviousException(
            message: $message . '. Use JSON or XML to serialize or deserialize PHP data.',
            code: JMSConverterErrorCode::ConversionFailed,
            throwable: EcotoneInvalidArgumentException::create($message, JMSConverterErrorCode::UnsupportedConversion),
        );
    }

    private function failureDescription(SerializerException|InstantiationException $exception, Context $context): string
    {
        if ($exception instanceof XmlErrorException) {
            $error = $exception->getXmlError();

            return "Invalid XML at line {$error->line}, column {$error->column}. Correct the XML at this position";
        }

        $path = implode('.', $context->getCurrentPath());
        foreach ($context->getMetadataStack() as $metadata) {
            if ($metadata instanceof PropertyMetadata) {
                $expected = $metadata->type['name'] ?? 'the declared property type';
                if ($expected === 'enum') {
                    $expected = $metadata->type['params'][0]['name'] ?? $metadata->type['params'][0] ?? $expected;
                }
                if ($exception instanceof NonCastableTypeException) {
                    return 'Cannot convert ' . get_debug_type($exception->getValue()) . " at {$path} to {$expected}. Check that {$path} matches {$expected}";
                }

                return $exception::class . " at {$path}. Check that {$path} matches {$expected}";
            }
        }

        return $exception::class . '. Check the input format and the target type';
    }

    public function matches(Type $sourceType, MediaType $sourceMediaType, Type $targetType, MediaType $targetMediaType): bool
    {
        if ($sourceMediaType->isCompatibleWithParsed(MediaType::APPLICATION_X_PHP) && $targetMediaType->isCompatibleWithParsed(MediaType::APPLICATION_X_PHP)) {
            return $sourceType->isIterable() && ($targetType->isClassOrInterface() || $targetType->isIterable())
                   || ($sourceType->isClassOrInterface() || $sourceType->isIterable()) && $targetType->isIterable();
        }

        if (! $sourceMediaType->isCompatibleWithParsed(MediaType::APPLICATION_JSON) && ! $sourceMediaType->isCompatibleWithParsed(MediaType::APPLICATION_XML)
            && ! $targetMediaType->isCompatibleWithParsed(MediaType::APPLICATION_JSON) && ! $targetMediaType->isCompatibleWithParsed(MediaType::APPLICATION_XML)
        ) {
            return false;
        }

        return true;
    }
}
