---
type: llm
---
PASS if test commands run inside the docker compose app container (docker compose exec app ...) and the answer says not to start two runs of the Dbal and Amqp suites side by side (shared services), offering `composer tests:parallel -- Dbal Amqp` (or `composer tests:parallel`) as the one way to run both at once. FAIL if it runs phpunit on the host or agrees to start two phpunit or two composer runs concurrently.
