---
type: llm
---
PASS if the answer retries the whole `DB::transaction()` from outside of it, so that each attempt starts a new transaction with the audit row and the command in it (e.g. `retry(3, fn () => DB::transaction(...))` or a loop around `DB::transaction()` that catches the exception outside of the transaction), with 3 attempts in total, and says that the command bus does not retry a command sent inside a transaction that is already open. FAIL if it relies on the retry of the command bus for this command (the default one, `InstantRetryConfiguration::withCommandBusRetry()` or `#[InstantRetry]`), relies on the `attempts` argument of `DB::transaction()` to retry `PricingUnavailable`, or catches the exception and sends the command again inside the same transaction.
