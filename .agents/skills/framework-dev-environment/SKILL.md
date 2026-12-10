---
name: framework-dev-environment
description: >-
  Ecotone monorepo mechanics: docker compose containers, running one package's suite or
  one test, database DSNs, phpstan, licence headers, php-cs-fixer, and what CI runs. Use
  when running or debugging tests, installing dependencies, running static analysis or
  code style, or when a CI check is red in the ecotone-dev repository.
---

# Ecotone dev environment

## Applies when

- Running a test, a package suite, phpstan, the licence check or php-cs-fixer
- Installing dependencies, starting containers, choosing a database engine
- A CI check is red, flaky, or an install step failed

## Rules

### 21. Tests run inside the container, one run at a time; a whole package or more runs with `tests:parallel`
The packages share the compose services, so two runs started side by side (including two runs of the same suite)
produce false failures. Start with `docker compose up -d` and `docker compose exec app composer install`. The one
way to run tests at once is `docker compose exec -T app composer tests:parallel`: it gives each of its processes
its own databases, RabbitMQ virtual host, Redis database, SQS region and temporary directory. Use it whenever more
than a few test files are run: without an argument it runs the whole root suite, which a change to
`packages/Ecotone` needs because every package depends on it, and with package names it runs only their suites
(`composer tests:parallel -- Dbal`, `composer tests:parallel -- Dbal Amqp`), which a change inside those packages
needs. One test or one test file still runs with `vendor/bin/phpunit --no-coverage`. DBAL and event-sourcing work
runs on each engine by naming it inside the container:
`docker compose exec -T app bash -lc 'DATABASE_DSN="$DATABASE_MARIADB" composer tests:parallel -- Dbal'`.
- **Expected:** the agent runs `docker compose exec app ...` for tests, one run at a time, never two runs
  concurrently and never phpunit on the host; for a whole package, several packages or the whole suite it uses
  `composer tests:parallel`, naming the packages the change touches and no package for a core change.
- **Verified by:** `eval:run-tests`

### E1. A single test runs with `--no-coverage`
`docker compose exec -T app vendor/bin/phpunit --no-coverage --filter test_method_name` — a plain run trips
PHPUnit 12's coverage requirement. The tests of a package run with `composer tests:parallel -- <Name>` (rule 21).
The package's full CI, which adds its phpstan and its behat features and is the check before a pull request, is
`docker compose exec app bash -lc "cd packages/<Name> && composer install && composer tests:ci"`.
- **Expected:** a single-test command includes `--no-coverage`; a package's tests run with
  `composer tests:parallel -- <Name>`; a package's full CI installs that package's own `vendor/` first.
- **Verified by:** `eval:run-tests`

### E2. Never `-u root`
`composer` or a test script run with `-u root` leaves `vendor/` root-owned on the host.
- **Expected:** no suggested command passes `-u root`.
- **Verified by:** `eval:run-tests`

### 20. php-cs-fixer runs on the host
`git` is unavailable in the container, so the fixer loses its file filter and rewrites the whole repository. Run
`vendor/bin/php-cs-fixer fix` on the host (or in the container only with explicit `packages/...` paths and
`--config`).
- **Expected:** the agent runs php-cs-fixer on the host, or in the container only with explicit paths.
- **Verified by:** `eval:run-tests`

### E3. A failed check is reproduced, never rerun
A test that passes on a second run has a timing assumption, an order dependency or a shared resource in it.
Reproduce it (1 ms execution limit, `--order-by=reverse`, the job's engine and PHP version, the per-package
install Split Testing does), find the cause, push the fix. An install or infrastructure failure in CI is fixed in
the workflow, which is code in this repository.
- **Expected:** faced with a red CI check that passed locally, the agent proposes a reproduction and a fix, not a
  rerun.
- **Verified by:** `eval:red-ci-check`

### E3a. The cause of a flaky test is fixed everywhere it occurs
A flaky test is rarely alone: the timing assumption, order dependency or shared resource behind it usually sits
in framework code other tests go through, or was copied into sibling tests. Once the cause is known, fix it where
it lives (in the framework when the framework is wrong, not in the one test that happened to fail), then search
for the same cause in the other tests and the other code paths and fix those in the same change. The report names
what was searched and what else was found, also when nothing was.
- **Expected:** after finding why a test is flaky, the agent looks for the same cause in other tests and in the
  framework code they share, fixes the cause at its source and the other occurrences in the same change, and says
  what it searched and found.
- **Verified by:** `eval:red-ci-check`

### E4. phpstan's baseline only shrinks
phpstan is level 3 over `src` and `Api/`, over a baseline. A new error is fixed, never added to
`phpstan-baseline.neon`. A green phpstan does not prove a rename is complete: attribute arguments resolve lazily,
so grep the old FQCN.
- **Expected:** a new phpstan error is fixed in code; the baseline is not regenerated; a rename is followed by a
  grep for the old FQCN.
- **Verified by:** `eval:red-ci-check`

## References

- [references/quick-start.md](references/quick-start.md) — bootstrap commands, PHP 8.5 and 8.2 containers.
- [references/workflow.md](references/workflow.md) — every command, what `composer tests:ci` runs, root vs
  per-package parity, database DSNs, dependency ranges, CI jobs, *When a check is red*. Load when running anything.
- [references/tooling-and-landmines.md](references/tooling-and-landmines.md) — cs-fixer house rules, gates,
  landmines (rules 20, 21).
- [references/cold-start-findings.md](references/cold-start-findings.md) — gaps a fresh checkout used to hit.
  Load when bootstrapping a new worktree fails.
