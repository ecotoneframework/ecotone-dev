<?php

declare(strict_types=1);

namespace Ecotone\EventSourcing\Console;

use Ecotone\Api\Attribute\ConsoleCommand;
use Ecotone\Api\Attribute\ConsoleParameterOption;
use Ecotone\Api\Console\ConsoleCommandResultSet;
use Ecotone\EventSourcing\Dbal\DbalEventStore;
use Ecotone\EventSourcing\Dbal\Tag\TagSchemaVerifier;
use Ecotone\EventSourcing\StreamTableRegistry;
use Ecotone\EventSourcing\Tagging\DynamicConsistencyBoundaryDisabled;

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
final class TagVerifySchemaConsoleCommand
{
    public function __construct(
        private DbalEventStore $eventStore,
        private StreamTableRegistry $streamTableRegistry,
        private TagSchemaVerifier $verifier,
        private bool $dynamicConsistencyBoundaryEnabled,
    ) {
    }

    #[ConsoleCommand('ecotone:event-store:verify-schema', 'Checks the tag tables\' primary keys/collation and, for given legacy streams, that aggregate NOT NULL constraints are relaxed')]
    public function verify(
        #[ConsoleParameterOption] array $legacyStream = [],
    ): ConsoleCommandResultSet {
        if (! $this->dynamicConsistencyBoundaryEnabled) {
            throw DynamicConsistencyBoundaryDisabled::exception();
        }

        $problems = [];
        $connectionReferenceNames = $this->streamTableRegistry->connectionReferenceNames();
        foreach ($connectionReferenceNames as $connectionReferenceName) {
            $connection = $this->eventStore->getConnectionForStream($this->streamTableRegistry->streamNamesOn($connectionReferenceName)[0]);
            $found = [
                ...$this->verifier->verifyTagTables($connection),
                ...$this->verifier->verifyLegacyStreamTables($connection, $this->tablesOn($connectionReferenceName, $legacyStream)),
            ];
            $place = count($connectionReferenceNames) === 1 ? '' : "On connection '{$connectionReferenceName}': ";
            $problems = [...$problems, ...array_map(static fn (string $problem): string => $place . $problem, $found)];
        }

        if ($problems === []) {
            return ConsoleCommandResultSet::create(['Status'], [['Schema is consistent with the DCB tag-table requirements.']]);
        }

        return ConsoleCommandResultSet::create(['Problem and fix'], array_map(static fn (string $problem) => [$problem], $problems));
    }

    /**
     * @param string[] $tableNames
     * @return string[]
     */
    private function tablesOn(string $connectionReferenceName, array $tableNames): array
    {
        $tablesOfStreams = $this->streamTableRegistry->tablesFor($connectionReferenceName);
        if (! $this->streamTableRegistry->isDefaultConnection($connectionReferenceName)) {
            return array_values(array_intersect($tableNames, $tablesOfStreams));
        }

        $tablesElsewhere = array_merge(...array_map($this->streamTableRegistry->tablesFor(...), $this->streamTableRegistry->connectionReferenceNames()));

        return array_values(array_filter($tableNames, static fn (string $tableName): bool => in_array($tableName, $tablesOfStreams, true) || ! in_array($tableName, $tablesElsewhere, true)));
    }
}
