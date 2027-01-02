---
description: "Diagnose retries of an inventory reservation sent while placing an order"
tags: [ecotone-resiliency]
max_turns: 15
allowed_tools: [Read, Glob, Grep, Skill]
---
My Ecotone 2.0 Enterprise app uses Doctrine DBAL with the default command bus retry settings. We configured
`MultiTenantConfiguration::createWithDefaultConnection(tenantHeaderName: 'tenant', tenantToConnectionMapping: ['north' => 'inventory'], defaultConnectionName: 'orders')`.
The two connections point to separate PostgreSQL databases. A controller runs this on the registered orders connection.

```php
$orders->transactional(function () use ($orders, $commandBus) {
    $orders->insert('orders', ['id' => 42]);
    $commandBus->sendWithRouting('placeOrder', 42);
});
```

Here are the handlers. The reservation writes on the inventory connection and throws on its first attempt. A later call would succeed.

```php
use Doctrine\DBAL\Connection;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Reference;
use Ecotone\Api\Attribute\WithoutDatabaseTransaction;
use Ecotone\Api\Dbal\Attribute\CurrentConnection;
use Ecotone\Api\Gateway\CommandBus;

final class Orders
{
    private int $calls = 0;

    #[WithoutDatabaseTransaction]
    #[CommandHandler('placeOrder')]
    public function placeOrder(int $orderId, #[Reference] CommandBus $bus): void
    {
        $bus->sendWithRouting(routingKey: 'reserveStock', command: $orderId, metadata: ['tenant' => 'north']);
    }

    #[CommandHandler('reserveStock')]
    public function reserveStock(int $orderId, #[CurrentConnection] Connection $inventory): void
    {
        $inventory->insert('reservations', ['order_id' => $orderId]);
        if (++$this->calls === 1) {
            throw new RuntimeException('Inventory temporarily unavailable');
        }
    }
}
```

Will Ecotone retry this reservation automatically? Explain what happens to both writes on the first failure and where
I should retry this particular failure. Can the two databases commit atomically just because the calls are nested?
