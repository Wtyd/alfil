# Factor tables — bugs already fixed, as seen from the `.phar`

The conditions that cross in each one. In brackets, a published version that has the bug.

## 1. Nothing to validate × a job that takes no files (3.3.0)

Invariant: in a mode that narrows, nothing changed means nothing runs, whatever the type of the job.

| Job | Changed | Result |
|---|---|---|
| takes files (`accelerable: true`) | nothing | skipped, `no changes to validate` |
| takes none: phpunit, pest, paratest, phpcpd, script, custom | nothing | **the same**; it ran whole |
| takes none | one file, anywhere | runs whole |

By `flow` with each mode, `flows --fast` and `job --fast`. The first row is in `phar_job_in_fast_mode_skips_like_flow`;
the others, in `ExecutionModesReleaseTest::phar_runs_the_jobs_that_take_no_files_only_when_something_changed`.

## 2. Which mode wins

`tests/Unit/Execution/factors-effective-mode.md` has the whole table. From the binary, its rows 26 and 27 by
`flow`, `flows` and a hook, and the command line over them:
`ExecutionModesReleaseTest::phar_runs_each_job_in_its_own_mode_over_those_of_the_flow`.

## 3. Mode × change, in a hook that points at a job (3.8.0)

| Mode of the reference | Changed | The job |
|---|---|---|
| `fast`, `fast-dirty` | nothing | does not run |
| `fast`, `fast-dirty` | a file in its `paths` | gets that file |
| `fast`, `fast-dirty` | a file outside them | does not run |

It ran over its whole `paths` in the three. `ExecutionModesReleaseTest::phar_hook_pointing_at_a_job_narrows_and_skips_like_flow`.

## 4. File name × where git finds it (4.0.0)

| Factor | Classes |
|---|---|
| Name | parentheses and a space · `;` · an apostrophe · `$(…)`. The rest, in `tests/Unit/Execution/factors-input-files.md` |
| Found | staged · new to git · committed in the branch · staged, in a hook |

Always one argument, and the shell never reads it. With `--files` and `--hook-input` it was already so.
`ExecutionModesReleaseTest::phar_hands_a_hostile_file_name_from_git_to_the_tool_as_one_argument`.

## 5. Exit code × what phpcs says (3.3.1)

| Exit code | It says | Result |
|---|---|---|
| 16 | that it excluded every file | skipped |
| 16 | anything else | failed |
| 2 | the violations | failed |

By `flow`, `flows` and `job`. Pathological: the second row, where the exit code is the one of the first.
`EmptyInputToleranceReleaseTest::phpcs_is_skipped_only_when_it_says_it_excluded_every_file`.

## 6. Threads × `processes` (3.2.0)

| `cores` | `processes` | The tool is told |
|---|---|---|
| 8 | 1 | 1 |
| 8 | 2 | 2 |
| 8 | 8 | 8 |
| 8 | 10 | 8 |

For phpcs, phpcbf, parallel-lint, paratest, psalm and pest, each with its own flag:
`JobReleaseTest::cores_reach_the_tool_clamped_to_the_processes_of_the_run`. Without `cores`, the key of the
tool: `-1`, `0` and `'4'` are a warning in the six, `1` is not
(`CheckConfigurationFileTest::conf_check_warns_when_a_native_threads_key_is_not_a_positive_integer`).

## 7. What a job asks for × the whole budget

Invariant: a job that asks for more than there is takes all of it and runs.

| Asks for | Budget | Admission |
|---|---|---|
| `cores: 8` | `processes: 3` | in order; `--stats` is what puts it in the pool |
| `memory: 5000` | `--memory-warn-above=1000` | in order · the first that fits · in order, by `flows` |
| `memory: 5000` | `--memory-fail-above=1000` | in order |

No release tried (3.3.0 to 4.1.0) gets it wrong. It is here because of how it would fail: the job is left out
and the run ends with 0.
`FlowReleaseTest::a_job_larger_than_the_budget_runs_all_the_same`.

## 8. `fail-fast` × what the other jobs are doing

| The other job | Result |
|---|---|
| in flight | ends by itself, with its whole output (3.3.1) |
| ends between the same two polls as the one that fails | in the report, with its own result (3.5.1) |
| in the queue | `skipped by fail-fast` |

The first row by `flow`, `flows`, `--stats` and a memory budget, which take other branches of the loop:
`FlowReleaseTest::parallel_fail_fast_lets_the_job_in_flight_finish` and
`::parallel_fail_fast_reports_the_job_that_ends_along_with_the_failed_one`.

## 9. Mode × state of the file, for `job`

| | In the branch | Staged | New to git |
|---|---|---|---|
| no flag | the `paths`, as they are written | | |
| `--fast` | | yes | |
| `--fast-branch` | yes | yes | |
| `--fast-dirty` | | yes | yes |

`JobReleaseTest::it_gives_a_single_job_the_files_of_the_mode`.

## 10. How the tool ends × type × `processes`

| Factor | Classes |
|---|---|
| The tool | is not there (127) · cannot be run (126) · is killed (137) · ends in a PHP fatal error (255) |
| Type | phpcs, judged by the exit code · phpcbf, by what it prints too |
| `processes` | 1 · 4, in the pool |

In every cell the job fails with that exit code, nothing counts as fixed, the other jobs run and the run ends
with 1. No release tried (4.0.0 and 4.1.0) gets it wrong. It is here because of how it would fail: a tool that
is not installed and a run in green.
`FlowReleaseTest::a_tool_that_cannot_run_or_dies_fails_its_job_and_no_other`. The rest of the types are in
`tests/Unit/Jobs/factors-tools.md`, 1.

## 11. How the commit is made × `re-stage`

Invariant: what a fixer changes in a hook gets into the commit, and the working tree is left clean.

| Commit | The index of the hook | The fix |
|---|---|---|
| `git commit` | that of the repository | in the commit |
| `git commit -a`, `git commit -i B` | a temporary one, that git keeps afterwards | in the commit |
| `git commit B` | a temporary one, that git throws away | in the commit, and the next commit undoes it: **a bug, no test** |

The first row is in `RestageScopeReleaseTest::the_checker_that_needs_the_fixer_judges_what_the_commit_takes`; the
second, in `::the_fix_gets_into_a_commit_that_brings_its_own_index`. No release tried gets them wrong: they are here
because staging in the index of the repository, the first thing one would do for the third row, breaks the second.
