<?php

namespace Ecotone\Modelling;

use function array_diff_key;
use function array_fill_keys;
use function array_filter;
use function array_intersect_key;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_values;
use function count;

use Ecotone\Api\ErrorCode\ModellingErrorCode;
use Ecotone\Api\ExtensionObject\MediaType;
use Ecotone\Api\Messaging\Message;
use Ecotone\Api\Messaging\MessageBuilder;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Messaging\Conversion\ConversionException;
use Ecotone\Messaging\Conversion\ConversionService;
use Ecotone\Messaging\Handler\Enricher\PropertyPath;
use Ecotone\Messaging\Handler\Enricher\PropertyReaderAccessor;
use Ecotone\Messaging\Handler\ExpressionEvaluationService;
use Ecotone\Messaging\Handler\MessageProcessor;
use Ecotone\Messaging\Handler\Type;
use Ecotone\Modelling\AggregateFlow\AggregateIdMetadata;
use Ecotone\Modelling\AggregateFlow\SaveAggregate\AggregateResolver\AggregateDefinitionRegistry;

use function implode;
use function is_a;
use function is_array;
use function is_object;
use function is_string;
use function preg_match_all;
use function sprintf;

/**
 * Class AggregateMessageConversionService
 * @package Ecotone\Modelling
 * @author  Dariusz Gafka <support@simplycodedsoftware.com>
 */
/**
 * licence Apache-2.0
 */
class AggregateIdentifierRetrevingService implements MessageProcessor
{
    /**
     * @param array<string, array<string, string|null>> $perClassIdentifierMappings
     */
    public function __construct(
        private string $aggregateClassName,
        private ConversionService $conversionService,
        private PropertyReaderAccessor $propertyReaderAccessor,
        private array $metadataIdentifierMapping,
        private array $identifierMapping,
        private ExpressionEvaluationService $expressionEvaluationService,
        private array $perClassIdentifierMappings,
        private MessageBuilder $messageBuilder,
        private AggregateDefinitionRegistry $aggregateDefinitionRegistry,
        private string $handlerReadingItsMappingBeforeTheCarriedIdentifier,
    ) {

    }

    public function process(Message $message): Message
    {
        if ($this->isDeclaredMappingReadBeforeTheCarriedIdentifier($message)) {
            return $this->messageWithIdentifierForNextStep($message);
        }

        if ($this->messageContainsCorrectAggregateId($message)) {
            return $message;
        }

        $payloadClass = $this->resolvePayloadClassType($message);
        $payload = $this->deserializePayload($message, $payloadClass);

        $messageIdentifierMapping = $this->resolveMessageIdentifierMapping($payloadClass);

        if ($message->getHeaders()->containsKey(AggregateMessage::OVERRIDE_AGGREGATE_IDENTIFIER)) {
            $aggregateIds = $this->severalIdentifiersSentAsText($message->getHeaders()->get(AggregateMessage::OVERRIDE_AGGREGATE_IDENTIFIER));
            $aggregateIds = is_array($aggregateIds) ? $aggregateIds : [\array_key_first($messageIdentifierMapping) ?? '' => $aggregateIds];

            return $this->messageBuilder->fromMessage($message)
                ->setHeader(AggregateMessage::AGGREGATE_ID, AggregateIdResolver::resolveArrayOfIdentifiers($this->aggregateClassName, $aggregateIds))
                ->removeHeader(AggregateMessage::OVERRIDE_AGGREGATE_IDENTIFIER)
                ->build();
        }

        $sourcePayload = ! is_object($payload) && $message->getHeaders()->containsKey(AggregateMessage::CALLED_AGGREGATE_INSTANCE)
            ? $message->getHeaders()->get(AggregateMessage::CALLED_AGGREGATE_INSTANCE)
            : $payload;
        $aggregateIdentifiers = [
            ...$this->identifiersFromFieldsOf($sourcePayload, $messageIdentifierMapping),
            ...$this->identifiersFromDeclaredMapping(metadata: $message->getHeaders()->headers(), payload: $payload, identifierMapping: $this->identifierMapping),
        ];

        if (! AggregateIdResolver::canResolveAggregateId($this->aggregateClassName, $aggregateIdentifiers)) {
            return $message;
        }

        return $this->messageBuilder->fromMessage($message)
            ->setHeader(AggregateMessage::AGGREGATE_ID, AggregateIdResolver::resolveArrayOfIdentifiers($this->aggregateClassName, $aggregateIdentifiers))
            ->build();
    }

