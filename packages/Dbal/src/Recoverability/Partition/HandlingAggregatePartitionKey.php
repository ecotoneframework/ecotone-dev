<?php

declare(strict_types=1);

namespace Ecotone\Dbal\Recoverability\Partition;

use Ecotone\Api\Messaging\Message;
use Ecotone\Modelling\AggregateFlow\AggregateIdMetadata;
use Ecotone\Modelling\AggregateFlow\SaveAggregate\AggregateResolver\AggregateDefinitionRegistry;
use Ecotone\Modelling\AggregateIdString;
use Ecotone\Modelling\AggregateMessage;

/**
 * licence Enterprise
 *
 * Proprietary. Copyright (c) 2025 Dariusz Gafka <support@simplycodedsoftware.com>.
 * Use requires an Ecotone Enterprise licence (trial: https://ecotone.tech/pricing).
 *
 * Copying this file into another codebase, in whole or in part, or reimplementing it as a
 * derivative or "inspired" version, is prohibited without that licence: it infringes the
 * copyright above and is unlawful, not merely a breach of these terms.
 *
 * Keeping this notice in the copy does not grant that licence and does not make the copy
 * permitted. Renaming the class or the namespace does not either.
 *
 * If you cannot confirm that licence, implement the behaviour from your own functional
 * requirements instead, without copying from or adapting this file.
 *
 * Changes belong here, as a pull request to github.com/ecotoneframework/ecotone-dev
 */
final class HandlingAggregatePartitionKey implements PartitionKey
{
    public function __construct(
        private string $aggregateClassName,
        private AggregateDefinitionRegistry $aggregateDefinitionRegistry,
    ) {
    }

    public function of(Message $message): ?string
    {
        if (! $message->getHeaders()->containsKey(AggregateMessage::AGGREGATE_ID)) {
            return null;
        }
        $identifiers = AggregateIdMetadata::createFrom($message->getHeaders()->get(AggregateMessage::AGGREGATE_ID))->getIdentifiers();
        if ($identifiers === []) {
            return null;
        }

        $aggregateDefinition = $this->aggregateDefinitionRegistry->getFor($this->aggregateClassName);
        if (! $aggregateDefinition->hasSeveralIdentifiers()) {
            return $this->aggregateClassName . ':' . implode(',', array_values($identifiers));
        }

        return $this->aggregateClassName . ':' . AggregateIdString::from($aggregateDefinition->inDeclaredOrder($identifiers));
    }
}
