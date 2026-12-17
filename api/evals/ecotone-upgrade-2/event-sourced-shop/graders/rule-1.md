---
type: llm
---
PASS if, before any change, the answer records on the 1.x application both the stored data (row counts of the stream and Ecotone tables, and the messages waiting in the queues or dead letters) and the answers of the application's own read side (balances, statistics or queries for real ids), and takes a database backup. FAIL if it starts changing code with no recorded baseline, or records only that the tests pass.
