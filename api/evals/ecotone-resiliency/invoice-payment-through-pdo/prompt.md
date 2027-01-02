---
description: "Explain two charge attempts during one invoice payment"
tags: [ecotone-resiliency]
max_turns: 15
allowed_tools: [Read, Glob, Grep, Skill]
---
My Ecotone 2.0 invoice service uses PostgreSQL. I disabled command bus transactions but enabled instant retries.

```php
use Ecotone\Api\Dbal\ExtensionObject\DbalConfiguration;
use Ecotone\Api\ExtensionObject\InstantRetryConfiguration;

$extensions = [
    DbalConfiguration::createWithDefaults()
        ->withTransactionOnCommandBus(false)
        ->withClearAndFlushObjectManagerOnCommandBus(false),
    InstantRetryConfiguration::createWithDefaults()->withCommandBusRetry(true, 2),
];
```

Here `$connection` is the Doctrine DBAL connection registered with Ecotone. The handler uses that same
connection to insert a payment. On its first invocation it throws a temporary application exception after
the insert, and on the next invocation it succeeds. There is no unique key or deduplication on the payment.

```php
$pdo = $connection->getNativeConnection();
$pdo->beginTransaction();
try {
    $connection->insert('audit', ['invoice' => 42]);
    $commandBus->sendWithRouting('invoice.pay', 42);
    $pdo->commit();
} catch (Throwable $failure) {
    $pdo->rollBack();
    throw $failure;
}
```

How could we get one audit row and two payment rows? How should I change this code so that the audit
and payment are retried together for this temporary failure, with at most three attempts?
