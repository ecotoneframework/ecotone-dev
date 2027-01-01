<?php

declare(strict_types=1);

namespace Ecotone\Laravel;

use Ecotone\Api\Laravel\ErrorCode\LaravelErrorCode;
use Ecotone\Messaging\Config\ConfigurationException;
use Ecotone\Modelling\AggregateFlow\SaveAggregate\AggregateResolver\AggregateClassDefinition;
use Illuminate\Database\Eloquent\Model;

use function implode;
use function sprintf;

/**
 * licence Apache-2.0
 */
final class EloquentModelIdentifier
{
    public static function assertHasOneIdentifier(AggregateClassDefinition $aggregateClassDefinition): void
    {
        if (! $aggregateClassDefinition->hasSeveralIdentifiers()) {
            return;
        }

        throw ConfigurationException::create(sprintf(
            '%1$s is stored as an Eloquent model and has several identifiers: %2$s. Eloquent finds a model by one primary key, so all but one of them would be ignored and another record could be loaded. '
            . 'Either keep one identifier, the primary key of the model, and leave the other values as plain attributes without #[Identifier] or #[IdentifierMethod], '
            . 'or store it with your own #[Repository] implementing StateStoredRepository, which is asked before Eloquent: its canHandle() has to return true for this class, '
            . 'or stop extending %3$s and use the document store (DbalConfiguration::withDocumentStore(enableDocumentStoreStateStoredRepository: true)).',
            $aggregateClassDefinition->getClassName(),
            implode(', ', $aggregateClassDefinition->getIdentifierNames()),
            Model::class,
        ), LaravelErrorCode::EloquentModelWithSeveralIdentifiers);
    }
}
