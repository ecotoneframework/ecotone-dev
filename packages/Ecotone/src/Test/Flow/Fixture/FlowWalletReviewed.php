<?php

declare(strict_types=1);

namespace Ecotone\Test\Flow\Fixture;

use Ecotone\Api\Attribute\EventTag;

/**
 * licence Apache-2.0
 */
final readonly class FlowWalletReviewed
{
    public function __construct(#[EventTag('wallet')] public string $walletId, public int $balance)
    {
    }
}
