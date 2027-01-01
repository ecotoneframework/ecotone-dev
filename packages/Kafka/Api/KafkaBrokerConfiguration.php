<?php

declare(strict_types=1);

namespace Ecotone\Api\Kafka;

/**
 * licence Enterprise
 *
 * Use requires an Ecotone Enterprise licence (see LICENSE-ENTERPRISE; trial: https://ecotone.tech/pricing).
 */
final class KafkaBrokerConfiguration
{
    /**
     * @param string[] $bootstrapServers
     */
    public function __construct(
        public readonly array $bootstrapServers,
    ) {
    }

    /**
     * @param string[] $bootstrapServers
     */
    public static function createWithDefaults(array $bootstrapServers = ['localhost:9092']): self
    {
        return new self($bootstrapServers);
    }
}
