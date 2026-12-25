<?php

/*
 * licence Apache-2.0
 */
declare(strict_types=1);

namespace Ecotone\Projecting;

use Ecotone\Api\ErrorCode\ProjectingErrorCode;
use Ecotone\Messaging\Support\InvalidArgumentException;

final class PartitionProviderRegistry
{
    /**
     * @param PartitionProvider[] $providers
     */
    public function __construct(
        private array $providers,
    ) {
    }

    public function getPartitionProviderFor(string $projectionName): PartitionProvider
    {
        foreach ($this->providers as $provider) {
            if ($provider->canHandle($projectionName)) {
                return $provider;
            }
        }

        throw InvalidArgumentException::create("No partition provider found for projection: {$projectionName}", ProjectingErrorCode::PartitionProviderNotFound);
    }
}
