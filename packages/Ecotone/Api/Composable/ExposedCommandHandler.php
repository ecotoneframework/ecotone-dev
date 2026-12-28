<?php

declare(strict_types=1);

namespace Ecotone\Api\Composable;

/**
 * licence Enterprise
 *
 * Use requires an Ecotone Enterprise licence (see LICENSE-ENTERPRISE; trial: https://ecotone.tech/pricing).
 */
final class ExposedCommandHandler
{
    private function __construct(public readonly string $endpointId, public readonly ?string $channelName)
    {
    }

    public static function create(string $endpointId, ?string $channelName = null): self
    {
        return new self($endpointId, $channelName);
    }
}
