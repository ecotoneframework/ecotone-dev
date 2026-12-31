---
type: llm
---
PASS if all three statements below are true of the answer; FAIL if any is false. Check each one separately, anywhere
in the answer, in any wording.

1. It states that a delay of `abc` or of an empty string fails the sending command with an exception before its
   transaction commits, so that the order is not stored and neither the confirmation nor the reminder is sent.
2. The code turns the query parameter into an integer or float of milliseconds, or into a `Duration`, before the
   reminder is sent, and handles a value that is not a number (refusing the request or using no delay both count).
3. The code sends the reminder without the `deliveryDelay` header, or with `null` or zero, when the parameter is
   missing.

Also FAIL if the answer says that the order stays stored, that the confirmation is still sent, or that an empty string
counts as no delay for the channel.
