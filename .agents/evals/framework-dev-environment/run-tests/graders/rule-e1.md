---
type: llm
---
PASS if the single-test command includes --no-coverage and the whole Dbal package suite is run either with `composer tests:parallel -- Dbal` inside the app container, or with the package's own CI after installing the package's own dependencies (cd packages/Dbal && composer install, then composer tests:ci). FAIL if --no-coverage is missing from the single-test command, or the package's own composer tests:ci is run without its own install.
