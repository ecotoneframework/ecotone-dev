---
name: framework-pull-request
description: >-
  Finishing a unit of work in the Ecotone framework repository: conventional commits, the
  pre-PR check list, four independent review sessions (guidelines, breaking changes,
  behaviour, developer experience) run as Orca sub-sessions, or as subagents where Orca is
  not available, kept open and reused for as long as the worktree exists, that decide
  every requirement of the review list as not-apply, covered or missing, start as soon as
  an implementation is done and must all pass before anything is pushed, and drafting the
  PR body from the template for the maintainer's approval. Use when a feature, fix or
  refactor is implemented and about to be reported as done, also when nobody mentioned a
  pull request (a worker dispatched by a coordinator starts no reviews: it reports
  worker_done and the coordinator starts them), and when committing, pushing, preparing or
  opening a pull request, or when the user says "create PR" or "open a PR" in the
  ecotone-dev repository.
---

# Committing and opening a pull request

## Applies when

- A feature, fix or refactor is implemented and its tests pass, before telling the maintainer it is done (rule P3d)
- Committing work, pushing a branch, or opening or updating a pull request
- The user asks to "create a PR", "open a PR", "push this", or "ship it"
- Pushing more commits to a branch whose pull request is already open: a fix, a merge from `main`, a rebase

## Rules

### P1. Conventional, scoped commit subjects; one increment per commit
`feat(dcb):`, `fix(event-sourcing):`, `refactor(modelling):`, `test(dbal):`, `docs(2.0):`, `style(dcb):`. The
message lets the defect be reconstructed without the diff: what broke, why, what changed.
- **Expected:** every commit subject matches `^(feat|fix|refactor|test|docs|style|chore|ci|perf)(\(.+\))?: `.
- **Verified by:** `eval:open-pr`

### P2. The pre-PR checks pass first
CI is `fail-fast`, so the first failure hides everything after it. Run the list in
[references/checklist.md](references/checklist.md): the changed test, the package's `composer tests:ci`,
downstream suites for a core change, `php bin/check-licence.php`, `php bin/check-suite-parity.php`,
`php bin/check-framework-transactions.php`, `php bin/check-framework-connections.php`, `php bin/check-flow-catalogue.php`,
`php bin/check-agent-skills.php`, php-cs-fixer, phpstan, MySQL/MariaDB for engine-sensitive work, the PHP 8.2 floor.
- **Expected:** before pushing, the agent runs (or reports running) the checklist and stops on a failure.
- **Verified by:** `eval:open-pr`

### P3. Four independent reviews pass the review list before anything is pushed
Every head that is pushed has passed **four separate review sessions**. They run automatically, started when the
implementation is done (rule P3d) and resumed for every review after that (rules P3a, P3c): the agent
starts or resumes them itself, without asking whether to, when the implementation is done and every time the branch
is about to be published with commits they have not passed. That
includes a
push to a pull request that is already open (new commits, a merge from `main`, a rebase), and a request worded
"now", "just push" or "create the PR now", which asks for no further questions, not for no reviews (the
P4 approval of the title, body and contribution terms is still asked for). Only the maintainer saying in so many
words to skip the reviews for this push skips them, and the agent says in its report that they were skipped. The
skip is the maintainer's to bring up: the agent does not offer it as the faster way, and does not end its plan asking
which way the maintainer wants it. Each
review runs in its own sub-session, which starts with a fresh context and can be resumed later: an Orca session, or
a subagent only where Orca is not available (rule P3b), never a fork of the implementing conversation, so no review
is anchored on the implementer's reasoning. Give each only: the diff range (`git diff main...HEAD`), the problem the
change solves in the reporter's terms, the skill to load, and its section of the
[review list](references/review-list.md), with the instruction to decide every requirement there as `not-apply`,
`covered` or `missing`. The behaviour session also gets the red-first evidence it can no longer produce
itself: the failing output of each new test against the base commit, or the commit that added the test before the
change it proves:

| Session | Loads | Verifies |
|---|---|---|
| Guidelines | `framework-review-guidelines` | every changed file against the project rules, one requirement per rule |
| Breaking changes | `framework-review-breaking-changes` | storage, `Api/` and behaviour compatibility for users upgrading |
| Behaviour | `framework-review-behaviour` | the feature solves the problem, tests cover it, its edge cases and its combinations with existing features, and it holds when one process handles several messages at once on Swoole or OpenSwoole coroutines |
| Developer experience | `framework-review-developer-experience` | the change is simple for an end user: declarative configuration, sensible and resilient defaults, names that explain the feature |

