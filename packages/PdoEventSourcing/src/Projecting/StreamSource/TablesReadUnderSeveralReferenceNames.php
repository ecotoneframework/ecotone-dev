<?php

declare(strict_types=1);

namespace Ecotone\EventSourcing\Projecting\StreamSource;

use function array_keys;
use function count;

use Ecotone\EventSourcing\StreamTableRegistry;
use Ecotone\Messaging\Config\Container\DefinedObject;
use Ecotone\Messaging\Config\Container\Definition;
use Ecotone\Projecting\StreamFilter;

/**
 * licence Apache-2.0
 */
final class TablesReadUnderSeveralReferenceNames implements DefinedObject
{
    /**
     * @param array<string, string[]> $tableNamesByProjection
     */
    public function __construct(private array $tableNamesByProjection)
    {
    }

    /**
     * @param array<string, StreamFilter[]> $globalProjectionStreamFilters
     */
    public static function resolvedFrom(array $globalProjectionStreamFilters, StreamTableRegistry $streamTableRegistry): self
    {
        $tableNamesByProjection = [];
        foreach ($globalProjectionStreamFilters as $projectionName => $streamFilters) {
            $referenceNamesByTable = [];
            foreach ($streamFilters as $streamFilter) {
                $referenceNamesByTable[$streamTableRegistry->tableFor($streamFilter->streamName)][$streamTableRegistry->connectionReferenceFor($streamFilter->streamName)] = true;
            }

            $tableNames = array_keys(array_filter($referenceNamesByTable, static fn (array $referenceNames): bool => count($referenceNames) > 1));
            if ($tableNames !== []) {
                $tableNamesByProjection[$projectionName] = $tableNames;
            }
        }

        return new self($tableNamesByProjection);
    }

    /**
     * @return string[]
     */
    public function of(string $projectionName): array
    {
        return $this->tableNamesByProjection[$projectionName] ?? [];
    }

    public function getDefinition(): Definition
    {
        return new Definition(self::class, [$this->tableNamesByProjection]);
    }
}
