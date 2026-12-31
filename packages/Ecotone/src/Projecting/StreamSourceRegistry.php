<?php

/*
 * licence Apache-2.0
 */
declare(strict_types=1);

namespace Ecotone\Projecting;

use Ecotone\Api\ErrorCode\ProjectingErrorCode;
use Ecotone\Messaging\Support\InvalidArgumentException;

final class StreamSourceRegistry
{
    /**
     * @param StreamSource[] $userlandSources
     */
    public function __construct(
        private array $userlandSources,
        private array $builtinSources,
    ) {
    }

    public function getFor(string $projectionName): StreamSource
    {
        return $this->firstHandling($this->userlandSources, $projectionName)
            ?? $this->firstHandling($this->builtinSources, $projectionName)
            ?? throw InvalidArgumentException::create("No stream source found for projection: {$projectionName}", ProjectingErrorCode::StreamSourceNotFound);
    }

    public function isReadByUserlandSource(string $projectionName): bool
    {
        return $this->firstHandling($this->userlandSources, $projectionName) !== null;
    }

    /**
     * @param StreamSource[] $sources
     */
    private function firstHandling(array $sources, string $projectionName): ?StreamSource
    {
        foreach ($sources as $source) {
            if ($source->canHandle($projectionName)) {
                return $source;
            }
        }

        return null;
    }
}
