<?php

declare(strict_types=1);

namespace Ecotone\Dbal\ObjectManager;

use Doctrine\ORM\Mapping\Entity;
use Ecotone\Api\Dbal\ExtensionObject\DbalConfiguration;
use Ecotone\Messaging\Config\Container\Definition;
use Ecotone\Messaging\Config\Container\MessagingContainerBuilder;
use Ecotone\Messaging\Config\Container\Reference;
use Ecotone\Messaging\Handler\ClassDefinition;
use Ecotone\Messaging\Handler\Type;
use Ecotone\Modelling\RepositoryChangingLoadedObject;

/**
 * licence Apache-2.0
 */
class DoctrineORMRepositoryBuilder implements RepositoryChangingLoadedObject
{
    public const STORAGE_NAME = 'Doctrine ORM';

    public function __construct(private DbalConfiguration $dbalConfiguration)
    {
    }

    public function canHandle(string $aggregateClassName): bool
    {
        if (is_null($this->dbalConfiguration->doctrineORMClasses)) {
            return false;
        }

        return in_array($aggregateClassName, $this->dbalConfiguration->doctrineORMClasses);
    }

    public function changesLoadedObjectOf(ClassDefinition $aggregateClass): bool
    {
        if ($this->dbalConfiguration->doctrineORMClasses !== null) {
            return $this->canHandle($aggregateClass->getClassType()->toString());
        }

        return class_exists(Entity::class) && $aggregateClass->hasClassAnnotation(Type::attribute(Entity::class));
    }

    public function getStorageName(): string
    {
        return self::STORAGE_NAME;
    }

    public function howToStoreElsewhere(): string
    {
        return self::howToTakeAClassOut(areClassesNamed: $this->dbalConfiguration->doctrineORMClasses !== null);
    }

    public static function howToTakeAClassOut(bool $areClassesNamed): string
    {
        return $areClassesNamed
            ? 'remove the class from the list given to DbalConfiguration::withDoctrineORMRepositories(true, [...])'
            : 'remove the Doctrine ORM mapping of the class, or name only the classes Doctrine ORM keeps in DbalConfiguration::withDoctrineORMRepositories(true, [...])';
    }

    public function compile(MessagingContainerBuilder $builder): Definition
    {
        return new Definition(ManagerRegistryRepository::class, [
            new Reference($this->dbalConfiguration->doctrineORMRepositoryConnectionReference),
            $this->dbalConfiguration->doctrineORMClasses,
            $this->dbalConfiguration->flushDuringPersisting,
        ]);
    }
}
