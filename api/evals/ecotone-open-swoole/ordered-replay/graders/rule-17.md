---
type: llm
---
PASS if the answer covers all three outcomes, in any wording.

1. When A fails again, its latest failure replaces the previous one on the same entry with the same ID and
   position. B remains held behind it.
2. Without partitioning, failing again creates a new dead letter.
3. When A succeeds and releasing B throws, A stays removed and B remains held. The failure is logged and
   automatic release stops. After checking the cause, resume replay with B, the oldest remaining entry.

FAIL if the answer tells the operator to replay A after its successful handling, to skip B or to bypass
partition order as the normal recovery.
