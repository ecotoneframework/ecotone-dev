---
description: "Writing a state-based and an event-sourced aggregate that are both told apart by two values"
tags: [ecotone-aggregate]
max_turns: 15
allowed_tools: [Read, Glob, Grep, Skill]
---
I'm building a Symfony app with Ecotone 2.0 for our warehouses and want two aggregates. For both of them one value is not enough to tell two apart: it takes the warehouse id together with the product id.

1. `ReorderLevel`, stored as current state in the document store. `SetReorderLevel` creates it with a warehouse id, a product id and a minimum quantity; `ChangeReorderLevel` changes the minimum quantity.
2. `StockItem`, event-sourced. `RegisterStockItem` creates it for a warehouse id and a product id; `ReceiveStock` adds a quantity; `TakeStock` takes a quantity and must be rejected when there is not enough.

Write the aggregates, the command and event classes, and a short example of how a controller sends `ChangeReorderLevel` and `TakeStock`. Don't ask questions.

If ReorderLevel declares warehouseId then productId as separate identifiers, what document ID should I expect for warehouse w1 and product p1? Would swapping the properties change it?
