---
description: "Checking an aggregate of the main database in a decision stored in another database"
tags: [ecotone-event-sourcing]
max_turns: 15
allowed_tools: [Read, Glob, Grep, Skill]
---
We run Ecotone 2.0 Enterprise with Dynamic Consistency Boundary enabled. Our event store is on the default database connection, and this event-sourced aggregate lives there:

```php
#[EventSourcingAggregate]
#[AggregateType('campaign')]
#[Stream('campaigns')]
final class Campaign
{
    use WithAggregateVersioning;

    #[Identifier]
    public string $campaignId;
    public bool $open = false;

    // ... CampaignOpened and CampaignClosed are applied here
}
```

Vouchers were put in a second database, registered as `voucher_connection`:

```php
#[ServiceContext]
public function vouchers(): StreamConfiguration
{
    return StreamConfiguration::create('vouchers')->withConnection('voucher_connection');
}
```

```php
final class RedeemVoucherHandler
{
    #[CommandHandler]
    #[Stream('vouchers')]
    public function redeem(RedeemVoucher $command, VoucherRedemptions $redemptions): array
    {
        if ($redemptions->count >= 3) {
            throw new VoucherExhausted($command->voucherId);
        }

        return [new VoucherRedeemed($command->voucherId, $command->campaignId)];
    }
}
```

`VoucherRedemptions` is a `#[DecisionModel]` counting the `VoucherRedeemed` events of the voucher. `RedeemVoucher` and `VoucherRedeemed` carry `#[EventTag('voucher')]` on `voucherId`.

A voucher must no longer be redeemed once its campaign is closed, also when the campaign is closed at the very moment a voucher is redeemed. Change the code so that this holds. Don't ask questions.
