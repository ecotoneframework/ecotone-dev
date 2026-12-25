<?php

/*
 * licence Apache-2.0
 */
declare(strict_types=1);

namespace Ecotone\Projecting\InMemory;

use Ecotone\Api\ErrorCode\ProjectingErrorCode;
use Ecotone\Messaging\Support\InvalidArgumentException;
use Ecotone\Projecting\ProjectingManager;
use Ecotone\Projecting\ProjectionRegistry;

use function sprintf;

class InMemoryProjectionRegistry implements ProjectionRegistry
{
    /**
     * @param array<string, ProjectingManager> $projectionManagers key is projection name
     */
    public function __construct(
        private array $projectionManagers,
    ) {
    }

    public function has(string $id): bool
    {
        return isset($this->projectionManagers[$id]);
    }

    public function get(string $id): ProjectingManager
    {
        if (! $this->has($id)) {
            throw InvalidArgumentException::create(sprintf('Projection with name "%s" does not exist', $id), ProjectingErrorCode::ProjectionNotRegistered);
        }

        return $this->projectionManagers[$id];
    }

    public function projectionNames(): iterable
    {
        return array_keys($this->projectionManagers);
    }
}
