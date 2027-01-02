<?php

declare(strict_types=1);

namespace Ecotone\Test\Flow\Fixture;

use Ecotone\Api\Attribute\NamedEvent;

/**
 * licence Apache-2.0
 */
#[NamedEvent('flow_wallet.credited')]
final readonly class FlowWalletCredited
{
    public function __construct(public string $walletId, public int $amount)
    {
    }
}
