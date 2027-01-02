<?php

declare(strict_types=1);

namespace Ecotone\Test\Flow\Fixture;

use Ecotone\Api\Attribute\Apply;
use Ecotone\Api\Attribute\DecisionModel;

/**
 * licence Apache-2.0
 */
#[DecisionModel(aggregate: FlowWallet::class)]
final class FlowWalletBalance
{
    public int $balance = 0;

    #[Apply]
    public function credited(FlowWalletCredited $event): void
    {
        $this->balance += $event->amount;
    }
}
