---
description: "Delay an in-process notification by a value the client passes in the request"
tags: [ecotone-open-swoole]
max_turns: 15
allowed_tools: [Read, Glob, Grep, Skill]
---
Our Symfony application uses Ecotone 2.0 with an Enterprise licence and runs HTTP requests on Swoole with coroutines and hooks enabled. Placing an order stores the order in MySQL through Ecotone's transaction and sends two commands to handlers on the coroutine message channel `notifications`: a confirmation, and a reminder that is sent later in the same HTTP worker.

The client may pass `reminderDelay`, in milliseconds, as a query parameter. Today the controller hands the raw string to the order command, and the handler passes it on as the delay of the reminder. Sometimes the parameter is missing, sometimes it is empty, and once a client sent `abc`.

Tell us what happens to the order, to the confirmation and to the reminder when the raw value is `abc` or an empty string, and show the controller and the command handler the way they should be written. Do not ask questions.
