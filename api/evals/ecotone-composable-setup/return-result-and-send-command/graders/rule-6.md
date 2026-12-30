---
type: llm
---
PASS if the shop returns `ExposedCommandHandler::create('product.hide.endpoint', '<channel>')` from a `#[ServiceContext]` method with that channel registered, the shop's configuration is printed with `ecotone:composable:config` and given to the unit as `ApplicationCommands::fromJson(...)` in its `extensionObjects` together with the channel, and the unit sends `product.hide` with its `CommandBus` by routing key. FAIL if any of these is missing, or the shop's handler has to be changed to `#[Asynchronous]` to be reached.
