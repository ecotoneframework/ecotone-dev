<?php

declare(strict_types=1);

namespace Ecotone\Api\Modelling;

use Ecotone\Api\Attribute\AggregateEvents;
use Ecotone\Modelling\ImmutableEventsProperty;
use Ecotone\Modelling\ReadonlyObjectCopy;

/**
 * licence Apache-2.0
 */
trait WithImmutableEvents
{
    #[ImmutableEventsProperty]
    private readonly array $recordedEvents;

    public function recordThat(object $event): static
    {
        return ReadonlyObjectCopy::with($this, ['recordedEvents' => [...$this->recordedEvents(), $event]]);
    }

    /**
     * @return object[]
     */
    #[AggregateEvents]
    public function recordedEvents(): array
    {
        return $this->recordedEvents ?? [];
    }
}
