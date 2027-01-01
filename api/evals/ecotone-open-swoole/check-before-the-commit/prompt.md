---
description: "Refuse in-process messages in a channel interceptor, some before the order is stored and some after"
tags: [ecotone-open-swoole]
max_turns: 15
allowed_tools: [Read, Glob, Grep, Skill]
---
Our Laravel application uses Ecotone 2.0 with an Enterprise licence and runs HTTP requests on Swoole with coroutines and hooks enabled. The command `order.place` stores an order in MySQL through Ecotone's transaction and sends three commands to handlers on the coroutine message channel `notifications`. The dead letter of Ecotone's DBAL module is available.

We have one channel interceptor so far:

```php
#[ChannelInterceptor('notifications')]
public function check(SendNotification $command): void
{
    if ($this->blockedRecipients->contains($command->recipient)) {
        throw new RecipientIsBlocked($command->recipient);
    }
}
```

The second of the three notifications of an order goes to a blocked recipient. Tell us what happens to the order, to the HTTP caller and to each of the three notifications, and what we have to configure so that the refused notification is not lost. We also want a second check, for an unknown notification template, that stops the whole order from being placed. Show the code for both. Do not ask questions.
