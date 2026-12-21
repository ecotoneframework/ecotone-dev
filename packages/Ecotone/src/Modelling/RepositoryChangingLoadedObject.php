<?php

declare(strict_types=1);

namespace Ecotone\Modelling;

use Ecotone\Messaging\Handler\ClassDefinition;

/**
 * licence Apache-2.0
 */
interface RepositoryChangingLoadedObject extends RepositoryBuilder
{
    public function changesLoadedObjectOf(ClassDefinition $aggregateClass): bool;

    public function getStorageName(): string;

    public function howToStoreElsewhere(): string;
}
