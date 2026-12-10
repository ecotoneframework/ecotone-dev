<?php

namespace Ecotone\Modelling\EventSourcingExecutor;

use function array_map;

use Ecotone\Api\EventSourcing\Event;
use Ecotone\Api\Messaging\MessageBuilder;
use Ecotone\Messaging\Handler\Type;
use Ecotone\Messaging\Support\Assert;
use Ecotone\Modelling\ApplyMethod;

/**
 * licence Apache-2.0
 */
final class ApplyMethodExecutor
{
    public const CURRENT_STATE_HEADER = 'ecotone_modelling_apply_current_state';

    /**
     * @param ApplyMethod[] $applyMethods
     */
    public function __construct(
        private string $aggregateClassName,
        private array $applyMethods,
        private AggregateMethodInvoker $aggregateMethodInvoker,
        private MessageBuilder $messageBuilder,
        private ?string $initStateMethodName,
    ) {
    }

    /**
     * @return string[]
     */
    public function handledEventTypeNames(): array
    {
        return array_map(
            static fn (ApplyMethod $method): string => $method->handledEventType()->toString(),
            $this->applyMethods,
        );
    }

    /**
     * @param Event[] $events
     */
    public function fill(array $events, ?object $existingAggregate): object
    {
        $aggregate = $existingAggregate ?? $this->stateBeforeTheFirstEvent();
        foreach ($events as $event) {
            $eventPayload = null;
            $metadata = [];
            if ($event instanceof Event) {
                $eventPayload = $event->getPayload();
                Assert::isObject($eventPayload, 'Event returned by repository should be deserialized objects. Got: ' . Type::createFromVariable($eventPayload)->toString());
                $metadata  = $event->metadata;
            } else {
                Assert::isObject($event, 'Event returned by repository should be deserialized objects. Got: ' . Type::createFromVariable($event)->toString());
                $eventPayload = $event;
            }

            foreach ($this->applyMethods as $applyMethod) {
                if (! $applyMethod->canHandle($eventPayload)) {
                    continue;
                }

                if ($applyMethod->receivesCurrentState()) {
                    $aggregate = $this->aggregateMethodInvoker->executeMethod(
                        $aggregate,
                        $applyMethod,
                        $this->messageBuilder->withPayload($eventPayload)
                            ->setMultipleHeaders($metadata)
                            ->setHeader(self::CURRENT_STATE_HEADER, $aggregate)
                            ->build(),
                    );

                    continue;
                }

                $this->aggregateMethodInvoker->executeMethod(
                    $aggregate,
                    $applyMethod,
                    $this->messageBuilder->withPayload($eventPayload)->setMultipleHeaders($metadata)->build(),
                );
            }
        }

        return $aggregate;
    }

    private function stateBeforeTheFirstEvent(): object
    {
        return $this->initStateMethodName === null
            ? new $this->aggregateClassName()
            : $this->aggregateClassName::{$this->initStateMethodName}();
    }
}
