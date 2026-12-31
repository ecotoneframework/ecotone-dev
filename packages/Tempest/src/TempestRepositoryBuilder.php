<?php

declare(strict_types=1);

namespace Ecotone\Tempest;

use Ecotone\Messaging\Config\Container\Definition;
use Ecotone\Messaging\Config\Container\MessagingContainerBuilder;
use Ecotone\Messaging\Config\Container\Reference;
use Ecotone\Messaging\Handler\ClassDefinition;
use Ecotone\Modelling\AggregateFlow\SaveAggregate\AggregateResolver\AggregateClassDefinition;
use Ecotone\Modelling\AggregateFlow\SaveAggregate\AggregateResolver\AggregateDefinitionRegistry;
use Ecotone\Modelling\RepositoryChangingLoadedObject;
use Ecotone\Modelling\RepositoryStoringByPrimaryKey;
use Tempest\Database\IsDatabaseModel;

/**
 * licence Apache-2.0
 */
final class TempestRepositoryBuilder implements RepositoryChangingLoadedObject, RepositoryStoringByPrimaryKey
{
    public function canHandle(string $aggregateClassName): bool
    {
        return TempestModel::isUsedBy($aggregateClassName);
    }

    public function changesLoadedObjectOf(ClassDefinition $aggregateClass): bool
    {
        return $this->canHandle($aggregateClass->getClassType()->toString());
    }

    public function assertHasOneIdentifier(AggregateClassDefinition $aggregateClassDefinition): void
    {
        if ($this->canHandle($aggregateClassDefinition->getClassName())) {
            TempestModelIdentifier::assertHasOneIdentifier($aggregateClassDefinition);
        }
    }

    public function getStorageName(): string
    {
        return 'Tempest';
    }

    public function howToStoreElsewhere(): string
    {
        return 'remove the ' . IsDatabaseModel::class . ' trait from the class';
    }

    public function compile(MessagingContainerBuilder $builder): Definition|Reference
    {
        return new Definition(TempestRepository::class, [Reference::to(AggregateDefinitionRegistry::class)]);
    }
}
