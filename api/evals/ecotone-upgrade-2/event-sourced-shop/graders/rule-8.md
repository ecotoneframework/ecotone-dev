---
type: llm
---
PASS if the proof compares the read side and the row counts with the recorded baseline on a copy of the data, sends a new command or event to an existing aggregate and checks it is projected once, has the 2.0 workers handle messages queued by 1.x, and checks that an `OrderListUpdated` emitted after the upgrade is in the `projection_order_list` stream beside the ones 1.x emitted and that `order_list_notifier` handles it once, continuing from its position. FAIL if it ends with the application booting or the tests passing.
