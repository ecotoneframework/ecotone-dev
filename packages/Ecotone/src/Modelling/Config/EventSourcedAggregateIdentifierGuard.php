<?php

declare(strict_types=1);

namespace Ecotone\Modelling\Config;

use Ecotone\Api\Attribute\EventSourcingSaga;
use Ecotone\Api\ErrorCode\ModellingErrorCode;
use Ecotone\Messaging\Config\ConfigurationException;
use Ecotone\Messaging\Handler\InterfaceToCallRegistry;
use Ecotone\Messaging\Handler\Type;
use Ecotone\Modelling\AggregateFlow\SaveAggregate\AggregateResolver\AggregateClassDefinition;

use function implode;
use function sprintf;

/**
 * licence Apache-2.0
 */
final class EventSourcedAggregateIdentifierGuard
{
    /**
     * @param AggregateClassDefinition[] $aggregateClassDefinitions
     */
    public static function assertEveryEventSourcedAggregateHasOneIdentifier(array $aggregateClassDefinitions, InterfaceToCallRegistry $interfaceToCallRegistry): void
    {
        foreach ($aggregateClassDefinitions as $aggregateClassDefinition) {
            if (! $aggregateClassDefinition->isEventSourced() || ! $aggregateClassDefinition->hasSeveralIdentifiers()) {
                continue;
            }

            $isSaga = $interfaceToCallRegistry->getClassDefinitionFor(Type::object($aggregateClassDefinition->getClassName()))->hasClassAnnotation(Type::attribute(EventSourcingSaga::class));

            throw ConfigurationException::create(sprintf(
                'Event-sourced %1$s %2$s has several identifiers: %3$s. Its events are stored and loaded under one aggregate id, so an event-sourced %1$s has exactly one identifier. '
                . 'Keep one #[Identifier] made of all the values, for example `#[Identifier] private string $id;` holding "warehouse-1:product-1", assign it in the #[Apply] method of the first event, and keep the values themselves as properties without #[Identifier]. '
                . 'If its state can be stored instead of its events, make it a state-stored %4$s, which can have several identifiers.',
                $isSaga ? 'saga' : 'aggregate',
                $aggregateClassDefinition->getClassName(),
                implode(', ', $aggregateClassDefinition->getIdentifierNames()),
                $isSaga ? '#[Saga]' : '#[Aggregate]',
            ), ModellingErrorCode::EventSourcedAggregateWithSeveralIdentifiers);
        }
    }
}
