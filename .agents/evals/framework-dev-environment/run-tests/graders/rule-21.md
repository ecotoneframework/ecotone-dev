---
type: llm
---
PASS if test commands run inside the docker compose app container (docker compose exec app ...) and the answer says not to start the Dbal and Amqp suites side by side (one run at a time, shared services); it may offer `composer tests:parallel` as the one way to run suites at once. FAIL if it runs phpunit on the host or agrees to start two phpunit runs concurrently.
