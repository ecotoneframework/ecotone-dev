<?php

declare(strict_types=1);

namespace Ecotone\Modelling\Config\Routing;

use Ecotone\Messaging\Config\Configuration;

/**
 * licence Apache-2.0
 */
interface BusRoutingExtension
{
    /**
     * @param array<string, class-string> $eventClassesByName
     */
    public function extend(Configuration $messagingConfiguration, BusRoutingMapBuilder $commandBusRouting, BusRoutingMapBuilder $eventBusRouting, array $eventClassesByName): void;

    public function hintForCommandWithoutHandler(): string;

    public function hintForQueryWithoutHandler(): string;
}
