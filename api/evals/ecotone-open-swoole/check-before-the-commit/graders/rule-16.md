---
type: llm
---
PASS if all four statements below are true of the answer; FAIL if any is false. Check each one separately, anywhere in
the answer, in any wording.

1. It states that with the interceptor as shown the order stays stored and the command succeeds for its caller, without
   being run again.
2. It states that the first and the third notification are still sent or handled.
3. It configures an error channel for the refused notification with `PollableChannelConfiguration`,
   `GlobalPollableChannelConfiguration` or the default error channel of the application, connected to the dead letter.
   An error channel given only through `PollingMetadata` or `#[ErrorChannel]` does not count.
4. The check that stops the order is a `#[ChannelInterceptor]` with a precedence above 2001, or a check in the command
   handler or before the send.

Also FAIL if the answer says that the refused notification rolls the order back with the interceptor as shown.
