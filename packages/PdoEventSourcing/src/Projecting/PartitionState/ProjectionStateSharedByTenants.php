<?php

declare(strict_types=1);

namespace Ecotone\EventSourcing\Projecting\PartitionState;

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
        $this->readersOfTenantStreams->refuseWhenAmongThem(
            projectionName: $projectionName,
            isReadByStreamSourceOfTheApplication: fn (): bool => $this->container->get(StreamSourceRegistry::class)->isReadByUserlandSource($projectionName),
        );
    }
}