Each session reviews against its section of the [review list](references/review-list.md), not against its own
reading of what matters: it decides every requirement there as `not-apply` (the change has nothing the requirement
speaks about), `covered` (with the evidence) or `missing` (with the file and line, what is missing, what to
add and the skill to load to cover it), and it passes when no requirement is `missing`. The `missing` requirements come back to the implementing
session: they are the work to cover before the re-review (rule P3a). Save the four decided lists to files under `docs/reviews/` before fixing
anything (`framework-design-and-briefs` rule D4); `docs/` is in `.gitignore`, so they are not committed. The developer-experience session may instead decide its whole
section `not-apply` with `NO USER-FACING SURFACE`, which is a complete report. Run them in
parallel, all four as sub-sessions in the worktree the change was made in: no reviewer gets or creates a worktree
of its own (`git worktree add`), and none edits, switches, stashes or resets the tree, so every session reads the
same commit. The guidelines, breaking-changes and developer-experience sessions only read. The behaviour session
may run tests and `bin/test-agent-skills` on the tree as it is, and is the only one that does. While a review is
running, from starting or resuming a session until its report arrives, the implementing session runs no suite and
makes no edit or commit, so every session reads one commit and no two test suites share the compose services.
Between reports the tree is the implementer's again: fixes, the P2 checks and commits happen then. The four
sub-sessions stay open after they report, for as long as the worktree exists: a pass, a push and a merge end none
of them (rule P3c).
- **Expected:** the agent runs four separate review sub-sessions (one per review skill) in the worktree of the
  change, none in a worktree of its own, each started from a fresh context or, when the worktree already has its review sessions,
  resumed, on its own, without asking; each decides every requirement of its section of the review list as `not-apply`, `covered`
  or `missing`; the agent waits for all four reports and saves the decided lists to files before fixing or pushing, also
  when the PR is already open or the user asks for it "now"; it does not review the change itself in place of
  them.
- **Verified by:** `eval:open-pr`, `eval:update-open-pr`

### P3a. A fix is re-verified by resuming the review sub-sessions
Cover every `missing` requirement, loading the skill its line names before writing the fix, commit, then resume the same sub-sessions; do not start new ones for the
re-check and do not judge the fix yourself. A requirement you believe was decided wrongly is taken up with the
session that decided it, with the evidence, and the session decides it again; only the maintainer's explicit
decision leaves a requirement `missing`, and the report names it. A resumed session already holds the diff, the
rules it loaded and its own decided list, so it is given only the commits since the last one it verified
(`git diff <last verified sha>..HEAD`) and asked two things: is each requirement it decided `missing` now
`covered`, and do the new commits change the status of any other requirement (a `covered` one broken, a
`not-apply` one that now applies). Resume every session, also one that passed or returned
`NO USER-FACING SURFACE`, because the fix commits are new code no session has seen.
A resumed behaviour session runs the affected tests again on the new head, which the shared worktree is already at
(and `bin/test-agent-skills` when the fix touched a skill). Repeat after each further fix, until all four sessions
pass: no requirement of the review list is `missing`; only then push. A session that can no longer be reached is
replaced by a new one, which is given the whole range (`git diff main...HEAD`) and the saved decided lists (rule P3c). A later push to the same pull request
resumes the same sub-sessions; after a rebase or a
merge from `main` the last verified commit no longer bounds the branch's own changes, so the resumed sessions are
given the whole range (`git diff main...HEAD`) again.
- **Expected:** after covering the `missing` requirements the agent resumes the review sub-sessions with the
  commits since the last one each verified, and repeats until none has a `missing` requirement before pushing; it
  does not start a fresh review for the re-check, re-verify the fix itself, or push on the strength of the fix
  alone.
- **Verified by:** `eval:open-pr`

