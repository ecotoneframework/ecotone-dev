<?php

declare(strict_types=1);

namespace Ecotone\EventSourcing\Projecting;

use Ecotone\Api\EventSourcing\ErrorCode\DbalProjectingErrorCode;
use Ecotone\EventSourcing\Database\TagTableManager;
use Ecotone\EventSourcing\Tagging\TagConnections;
use Ecotone\Messaging\Config\ConfigurationException;
use Ecotone\Messaging\Config\Container\Definition;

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
final readonly class TagPartitionSource
{
    public function __construct(public string $streamName, private string $missingTables)
    {
    }

    /**
     * @return array<string, Definition>
     */
    public static function definitionsFor(TagConnections $connections, ?string $consoleInvocationPrefix): array
    {
        $sources = [];
        foreach ($connections->connectionNames() as $connection) {
            $tables = new TagTableManager(isUsed: true, connectionReferenceName: $connection, consoleInvocationPrefix: $consoleInvocationPrefix);
            $sources[$connection] = new Definition(self::class, [$connections->streamOn($connection), $tables->getMissingTableInstructions()]);
        }

        return $sources;
    }

    public function missingTagTables(): ConfigurationException
    {
        return ConfigurationException::create($this->missingTables, DbalProjectingErrorCode::TagTableMissing);
    }
}
