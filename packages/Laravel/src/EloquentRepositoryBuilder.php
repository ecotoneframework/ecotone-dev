<?php

namespace Ecotone\Laravel;

use Ecotone\Messaging\Config\Container\Definition;
use Ecotone\Messaging\Config\Container\MessagingContainerBuilder;
use Ecotone\Messaging\Config\Container\Reference;
use Ecotone\Messaging\Handler\ClassDefinition;
use Ecotone\Messaging\Handler\Enricher\PropertyReaderAccessor;
use Ecotone\Modelling\AggregateFlow\SaveAggregate\AggregateResolver\AggregateClassDefinition;
use Ecotone\Modelling\AggregateFlow\SaveAggregate\AggregateResolver\AggregateDefinitionRegistry;
use Ecotone\Modelling\RepositoryChangingLoadedObject;
use Ecotone\Modelling\RepositoryStoringByPrimaryKey;
use Illuminate\Database\Eloquent\Model;

/**
 * licence Apache-2.0
 */
final class EloquentRepositoryBuilder implements RepositoryChangingLoadedObject, RepositoryStoringByPrimaryKey
{
    public function canHandle(string $aggregateClassName): bool
    {
        return is_subclass_of($aggregateClassName, Model::class);
    }

    public function changesLoadedObjectOf(ClassDefinition $aggregateClass): bool
    {
        return $this->canHandle($aggregateClass->getClassType()->toString());
    }

    public function assertHasOneIdentifier(AggregateClassDefinition $aggregateClassDefinition): void
    {
        if ($this->canHandle($aggregateClassDefinition->getClassName())) {
            EloquentModelIdentifier::assertHasOneIdentifier($aggregateClassDefinition);
        }
    }

    public function getStorageName(): string
    {
        return 'Eloquent';
    }

    public function howToStoreElsewhere(): string
    {
        return 'stop extending ' . Model::class;
    }

    public function compile(MessagingContainerBuilder $builder): Definition|Reference
    {
        return new Definition(EloquentRepository::class, [
            Reference::to(AggregateDefinitionRegistry::class),
            Reference::to(PropertyReaderAccessor::class),
        ]);
    }
}
