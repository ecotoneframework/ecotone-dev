<?php

declare(strict_types=1);

namespace Ecotone\Modelling\AggregateFlow\CallAggregate;

use Ecotone\Api\ErrorCode\ModellingErrorCode;
use Ecotone\Api\ExtensionObject\MediaType;
use Ecotone\Api\Messaging\Message;
use Ecotone\Api\Messaging\MessageBuilder;
use Ecotone\Messaging\Handler\Enricher\PropertyPath;
use Ecotone\Messaging\Handler\Enricher\PropertyReaderAccessor;
use Ecotone\Messaging\Handler\Processor\MethodInvoker\ResultToMessageConverter;
use Ecotone\Messaging\Handler\Type;
use Ecotone\Messaging\Support\InvalidArgumentException;
use Ecotone\Modelling\AggregateMessage;

use function is_object;
use function sprintf;

/**
 * licence Apache-2.0
 */
final class CallAggregateResultToMessageConverter implements ResultToMessageConverter
{
    public function __construct(
        private ?Type                  $returnType,
        private PropertyReaderAccessor $propertyReaderAccessor,
        private bool                   $isCommandHandler,
        private bool                   $isFactoryMethod,
        private ?string                $aggregateVersionProperty,
        private MessageBuilder         $messageBuilder,
        private bool                   $isEventSourced,
        private string                 $handlerName,
    ) {
    }

    public function convertToMessage(Message $requestMessage, mixed $result): ?Message
    {
        $resultMessage = $this->messageBuilder->fromMessage($requestMessage);

        $resultType = Type::createFromVariable($result);
        if ($resultType->isIterable() && $this->returnType?->isCollection()) {
            $resultType = $this->returnType;
        }

        if ($this->isCommandHandler) {
            $calledAggregate = $requestMessage->getHeaders()->containsKey(AggregateMessage::CALLED_AGGREGATE_INSTANCE) ? $requestMessage->getHeaders()->get(AggregateMessage::CALLED_AGGREGATE_INSTANCE) : null;
            $this->assertNotAnUndeclaredNextState($calledAggregate, $result);
            $versionBeforeHandling = $requestMessage->getHeaders()->containsKey(AggregateMessage::TARGET_VERSION) ? $requestMessage->getHeaders()->get(AggregateMessage::TARGET_VERSION) : null;

            if (is_null($versionBeforeHandling) && $this->aggregateVersionProperty) {
                if ($this->isFactoryMethod) {
                    $versionBeforeHandling = 0;
                } else {
                    $versionBeforeHandling = $this->propertyReaderAccessor->getPropertyValue(PropertyPath::createWith($this->aggregateVersionProperty), $calledAggregate);
                    $versionBeforeHandling = is_null($versionBeforeHandling) ? 0 : $versionBeforeHandling;
                }

                $resultMessage = $resultMessage->setHeader(AggregateMessage::TARGET_VERSION, $versionBeforeHandling);
            }
        }

        if (! is_null($result)) {
            $resultMessage = $resultMessage
                ->setContentType(MediaType::createApplicationXPHPWithTypeParameter($resultType->toString()))
                ->setPayload($result)
            ;
        }

        if ($this->isCommandHandler && is_null($result)) {
            $resultMessage = $resultMessage->setHeader(AggregateMessage::NULL_EXECUTION_RESULT, true);
        }

        if ($this->isCommandHandler || ! is_null($result)) {
            return $resultMessage->build();
        }

        return null;
    }

    private function assertNotAnUndeclaredNextState(?object $calledAggregate, mixed $result): void
    {
        if ($calledAggregate === null || $this->isEventSourced || $this->isFactoryMethod || ! is_object($result) || $result::class !== $calledAggregate::class) {
            return;
        }

        throw InvalidArgumentException::create(sprintf(
            '%s returned an object of its own class without declaring it. Declare the return type self on a readonly class to have the returned object saved as the next state, or return void on a class that is not readonly and change $this instead. To create another %s, record an event or send a command handled by a static factory method.',
            $this->handlerName,
            $calledAggregate::class,
        ), ModellingErrorCode::AggregateReturnedUndeclaredNextState);
    }
}
