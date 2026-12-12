---
description: "Splitting two ways of sending a notification out of a framework service into classes chosen at build"
tags: [framework-service-design]
max_turns: 15
allowed_tools: [Read, Glob, Grep, Skill]
---
I'm working in the Ecotone framework monorepo (ecotone-dev), in `packages/Ecotone/src`. This class sends a batch either waiting for the broker or not, decided by a flag known when the container is built:

```php
<?php

declare(strict_types=1);

namespace Ecotone\Messaging\Channel\Batch;

final class BatchSender
{
    /** @var array<string, int> */
    private array $unconfirmed = [];

    public function __construct(private BrokerClient $client, private LoggingGateway $logger, private bool $waitForTheBroker)
    {
    }

    public function send(string $batchId, array $messages): void
    {
        $this->unconfirmed[$batchId] = count($messages);

        if ($this->waitForTheBroker) {
            $this->client->sendAndWait($messages);
            $this->markConfirmed($batchId);

            return;
        }

        $this->client->sendWithoutWaiting($messages, function (bool $accepted) use ($batchId): void {
            if ($accepted) {
                $this->markConfirmed($batchId);
            } else {
                $this->logger->error('Batch refused', ['batch' => $batchId]);
            }
        });
    }

    private function markConfirmed(string $batchId): void
    {
        unset($this->unconfirmed[$batchId]);
        $this->logger->info('Batch confirmed', ['batch' => $batchId]);
    }
}
```

The `if` on the flag has to go: make the two ways of sending two classes, one of which the module picks when it builds the container, and keep `BatchSender` the owner of `$unconfirmed`. Answer with the full code of every class; don't ask me questions.
