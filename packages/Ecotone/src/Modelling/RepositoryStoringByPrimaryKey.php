<?php

declare(strict_types=1);

namespace Ecotone\Modelling;

use Ecotone\Modelling\AggregateFlow\SaveAggregate\AggregateResolver\AggregateClassDefinition;

/**
 * licence Apache-2.0
 */
interface RepositoryStoringByPrimaryKey extends RepositoryBuilder
{
    public function assertHasOneIdentifier(AggregateClassDefinition $aggregateClassDefinition): void;
}