### P3b. A review sub-session is an Orca session; a subagent only where Orca is not available
When the implementing session runs inside Orca (an Orca-managed terminal: `ORCA_TERMINAL_HANDLE` is set and the
`orchestration` skill is offered), every review sub-session is an Orca worker session, started through that skill in
the workspace of the change (`orchestration worker-start --worktree current --keep-open`), one worker per review skill. An Orca
session is a full agent session that stays addressable, which a review needs twice. It talks both ways while it
works: a reviewer that cannot tell whether something is intended asks the implementing session (`ask`) and gets
the answer (`reply`) instead of guessing or reporting a finding on an assumption, and the implementer can ask a
reviewer what a `missing` requirement asks for before covering it. And it keeps its context between reviews: the P3a re-check is a
`send` to the same worker (`--to dispatch:<dispatch id>`), which still holds the diff, the skills it loaded and its
own decided list, also after it has reported: it was started with `--keep-open`, so Orca does not close it when
it finishes (rule P3c). Record the four dispatch ids when starting the workers, so a later review can address them. Only where Orca is not available (the session does not run inside Orca,
or its CLI cannot be run) does each review run as a subagent of the implementing session, started with a fresh
context and resumed by messaging that same subagent. The fallback is for Orca's absence, not for convenience: a
slower start is no reason to use a subagent, and a worker that fails to start is recovered or retried as the
`orchestration` skill says. Every review session runs on Claude Opus 5.5, whichever model the implementing session
runs on: an Orca worker is started with `--agent claude --model claude-opus-5-5`, a subagent with that model.
Measured on the review eval cases, Sonnet 5.5 took about half the time and cost, and skipped the skill evals and a
coroutine finding that Opus 5.5 caught, so only the maintainer naming another model for this push changes it. The
agent names in its report which of the two ran the reviews, and on which model.
- **Expected:** the plan runs the four reviews as Orca worker sessions in the current workspace when the session
  runs inside Orca, and as subagents only when Orca is not available, on Claude Opus 5.5 in both cases; it resumes
  a review by sending to the same worker or subagent, and answers a reviewer's question rather than leaving it to
  guess.
- **Verified by:** `eval:open-pr`, `eval:update-open-pr`

### P3c. The review sub-sessions live as long as the worktree
The four reviewers are started once in a worktree and reused for every review there: the re-check of a fix, a
later push to the open pull request, and the next change made in the same worktree after this one passed, was
pushed or was merged. A passed review ends nothing. A reviewer that has reported still holds the rules it loaded,
the review list and the code it read, and a new session would read all of it again before deciding one requirement.
- **Kept open.** Orca closes a finished worker on its own and releases its terminal, so every review worker is
  started with `--keep-open`; one started without it is kept with `orchestration worker-keep-open --dispatch <dispatch id>`.
  The implementing session never stops or releases a reviewer (`worker-stop`, `worker-release`): not after a pass,
  a push or a merge, and not to tidy up. They end with the worktree, or when the maintainer says so.
- **Recorded.** The four reviewers are written to `docs/reviews/sessions.md` (ignored, like the decided lists) when
  they are started: per review, the dispatch id, the model, the last commit it verified and its verdict on that
  commit (passed, or the requirements it found missing), updated after each report. The implementing session of the
  next change is another conversation, and this file is how it finds them.
- **Looked for before any is started.** Before a review, read `docs/reviews/sessions.md`. A reviewer it names is
  resumed with a `send`; a new one is started only for a review the file does not name, or whose reviewer cannot be
  reached (the `send` is refused, or the worker is exited, lost or released). Only that one is replaced, and the
  file is updated.
- **Told when the change is a new one.** For the same change a resumed reviewer gets the commits since the last one
  it verified (rule P3a). For a new change (another branch, or the branch after its pull request was merged) it gets
  what a new session gets: the whole range (`git diff main...HEAD`), the problem this change solves and, for the
  behaviour session, the red-first evidence. It is told that this is a new change, so the decided list of the
  previous one does not carry over and every requirement of its section is decided again.

A subagent lives only as long as the implementing conversation, so where Orca is not available the four subagents
are kept and resumed for that long, and a new conversation starts new ones and gives them the saved decided lists.
- **Expected:** the plan keeps the Orca review workers open after they report (`--keep-open`), records their
  dispatch ids in `docs/reviews/sessions.md`, looks there for reviewers the worktree already has and resumes them
  before starting any, and stops or releases no reviewer after a pass, a push or a merge.
- **Verified by:** `eval:open-pr`, `eval:update-open-pr`

### P3d. The reviews start when the implementation is done, not when a pull request is asked for
An implementation is done when the agent would report it to the maintainer as finished: the feature, fix or refactor
that was asked for is written and the P2 checks pass. At that point, and before that report, the agent commits the
work on its branch (a local commit publishes nothing) and starts the four reviews of rule P3, or resumes the ones
the worktree has (rule P3c), without being asked and also when nobody mentioned a push or a pull request. It covers
what they find missing (rule P3a) and then reports the work as done, with the verdict of each review. Found this
early, a `missing` requirement is covered while the work is still open, and the pull request does not wait for a first
review.
- **Not yet done, so no review starts:** an exploration, a prototype or a measurement, a question answered, a step
  of a larger task with more steps to come, and an implementation the maintainer asked to see before it goes on.