    private function isDeclaredMappingReadBeforeTheCarriedIdentifier(Message $message): bool
    {
        return $this->handlerReadingItsMappingBeforeTheCarriedIdentifier !== ''
            && ($this->identifierMapping !== [] || $this->metadataIdentifierMapping !== [])
            && ! $message->getHeaders()->containsKey(AggregateMessage::OVERRIDE_AGGREGATE_IDENTIFIER)
            && $this->aggregateCalledBefore($message) !== null
            && $this->messageContainsCorrectAggregateId($message);
    }

    private function messageWithIdentifierForNextStep(Message $message): Message
    {
        $aggregateCalledBefore = $this->aggregateCalledBefore($message);
        $isSameAggregate = is_a(object_or_class: $aggregateCalledBefore, class: $this->aggregateClassName, allow_string: true);

        $payloadClass = $this->resolvePayloadClassType($message);
        $payload = $this->deserializePayload($message, $payloadClass);

        $mappedIdentifiers = array_filter(
            $this->identifiersFromDeclaredMapping(
                metadata: $this->headersWithNullForMissingOnesTheMappingReads($message),
                payload: $payload,
                identifierMapping: array_filter($this->identifierMapping, fn (string $expression): bool => ! $this->readsAPropertyMissingIn($payload, $expression)),
            ),
            static fn (mixed $identifier): bool => $identifier !== null,
        );

        $identifiers = $mappedIdentifiers === []
            ? []
            : [...$this->identifiersFromFieldsOf($payload, array_diff_key(
                $this->resolveMessageIdentifierMapping($payloadClass),
                $this->identifierMapping + $this->metadataIdentifierMapping,
            )), ...$mappedIdentifiers];
        $missingIdentifiers = $this->identifiersWithoutValueIn($identifiers);

        if ($missingIdentifiers === []) {
            return $this->messageBuilder->fromMessage($message)
                ->setHeader(AggregateMessage::AGGREGATE_ID, AggregateIdResolver::resolveArrayOfIdentifiers($this->aggregateClassName, $identifiers))
                ->build();
        }

        if ($isSameAggregate) {
            return $message;
        }

        throw $this->mappingGivesNoIdentifierForNextStep($aggregateCalledBefore, $missingIdentifiers);
    }

    private function aggregateCalledBefore(Message $message): ?string
    {
        $headers = $message->getHeaders();

        return match (true) {
            $headers->containsKey(AggregateMessage::CALLED_AGGREGATE_INSTANCE) => $headers->get(AggregateMessage::CALLED_AGGREGATE_INSTANCE)::class,
            $headers->containsKey(AggregateMessage::CALLED_AGGREGATE_CLASS) => $headers->get(AggregateMessage::CALLED_AGGREGATE_CLASS),
            default => null,
        };
    }

    /**
     * @param array<string, mixed> $identifiers
     * @return string[]
     */
    private function identifiersWithoutValueIn(array $identifiers): array
    {
        return array_values(array_filter(
            $this->aggregateDefinitionRegistry->getFor($this->aggregateClassName)->getIdentifierNames(),
            static fn (string $identifierName): bool => ! isset($identifiers[$identifierName]),
        ));
    }

