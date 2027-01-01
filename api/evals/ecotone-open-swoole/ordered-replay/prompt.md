---
description: "Recovering a failed order notification on a coroutine channel"
tags: [ecotone-open-swoole]
max_turns: 15
allowed_tools: [Read, Glob, Grep, Skill]
---
Our Ecotone 2.0 Enterprise service runs on OpenSwoole. The notifications handler runs on a coroutine message
channel, uses `#[PartitionDeadLetter]` by order ID and has the DBAL dead letter as the default error channel.
Two notifications for one order are held there, A followed by B. We replay A from the console in order.

If the handler for A throws again after its instant retries, which entries, IDs and positions will we see?
How would that differ for a handler without partitioning?

On the next attempt A succeeds, but starting the replay of B throws before its handler runs. What happened
to A and B, where should we look for the failure, and how do we resume safely?
