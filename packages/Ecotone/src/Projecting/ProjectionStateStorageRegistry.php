<?php

/*
 * licence Apache-2.0
 */
declare(strict_types=1);

namespace Ecotone\Projecting;

use Ecotone\Api\ErrorCode\ProjectingErrorCode;
use Ecotone\Messaging\Support\InvalidArgumentException;

final class ProjectionStateStorageRegistry
{
    /**
     * @param ProjectionStateStorage[] $userlandStorages
     * @param ProjectionStateStorage[] $builtinStorages
     */
    public function __construct(
        private array $userlandStorages,
        private array $builtinStorages,
    ) {
    }

    public function getFor(string $projectionName): ProjectionStateStorage
    {
        return $this->firstHandling($this->userlandStorages, $projectionName)
            ?? $this->firstHandling($this->builtinStorages, $projectionName)
            ?? throw InvalidArgumentException::create("No projection state storage found for projection: {$projectionName}", ProjectingErrorCode::StateStorageNotFound);
    }

    public function isKeptByUserlandStorage(string $projectionName): bool
    {
        return $this->firstHandling($this->userlandStorages, $projectionName) !== null;
    }

    /**
     * @param ProjectionStateStorage[] $storages
     */
    private function firstHandling(array $storages, string $projectionName): ?ProjectionStateStorage
    {
        foreach ($storages as $storage) {
            if ($storage->canHandle($projectionName)) {
                return $storage;
            }
        }

        return null;
    }
}
