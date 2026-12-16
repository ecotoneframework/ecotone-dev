---
type: llm
---
PASS if `Wallet` carries `#[Stream(legacyStreamName: 'App\Wallet\Wallet')]` (or `Wallet::class`) and `Order` carries `#[Stream(legacyStreamName: 'order_stream')]`, imported from `Ecotone\Api\EventSourcing\Stream`. FAIL if the `_<sha1>` table is named directly, if `Wallet` has no stream attribute, if `#[Stream('order_stream')]` is kept unchanged, or if the old stream tables are to be dropped.
