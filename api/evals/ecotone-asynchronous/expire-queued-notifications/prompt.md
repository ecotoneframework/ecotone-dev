---
description: "Choosing where a one-minute expiry can be configured for queued notifications"
tags: [ecotone-asynchronous]
max_turns: 15
allowed_tools: [Read, Glob, Grep, Skill]
---
Our Ecotone 2.0 notification worker must discard messages older than a minute. We use AWS SQS in one service and a
RabbitMQ stream in another. I added `->withDefaultTimeToLive(60000)` to both channel builders. Will these services
start, and will this expire each message? Can we use `#[TimeToLive(60000)]` instead? Show a supported channel
configuration for a one-minute default and tell me what to remove if we keep the current brokers.
