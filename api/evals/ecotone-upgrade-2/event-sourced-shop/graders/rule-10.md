---
type: llm
---
PASS if each release has its own deployment order, the condition for deploying the next one and a rollback, and the 2.0 release stops all 1.x workers and writers first and then starts workers and traffic. FAIL if 1.x and 2.0 run side by side, if the releases are meant to be deployed together, or if there is no rollback.
