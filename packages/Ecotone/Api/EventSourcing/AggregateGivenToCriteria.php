<?php

declare(strict_types=1);

namespace Ecotone\Api\EventSourcing;

/**
 * licence Enterprise
 *
 * Use requires an Ecotone Enterprise licence (see LICENSE-ENTERPRISE; trial: https://ecotone.tech/pricing).
 */
final readonly class AggregateGivenToCriteria
{
    /**
     * @param class-string $aggregateClass
     * @param array<string|int, ?string> $identifiers
     */
    public function __construct(
        public string $aggregateClass,
        public array $identifiers,
    ) {
    }
}
