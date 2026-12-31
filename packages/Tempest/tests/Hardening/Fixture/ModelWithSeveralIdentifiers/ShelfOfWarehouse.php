<?php

declare(strict_types=1);

namespace Test\Ecotone\Tempest\Hardening\Fixture\ModelWithSeveralIdentifiers;

use Ecotone\Api\Attribute\Aggregate;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Identifier;
use Tempest\Database\IsDatabaseModel;

/**
 * licence Apache-2.0
 */
#[Aggregate]
final class ShelfOfWarehouse
{
    use IsDatabaseModel;

    #[Identifier]
    public string $warehouseId;

    #[Identifier]
    public string $shelfId;

    #[CommandHandler('shelf.empty')]
    public function empty(): void
    {
    }
}
