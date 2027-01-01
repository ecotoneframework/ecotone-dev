<?php

declare(strict_types=1);

namespace Test\Ecotone\Dbal\Fixture\ORM\SeveralIdentifiers;

use Doctrine\ORM\Mapping as ORM;
use Ecotone\Api\Attribute\Aggregate;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Identifier;
use Ecotone\Api\Attribute\QueryHandler;

#[ORM\Entity]
#[ORM\Table(name: 'warehouse_shelves')]
#[Aggregate]
/**
 * licence Apache-2.0
 */
class WarehouseShelf
{
    #[ORM\Column(name: 'amount', type: 'integer')]
    private int $amount = 0;

    private function __construct(
        #[ORM\Id] #[ORM\Column(name: 'warehouse_id', type: 'string', length: 50)] #[Identifier] private string $warehouseId,
        #[ORM\Id] #[ORM\Column(name: 'shelf_id', type: 'string', length: 50)] #[Identifier] private string $shelfId,
    ) {
    }

    #[CommandHandler('warehouseShelf.add')]
    public static function add(array $command): self
    {
        return new self($command['warehouseId'], $command['shelfId']);
    }

    #[CommandHandler('warehouseShelf.store')]
    public function store(int $amount): void
    {
        $this->amount += $amount;
    }

    #[QueryHandler('warehouseShelf.amount')]
    public function amount(): int
    {
        return $this->amount;
    }
}