    /**
     * @param string[] $missingIdentifiers
     */
    private function mappingGivesNoIdentifierForNextStep(string $aggregateCalledBefore, array $missingIdentifiers): NoCorrectIdentifierDefinedException
    {
        return NoCorrectIdentifierDefinedException::create(sprintf(
            'Handler %s declares %s, and for this message `%s` %s no value. The step before called aggregate %s, and its identifier is not taken for %s. '
            . 'Let %2$s give a value, for example from a header, or remove it from the handler to take the identifier of %5$s on purpose.',
            $this->handlerReadingItsMappingBeforeTheCarriedIdentifier,
            $this->identifierMapping !== [] ? 'identifierMapping' : 'identifierMetadataMapping',
            implode('`, `', $missingIdentifiers),
            count($missingIdentifiers) === 1 ? 'has' : 'have',
            $aggregateCalledBefore,
            $this->aggregateClassName,
        ), ModellingErrorCode::NextStepMappingGivesNoIdentifier);
    }

    /**
     * @param array<string, string|null> $messageIdentifierMapping
     * @return array<string, mixed>
     */
    private function identifiersFromFieldsOf(mixed $source, array $messageIdentifierMapping): array
    {
        return array_map(
            fn (?string $fieldName): mixed => $fieldName !== null && $this->propertyReaderAccessor->hasPropertyValue(PropertyPath::createWith($fieldName), $source)
                ? $this->propertyReaderAccessor->getPropertyValue(PropertyPath::createWith($fieldName), $source)
                : null,
            $messageIdentifierMapping,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function headersWithNullForMissingOnesTheMappingReads(Message $message): array
    {
        preg_match_all(pattern: '/\bheaders\[\s*([\'"])(?<name>.+?)\1\s*\]/', subject: implode("\n", $this->identifierMapping), matches: $headersRead);

        return $message->getHeaders()->headers() + array_fill_keys($headersRead['name'], null);
    }

    private function readsAPropertyMissingIn(mixed $payload, string $expression): bool
    {
        return preg_match(pattern: '/^\s*payload(?:\.(?<property>\w+)|\[\s*([\'"])(?<item>.+?)\2\s*\])\s*$/', subject: $expression, matches: $read) === 1
            && ! $this->propertyReaderAccessor->hasPropertyValue(PropertyPath::createWith($read['property'] !== '' ? $read['property'] : $read['item']), $payload);
    }

    /**
     * @param array<string, mixed> $metadata
     * @param array<string, string> $identifierMapping
     * @return array<string, mixed>
     */
    private function identifiersFromDeclaredMapping(array $metadata, mixed $payload, array $identifierMapping): array
    {
        $identifiers = [];
        foreach ($this->metadataIdentifierMapping as $identifierName => $headerName) {
            if (array_key_exists($headerName, $metadata)) {
                $identifiers[$identifierName] = $metadata[$headerName];
            }
        }
        foreach ($identifierMapping as $identifierName => $expression) {
            $identifiers[$identifierName] = $this->expressionEvaluationService->evaluate($expression, [
                'headers' => $metadata,
                'payload' => $payload,
            ]);
        }

        return $identifiers;
    }

    private function severalIdentifiersSentAsText(mixed $aggregateId): mixed
    {
        $aggregateDefinition = $this->aggregateDefinitionRegistry->getFor($this->aggregateClassName);
        if (! is_string($aggregateId) || ! $aggregateDefinition->hasSeveralIdentifiers()) {
            return $aggregateId;
        }

        $identifiers = AggregateIdString::identifiersIn($aggregateId);
        if ($identifiers === null) {
            return $aggregateId;
        }

        return array_intersect_key($aggregateDefinition->inDeclaredOrder($identifiers), $identifiers);
    }

    /**
     * Resolves the appropriate identifier mapping based on the payload type or TYPE_ID header.
     *
     * @return array<string, string|null>
     */
    private function resolveMessageIdentifierMapping(?string $payloadClass): array
    {
        if ($payloadClass !== null && isset($this->perClassIdentifierMappings[$payloadClass])) {
            return $this->perClassIdentifierMappings[$payloadClass];
        }

        if ($payloadClass !== null) {
            foreach ($this->perClassIdentifierMappings as $handledClass => $identifierMapping) {
                if ($handledClass !== '' && is_a($payloadClass, $handledClass, true)) {
                    return $identifierMapping;
                }
            }
        }

        // Fallback to empty-key mapping when payload class is unknown
        if (isset($this->perClassIdentifierMappings[''])) {
            return $this->perClassIdentifierMappings[''];
        }

        return [];
    }

    private function messageContainsCorrectAggregateId(Message $message): bool
    {
        if (! $message->getHeaders()->containsKey(AggregateMessage::AGGREGATE_ID)) {
            return false;
        }

        $aggregateIdentifiers = AggregateIdMetadata::createFrom($message->getHeaders()->get(AggregateMessage::AGGREGATE_ID))->getIdentifiers();

        if ($this->aggregateCalledBefore($message) !== null
            && count($aggregateIdentifiers) === count($this->aggregateDefinitionRegistry->getFor($this->aggregateClassName)->getIdentifierNames())
            && $this->identifiersWithoutValueIn($aggregateIdentifiers) === []
        ) {
            return true;
        }

        if ($this->metadataIdentifierMapping !== []) {
            return array_keys($this->metadataIdentifierMapping) === array_keys($aggregateIdentifiers);
        }

        $payloadClass = $this->resolvePayloadClassType($message);
        $messageIdentifierMapping = $this->resolveMessageIdentifierMapping($payloadClass);
        return array_keys($messageIdentifierMapping) === array_keys($aggregateIdentifiers);
    }

    public function resolvePayloadClassType(Message $message): mixed
    {
        $payload = $message->getPayload();
        if (is_object($payload)) {
            return get_class($payload);
        } elseif (
            $message->getHeaders()->containsKey(MessageHeaders::TYPE_ID)
            && Type::create($message->getHeaders()->get(MessageHeaders::TYPE_ID))->isClassNotInterface()
        ) {
            return $message->getHeaders()->get(MessageHeaders::TYPE_ID);
        } elseif (count($this->perClassIdentifierMappings) === 1) {
            $type = array_key_first($this->perClassIdentifierMappings);
            if ($type === '') {
                return null;
            }

            return $type;
        }

        return null;
    }

    public function deserializePayload(Message $message, ?string $payloadTargetClass): mixed
    {
        $payload = $message->getPayload();
        $mediaType = $message->getHeaders()->containsKey(MessageHeaders::CONTENT_TYPE)
            ? MediaType::parseMediaType($message->getHeaders()->get(MessageHeaders::CONTENT_TYPE))
            : MediaType::createApplicationXPHPWithTypeParameter(Type::createFromVariable($payload)->toString());

        if ($payloadTargetClass !== null && $this->conversionService->canConvert(
            Type::createFromVariable($payload),
            $mediaType,
            $targetType = Type::create($payloadTargetClass),
            MediaType::createApplicationXPHPWithTypeParameter($targetType)
        )) {
            try {
                $payload = $this->conversionService
                    ->convert(
                        $payload,
                        Type::createFromVariable($payload),
                        $mediaType,
                        $targetType,
                        MediaType::createApplicationXPHPWithTypeParameter($targetType)
                    );
            } catch (ConversionException $exception) {
                throw ConversionException::createFromPreviousException(
                    "Payload of the message sent to {$this->aggregateClassName} could not be converted into {$payloadTargetClass}, the type of the first handler parameter without an attribute. If that parameter is a service rather than the message payload, mark it with #[Reference]. " . $exception->getMessage(),
                    code: ModellingErrorCode::AggregatePayloadConversionFailed,
                    throwable: $exception
                );
            }
        }

        return $payload;
    }
}
