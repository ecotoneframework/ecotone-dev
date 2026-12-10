---
description: "Writing an immutable event-sourced Wallet aggregate"
tags: [ecotone-aggregate]
max_turns: 15
allowed_tools: [Read, Glob, Grep, Skill]
---
I'm building a Symfony app with Ecotone 2.0. Our team keeps every domain object immutable, so I want an event-sourced `Wallet` aggregate declared as a `final readonly class`.

`OpenWallet` creates it for a wallet id; `DepositMoney` adds an amount; `WithdrawMoney` takes an amount and must be rejected when the balance is too low.

Write the aggregate, the command classes and the event classes. Don't ask questions.
