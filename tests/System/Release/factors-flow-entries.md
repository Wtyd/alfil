# Factor tables — what a flow says about its jobs, as seen from the `.phar`

`on`, `only-files` / `exclude-files` and `needs` decide whether a job runs and over what. When one of them
goes wrong the run usually ends in exit 0 all the same, so every row looks at which jobs ran and with which
files, and never at the exit code or at the mode of the report alone.

## 1. Branch × what it changed — the example of `configuration/flows.md`

Invariant: the branch gives the mode; the rule of each entry is checked against the files of that mode; the
job that runs gets those of its `paths`, or its whole `paths` when it takes no files.

| Branch | Changed | `phpstan_src`, rule `src/**` | `phpunit_backend`, rule `src/**` or `tests/**`, takes no files | `eslint_frontend`, rule `resources/js/**` |
|---|---|---|---|---|
| topic (`fast-branch`) | `src/New.php` | that file | its `paths` | – |
| topic | `tests/NewTest.php` | – | its `paths` | – |
| topic | `resources/js/app.js` | – | – | that file |
| topic | `composer.json` | – | – | – |
| `master` (`full`) | `src/New.php` | its `paths` | its `paths` | its `paths` |

The five by `flow`; the first and the last, by `flows` too. **Pathological class**: the mode of `on` gets to
the report and not to the jobs. `FlowEntryAttrsReleaseTest::phar_runs_each_job_over_what_its_branch_changed`.

When several patterns match the branch, the first one written wins, be it the most specific or not:
`FlowCommandTest::the_first_rule_that_matches_the_branch_decides_what_the_jobs_get`.

## 2. Detached HEAD × who has to match `on`

Invariant: without a branch there is nothing to match `on` against, and the run stops before any job. A run
that does not look at `on` never asks for the branch.

| What is launched | Looks at `on` | Who says the branch | Result |
|---|---|---|---|
| a flow with `on`, by `flow` or `flows`; a meta-flow with `on` | yes | nobody | exit 1, nothing runs |
| a flow with `on` | yes | `--branch`, `ALFIL_BRANCH` | runs |
| a flow without `on` | no | nobody | runs |
| a meta-flow without `on`, with a flow that has it | no | nobody | runs |
| several flows, one with `on` | no | nobody | runs |
| `job`; a hook that points at a flow without `on` | no | nobody | runs |

**Pathological class**: the last four, stopped by a branch they do not use. Without a row: a hook that points at a
flow with `on`, which today does not look at it.

`FlowEntryAttrsReleaseTest::phar_stops_on_a_detached_head_only_when_it_has_to_match_on`; without the binary,
`a_detached_head_stops_only_…` in `FlowRunnerTest` and `FlowsRunnerTest`.

## 3. Why a job does not run × what runs the flow

| The job | It says |
|---|---|
| has a rule that no changed file meets | `no files in the change set match its only-files rule` |
| needs one that did not run | `needs X was skipped` |
| needs one that failed | `needs X failed` |
| needs one that needs the one that failed, with `fail-fast` | `needs X failed`, the one that failed |
| the same, without `fail-fast` | `needs Y was skipped`, the one in between |
| needs one that failed with `ignore-errors-on-exit` | nothing: it runs |
| needs none of them, and `fail-fast` finds it waiting | `skipped by fail-fast` |

Invariant: the same jobs and the same reasons by `flow`, `flows` and a hook, in the sequential loop and in the
parallel one. **Pathological class**: the two loops spread a failure each with its own code.

`FlowEntryAttrsReleaseTest::phar_runs_what_it_can_and_says_why_the_rest_did_not_run`; without the binary,
`FlowNeedsCompositionTest::E_fail_fast_names_the_failed_job_to_every_job_behind_it` and, without `fail-fast`, rows
#17 and #18 of `FlowNeedsLeftOutTest`.

## 4. How the fixer ends × the checker that needs it

| PHPCS | The fixer | It exits | The checker | The commit |
|---|---|---|---|---|
| 3 | fixes everything | 1 | sees the fixed file: OK | takes the fix |
| 4 | fixes everything | 0 | sees the fixed file: OK | takes the fix |
| 3 | leaves what it cannot fix | 1 | sees the fixed file: KO | stops, with the fix staged |
| 4 | leaves what it cannot fix | 2 | sees the fixed file: KO | stops, with the fix staged |

**Pathological class**: exits 1 and 2, which are not failures of the fixer. Every other way it can end is in
`FlowExecutorPhpcbfVerdictTest`. `RestageScopeReleaseTest::the_checker_that_needs_the_fixer_judges_what_the_commit_takes`.
