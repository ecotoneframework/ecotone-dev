<?php

declare(strict_types=1);

namespace Ecotone\EventSourcing\Dbal\Tag;

use Closure;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Ecotone\Api\EventSourcing\ErrorCode\DbalEventSourcingErrorCode;
use Ecotone\EventSourcing\Database\TagTableManager;
use Ecotone\EventSourcing\StreamTableRegistry;
use Ecotone\Messaging\Config\ConfigurationException;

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
final class DbalTagTables
{
    public function __construct(
        private readonly TagTableManager $tagTableManager,
        private readonly StreamTableRegistry $streamTableRegistry,
    ) {
    }

    /**
     * @template T
     * @param Closure(): T $operation
     * @return T
     */
    public function raisingMissingTablesInstruction(string $streamName, Closure $operation): mixed
    {
        try {
            return $operation();
        } catch (TableNotFoundException) {
            throw $this->missingTablesException($streamName);
        }
    }

    public function missingTablesException(string $streamName): ConfigurationException
    {
        $streamConnectionReferenceName = $this->streamTableRegistry->connectionReferenceFor($streamName);
        if ($this->tagTableManager->isSetUpOn($streamConnectionReferenceName)) {
            return ConfigurationException::create($this->tagTableManager->getMissingTableInstructions(), DbalEventSourcingErrorCode::TagTablesMissing);
        }

        return ConfigurationException::create(
            $this->tagTableManager->getTaggedEventOnOtherConnectionInstructions(streamName: $streamName, streamConnectionReferenceName: $streamConnectionReferenceName),
            DbalEventSourcingErrorCode::TaggedEventOnOtherConnectionThanEventStore
        );
    }
}
