<?php

declare(strict_types=1);

namespace Ecotone\Tempest;

use Ecotone\Api\Tempest\ErrorCode\TempestErrorCode;
use Ecotone\Messaging\Config\ConfigurationException;
use Ecotone\Modelling\AggregateFlow\SaveAggregate\AggregateResolver\AggregateClassDefinition;

use function implode;
use function sprintf;

use Tempest\Database\IsDatabaseModel;

/**
 * licence Apache-2.0
 */
final class TempestModelIdentifier
{
    public static function assertHasOneIdentifier(AggregateClassDefinition $aggregateClassDefinition): void
    {
        if (! $aggregateClassDefinition->hasSeveralIdentifiers()) {
            return;
        }

        throw ConfigurationException::create(sprintf(
            '%1$s is stored as a Tempest model and has several identifiers: %2$s. Tempest finds a model by one primary key, so all but one of them would be ignored and another record could be loaded. '
            . 'Either keep one #[Identifier], the primary key of the model, and leave the other values as plain properties without #[Identifier], '
            . 'or store it with your own #[Repository] implementing StateStoredRepository, which is asked before Tempest: its canHandle() has to return true for this class, '
            . 'or remove the %3$s trait from the class and use the document store (DbalConfiguration::withDocumentStore(enableDocumentStoreStateStoredRepository: true)).',
            $aggregateClassDefinition->getClassName(),
            implode(', ', $aggregateClassDefinition->getIdentifierNames()),
            IsDatabaseModel::class,
        ), TempestErrorCode::TempestModelWithSeveralIdentifiers);
    }
}
