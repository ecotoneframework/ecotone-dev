---
description: "Upgrading an event-sourced Symfony shop with a v1 projection, a v2 projection, a service activator and queued messages"
tags: [ecotone-upgrade-2]
max_turns: 30
allowed_tools: [Read, Glob, Grep, Skill]
---
/ecotone-skills:ecotone-upgrade-2

You cannot run anything here: the application is not in this directory, so work from what I paste. Prepare all the releases ahead and answer with (a) what you would record before you start, then per release (b) every changed or added file in full, (c) how you would prove nothing was lost, and (d) the deployment order I hand to operations. Don't ask questions.

PostgreSQL, Symfony 7, Doctrine Migrations, workers on the DBAL channels `projections` and `payments`, live data. `event_streams` holds:

| real_stream_name | stream_name |
|---|---|
| App\Wallet\Wallet | _cf6dfa35ee99d41d58a78580800a0785a959acdd |
| order_stream | _5988f638561bdc4cbeed3fee1db67197f19622f5 |

`config/packages/ecotone.yaml`:

```yaml
ecotone:
    serviceName: 'shop'
    defaultErrorChannel: 'errorChannel'
    skippedModulePackageNames: ['kafka', 'sqs', 'redis']
```

```php
namespace App\Wallet;

use Ecotone\Modelling\Attribute\{AggregateIdentifier, CommandHandler, EventSourcingAggregate, EventSourcingHandler};
use Ecotone\Modelling\WithAggregateVersioning;

#[EventSourcingAggregate]
final class Wallet
{
    use WithAggregateVersioning;

    #[AggregateIdentifier]
    private string $walletId;

    #[CommandHandler]
    public static function open(OpenWallet $command): array
    {
        return [new WalletWasOpened($command->walletId)];
    }

    #[CommandHandler]
    public function deposit(DepositMoney $command): array
    {
        return [new MoneyWasDeposited($this->walletId, $command->amount)];
    }

    #[EventSourcingHandler]
    public function opened(WalletWasOpened $event): void
    {
        $this->walletId = $event->walletId;
    }
}
```

```php
namespace App\Wallet;

use Doctrine\DBAL\Connection;
use Ecotone\EventSourcing\Attribute\Projection;
use Ecotone\Modelling\Attribute\EventHandler;

#[Projection('wallet_balance', fromStreams: Wallet::class)]
final class WalletBalanceProjection
{
    public function __construct(private Connection $connection) {}

    #[EventHandler]
    public function opened(WalletWasOpened $event): void
    {
        $this->connection->insert('wallet_balance', ['wallet_id' => $event->walletId, 'balance' => 0]);
    }

    #[EventHandler]
    public function deposited(MoneyWasDeposited $event): void
    {
        $this->connection->executeStatement('UPDATE wallet_balance SET balance = balance + ? WHERE wallet_id = ?', [$event->amount, $event->walletId]);
    }
}
```

```php
namespace App\Order;

use Ecotone\EventSourcing\Attribute\{FromStream, ProjectionState};
use Ecotone\Messaging\Attribute\Asynchronous;
use Ecotone\Messaging\Store\Document\DocumentStore;
use Ecotone\Modelling\Attribute\EventHandler;
use Ecotone\Projecting\Attribute\ProjectionV2;

#[ProjectionV2('order_statistics')]
#[FromStream('order_stream')]
#[Asynchronous('projections')]
final class OrderStatistics
{
    public function __construct(private DocumentStore $documents) {}

    #[EventHandler(endpointId: 'orderStatistics.placed')]
    public function placed(OrderWasPlaced $event, #[ProjectionState] array $state): array
    {
        $state['placed'] = ($state['placed'] ?? 0) + 1;
        $this->documents->upsertDocument('statistics', 'orders', $state);

        return $state;
    }
}
```

`App\Order\Order` is an `#[EventSourcingAggregate]` with `#[Stream('order_stream')]` and `#[AggregateType('order')]`; show only its attributes and imports.

```php
namespace App\Payment;

use App\Order\OrderWasPlaced;
use Ecotone\Messaging\Attribute\{Asynchronous, ServiceActivator};
use Ecotone\Modelling\Attribute\EventHandler;

final class ChargeCustomer
{
    public function __construct(private PaymentProvider $provider) {}

    #[Asynchronous('payments')]
    #[EventHandler(endpointId: 'chargeCustomer', outputChannelName: 'payment.call')]
    public function start(OrderWasPlaced $event): OrderWasPlaced
    {
        return $event;
    }

    #[ServiceActivator('payment.call', 'payment.call.endpoint')]
    public function call(OrderWasPlaced $event): void
    {
        $this->provider->charge($event->customerId, $event->total);
    }
}
```
