---
type: llm
---
PASS if the answer explains that explicit retries can run with command bus transactions disabled and DBAL
does not see a transaction opened directly on PDO. A retry in that same transaction can commit both inserts.
It uses the registered DBAL connection to open a transaction containing both the audit and the command, and
retries the whole operation after rollback for the temporary failure, with at most three attempts. FAIL if it
retries only the command inside the transaction, retains PDO or raw SQL transaction control, or relies on
the configured command bus retries to repeat the transaction.
