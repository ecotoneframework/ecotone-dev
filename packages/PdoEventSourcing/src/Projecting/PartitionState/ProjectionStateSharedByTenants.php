<?php

declare(strict_types=1);

namespace Ecotone\EventSourcing\Projecting\PartitionState;

use Ecotone\Projecting\ProjectionStateStorageRegistry;
use Ecotone\Projecting\StreamSourceRegistry;
use Psr\Container\ContainerInterface;

/**
 * licence Apache-2.0
 */
final class ProjectionStateSharedByTenants
{
    public function __construct(
        private ReadersOfTenantStreams $readersOfTenantStreams,
        private ContainerInterface $container,
    ) {
    }

    public function refuse(string $projectionName): void
    {
        $this->readersOfTenantStreams->refuseAllWhenAmongThem(
            projectionName: $projectionName,
            isReadByStreamSourceOfTheApplication: fn (string $projectionName): bool => $this->container->get(StreamSourceRegistry::class)->isReadByUserlandSource($projectionName),
            isStateKeptByTheApplication: fn (string $projectionName): bool => $this->container->get(ProjectionStateStorageRegistry::class)->isKeptByUserlandStorage($projectionName),
        );
    }
}
