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
    public function __construct(
        private array $userlandStorages,
        private array $builtinStorages,
    ) {
    }

    public function getFor(string $projectionName): ProjectionStateStorage
    {
        foreach ($this->userlandStorages as $storage) {
            if ($storage->canHandle($projectionName)) {
                return $storage;
            }
        }

        foreach ($this->builtinStorages as $storage) {
            if ($storage->canHandle($projectionName)) {
                return $storage;
            }
        }

        throw InvalidArgumentException::create("No projection state storage found for projection: {$projectionName}", ProjectingErrorCode::StateStorageNotFound);
    }
}
