<?php

declare(strict_types=1);

namespace Ecotone\Modelling\AggregateFlow\CallAggregate;

use Ecotone\Api\ErrorCode\ModellingErrorCode;
use Ecotone\Api\Messaging\Message;
use Ecotone\Api\Messaging\MessageBuilder;
use Ecotone\Messaging\Handler\Enricher\PropertyReaderAccessor;
use Ecotone\Messaging\Handler\Processor\MethodInvoker\ResultToMessageConverter;
use Ecotone\Messaging\Support\InvalidArgumentException;
use Ecotone\Modelling\AggregateFlow\SaveAggregate\AggregateResolver\AggregateClassDefinition;
use Ecotone\Modelling\AggregateFlow\SaveAggregate\SaveAggregateServiceTemplate;
use Ecotone\Modelling\AggregateMessage;

use function get_debug_type;
use function json_encode;
use function sprintf;

/**
 * licence Apache-2.0
 */
final class NextStateToMessageConverter implements ResultToMessageConverter
{
    public function __construct(
        private CallAggregateResultToMessageConverter $callAggregateResultToMessageConverter,
        private AggregateClassDefinition $aggregateClassDefinition,
        private PropertyReaderAccessor $propertyReaderAccessor,
        private MessageBuilder $messageBuilder,
        private string $handlerName,
    ) {
    }

    public function convertToMessage(Message $requestMessage, mixed $result): ?Message
    {
        $handledMessage = $this->callAggregateResultToMessageConverter->convertToMessage($requestMessage, null);
        if ($result === null) {
            return $handledMessage;
        }

        $this->assertReplacesTheLoadedAggregate($requestMessage->getHeaders()->get(AggregateMessage::CALLED_AGGREGATE_INSTANCE), $result);

        return $this->messageBuilder->fromMessage($handledMessage)
            ->setHeader(AggregateMessage::CALLED_AGGREGATE_INSTANCE, $result)
            ->build();
    }

    private function assertReplacesTheLoadedAggregate(object $loadedAggregate, mixed $nextState): void
    {
        if (! $nextState instanceof $loadedAggregate) {
            throw InvalidArgumentException::create(sprintf(
                '%s has to return the next state of %s, but the result is %s. Return an object of the same class from the handler, and the result of proceed() from every #[Around] interceptor.',
                $this->handlerName,
                $loadedAggregate::class,
                get_debug_type($nextState),
            ), ModellingErrorCode::NextStateOfAnotherClass);
        }

        $loadedIdentifiers = $this->identifiersOf($loadedAggregate);
        $returnedIdentifiers = $this->identifiersOf($nextState);
        if ($loadedIdentifiers === $returnedIdentifiers) {
            return;
        }

        throw InvalidArgumentException::create(sprintf(
            '%s was called on identifiers %s, but returned a state with identifiers %s. A returned state replaces the one that was loaded, so its identifiers cannot change. Pass the identifiers on unchanged, or, to create another aggregate, record an event or send a command handled by a static factory method.',
            $this->handlerName,
            json_encode($loadedIdentifiers),
            json_encode($returnedIdentifiers),
        ), ModellingErrorCode::NextStateWithChangedIdentifiers);
    }

    /**
     * @return array<string, mixed>
     */
    private function identifiersOf(object $aggregate): array
    {
        return SaveAggregateServiceTemplate::getAggregateIds(
            propertyReaderAccessor: $this->propertyReaderAccessor,
            metadata: [],
            aggregate: $aggregate,
            aggregateDefinition: $this->aggregateClassDefinition,
            throwOnNoIdentifier: false,
        );
    }
}
