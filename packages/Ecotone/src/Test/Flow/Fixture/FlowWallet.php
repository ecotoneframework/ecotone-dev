<?php

declare(strict_types=1);

namespace Ecotone\Test\Flow\Fixture;

use Ecotone\Api\Attribute\AggregateType;
use Ecotone\Api\Attribute\Apply;
use Ecotone\Api\Attribute\EventSourcingAggregate;
use Ecotone\Api\Attribute\Identifier;
use Ecotone\Api\Modelling\WithAggregateVersioning;

/**
 * licence Apache-2.0
 */
#[EventSourcingAggregate]
#[AggregateType('FlowWallet')]
final class FlowWallet
{
    use WithAggregateVersioning;

    #[Identifier]
    private string $walletId;

    #[Apply]
    public function credited(FlowWalletCredited $event): void
    {
        $this->walletId = $event->walletId;
    }
}
