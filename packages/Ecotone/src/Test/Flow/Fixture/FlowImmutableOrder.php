<?php

declare(strict_types=1);

namespace Ecotone\Test\Flow\Fixture;

use Ecotone\Api\Attribute\Aggregate;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Identifier;
use Ecotone\Api\Modelling\WithImmutableEvents;

/**
 * licence Apache-2.0
 */
#[Aggregate]
final readonly class FlowImmutableOrder
{
    use WithImmutableEvents;

    public function __construct(
        #[Identifier] public string $orderId,
        public bool $cancelled,
    ) {
    }

    #[CommandHandler('immutable_order.create', endpointId: 'immutable_order.creating')]
    public static function create(array $command): self
    {
        return (new self($command['orderId'], false))->recordThat(new FlowOrderPlaced($command['orderId']));
    }

    #[CommandHandler('immutable_order.cancel', endpointId: 'immutable_order.cancelling')]
    public function cancel(): self
    {
        return (new self($this->orderId, true))->recordThat(new FlowOrderCancelled($this->orderId));
    }
}
