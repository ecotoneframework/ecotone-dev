<?php

declare(strict_types=1);

namespace Test\Ecotone\Tempest\Hardening\Fixture\ModelReturningNextState;

use Ecotone\Api\Attribute\Aggregate;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Identifier;
use Tempest\Database\IsDatabaseModel;

/**
 * licence Apache-2.0
 */
#[Aggregate]
final class RenamedBasket
{
    use IsDatabaseModel;

    #[Identifier]
    public string $basketId;

    #[CommandHandler('renamed_basket.rename')]
    public function rename(): self
    {
        return $this;
    }
}
