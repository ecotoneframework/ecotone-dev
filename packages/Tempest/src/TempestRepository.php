<?php

declare(strict_types=1);

namespace Ecotone\Tempest;

use Ecotone\Api\Modelling\StateStoredRepository;
use Ecotone\Modelling\AggregateFlow\SaveAggregate\AggregateResolver\AggregateDefinitionRegistry;

/**
 * licence Apache-2.0
 */
final class TempestRepository implements StateStoredRepository
{
    public function __construct(private AggregateDefinitionRegistry $aggregateDefinitionRegistry)
    {
    }

    public function canHandle(string $aggregateClassName): bool
    {
        return TempestModel::isUsedBy($aggregateClassName);
    }

    public function findBy(string $aggregateClassName, array $identifiers): ?object
    {
        TempestModelIdentifier::assertHasOneIdentifier($this->aggregateDefinitionRegistry->getFor($aggregateClassName));

        return $aggregateClassName::findById(array_pop($identifiers));
    }

    public function save(array $identifiers, object $aggregate, array $metadata, ?int $versionBeforeHandling): void
    {
        TempestModelIdentifier::assertHasOneIdentifier($this->aggregateDefinitionRegistry->getFor($aggregate::class));

        $aggregate->save();
    }
}