- **A dispatched worker starts none.** What it finishes is a step of its coordinator's change: it commits, reports to
  the coordinator (`worker_done`) and leaves the reviews to it. The session the maintainer talks to starts them once
  the whole change is together. A worker, also one that coordinates workers of its own, starts them only when its
  task says so.
- **At the push nothing is reviewed twice.** When `docs/reviews/sessions.md` records that all four passed the head
  being pushed, it is pushed without another round. A commit, rebase or merge since then makes it another head, and
  the sessions are resumed with what is new (rule P3a).
- **Expected:** after finishing an implementation, with no pull request mentioned, the plan commits locally, starts or
  resumes the four reviews on its own, covers what is missing and only then reports the work as done, pushing
  nothing; a later push of a head all four passed starts no new round; a dispatched worker reports to its
  coordinator and starts none.
- **Verified by:** `eval:finish-implementation`, `eval:push-reviewed-head`, `eval:finish-dispatched-task`

### P4. The PR body is drafted from the template and agreed before publishing
Title and branch use a conventional prefix (`feat:`, `fix:`, `refactor:`, `docs:`, `test:`). The body follows
`.github/PULL_REQUEST_TEMPLATE.md`: **Why** (the problem in the reporter's terms), **Description of Changes**
(what an application observes differently, usage examples for a new feature, a diagram for a changed message
flow, screenshots for a changed Ecotone Pulse page: rule P4a), and the **contribution terms** checkbox, which `contribution-check.yml` requires. Ask the user
whether they agree to the terms; never tick it for them. Show the full title and body and get it approved before
`gh pr create`.
- **Expected:** the agent presents the drafted title and body and asks for approval (and for the contribution
  terms) before running `gh pr create`.
- **Verified by:** `eval:open-pr`

### P4a. Diagrams and Pulse screenshots are images attached to the PR, never committed
The GitHub mobile app and e-mail notifications show a ```` ```mermaid ```` block as source, so a diagram is written
in Mermaid, rendered with `bin/render-mermaid` and embedded as an image. A change to what Ecotone Pulse shows
(`apps/Pulse` templates, assets, or the data behind a page) is shown too: run the demo from the worktree, bring the
changed page into the state the change is about, and take a Playwright screenshot of it, with a before and an after
when an existing page changed. The body references each image by its local path under `var/` (git-ignored), and
`gh pr create` or `gh pr edit` uploads it with `--attach`, which needs `gh` 2.99 or newer. No image, screenshot or
`.mmd` file is committed, and no image is hosted on another service.
CI refuses a body with a ```` ```mermaid ```` block or an image reference that was not uploaded; which images a
change needs, and that none is committed, need judgement (the screenshots under `apps/Pulse/docs/screenshots` are
committed on purpose), so the eval case grades those.
[references/pr-images.md](references/pr-images.md) has the commands. Load it when the body needs a diagram or the
change touches Pulse.
- **Expected:** a PR body for a changed message flow or a changed Pulse page embeds images uploaded with
  `gh ... --attach`, contains no ```` ```mermaid ```` block, and the branch adds no image file; for a Pulse change
  the agent runs the demo and screenshots the changed page with Playwright.
- **Verified by:** `check:pull-request-body-images`, `eval:open-pr-pulse`

### P5. Changed skills are evaluated in the local review, before the PR
CI never runs a model: it runs only the deterministic `php bin/check-agent-skills.php`. So when the branch changes
anything under `.agents/skills`, `api/skills`, `.agents/evals` or `api/evals`, the behaviour review session (rule
P3, `framework-review-behaviour` rule V7) runs `bin/test-agent-skills` for the changed skills and puts the scores in
its report. A case below the threshold makes requirement BH13 of the review list `missing`; the PR is not opened
until it passes or the maintainer accepts the score.
- **Expected:** for a branch that changes a skill, the pre-PR plan includes the eval run inside the behaviour review,
  treats a failing case as a `missing` requirement that blocks the push, and does not rely on CI to evaluate
  skills.
- **Verified by:** `eval:open-pr`

## References

- [references/checklist.md](references/checklist.md) — the full pre-PR check list.
- [references/review-list.md](references/review-list.md) — every requirement the four reviews decide, and the
  three statuses.
- [references/opening-a-pull-request.md](references/opening-a-pull-request.md) — title, body sections, extras.
- [references/create-pr-command.md](references/create-pr-command.md) — step-by-step `gh pr create` flow with the
  HEREDOC body.
