# Factor table — what 4.1 fixes and adds, as seen from the `.phar`

The unit and system suites own the decision tables (`tests/Unit/Hooks/factors-githooks-entries.md`,
`tests/Unit/Flaky/factors.md` tables D and E). They run against the source. This table is the part of
them a user can reach from the command line, run against the binary that is shipped: every row fails
against the 4.1 release candidate built before these changes, except the one marked *unchanged*.

```
INVARIANTE(S):
  I1. Only a regular file of `.githooks/` is a hook: `status` reports nothing else and `hook:clean`
      removes nothing else. `hook:clean` always ends with core.hooksPath unset.
  I2. `--keep-junit` changes neither the flap report nor the exit code, and a directory it cannot
      use stops the command before the first pass.
  I3. The failures of a test add up to the passes it failed in, whatever tool wrote the junit file.
```

## `status` and `hook:clean` — what is in `.githooks/`

The binary runs against the repository's own `.githooks/`; `ReleaseTestCase` puts its scripts and
`core.hooksPath` back after every test.

| in `.githooks/` | command | result | test |
|---|---|---|---|
| `history/` | `status --format=json` | not an event | `StatusReleaseTest::it_does_not_report_the_run_history_directory_as_a_hook` |
| `history/` | `status` | no row in the table | `StatusReleaseTest::the_text_report_has_no_row_for_the_run_history_directory` |
| a directory named after a configured event, a script that is not configured | `status --format=json` | the event is `missing`, not executable; the script is `orphan` | `StatusReleaseTest::a_directory_named_after_a_configured_event_leaves_it_missing` |
| scripts and `history/` with a run | `hook:clean` | exit 0, scripts removed, the run intact, `core.hooksPath` unset | `CleanHookTest::it_removes_the_hooks_and_keeps_the_run_history` |
| scripts and an empty directory · a dotfile | `hook:clean` | exit 0, scripts removed, the entry and `.githooks/` kept, message says so | `CleanHookTest::it_keeps_what_is_not_a_hook_and_the_directory_with_it` |
| scripts only (*unchanged*) | `hook:clean` | `.githooks/` removed | `CleanHookTest::it_removes_the_directory_when_only_hook_scripts_were_in_it` |

## `flow --repeat --keep-junit=DIR`

| `--repeat` | `DIR` / jobs | result | test |
|---|---|---|---|
| ≥ 2 | holds passes of an earlier run and a foreign file; a pass writes nothing | one file a pass that wrote one, the earlier passes gone, the foreign file intact | `RepeatReleaseTest::keep_junit_keeps_the_file_of_every_pass_and_drops_an_earlier_run` |
| ≥ 2 | missing, nested; a pass writes a file that does not parse | created with its parents; that file kept byte for byte; report and exit code identical to a run without the option | `RepeatReleaseTest::keep_junit_changes_neither_the_report_nor_the_exit_code` |
| absent · 1 | * | warning on stderr, the flow runs once, `DIR` not created | `RepeatReleaseTest::keep_junit_without_a_repeated_run_warns_and_creates_nothing` |
| ≥ 2 with `--dry-run` | * | no pass, no warning, `DIR` not created | `RepeatReleaseTest::a_dry_run_ignores_keep_junit` |
| ≥ 2 | a regular file · below a regular file | exit 1, the reason, no pass | `RepeatReleaseTest::keep_junit_with_a_directory_it_cannot_use_runs_no_pass` |
| ≥ 2 | two jobs with the same safe name | exit 1, both jobs named, no pass, `DIR` not created | `RepeatReleaseTest::keep_junit_refuses_two_jobs_that_would_share_a_file_name` |

## Why a test failed

In `RepeatFailureReasonReleaseTest` a job copies, pass by pass, the junit file prepared for it; the
real ones are the fixtures of `tests/Unit/Flaky/fixtures/`.

| junit file | result | test |
|---|---|---|
| PHPUnit 9.6, PHPUnit 13.4, Pest 5.4, a sample of each shape (identity line, glued name, data sets, empty message, multibyte) | `type` and `message` of each test; `[]` for the ones that passed or were skipped | `the_phar_reads_the_reason_from_what_phpunit_and_pest_write` |
| the three files, every test | Σ `count` = `failed` (I3) | `the_failures_of_every_test_add_up_to_the_passes_it_failed_in` |
| five passes: the same failure with other ids and numbers, another wording, another class | three failures, 3 + 1 + 1, the first message shown | `passes_that_differ_only_in_ids_and_numbers_are_one_failure` |
| one pass an exception, the others plain failures | the count of each, in the JSON and in the text | `RepeatReleaseTest::the_phar_reports_why_a_test_failed_grouped_across_passes`, `…the_text_report_of_the_phar_lists_the_failures_under_the_test` |
| a message of 200, 201 characters; of 2 and 4 bytes a character | cut at 200 characters, ellipsis included | `a_long_message_is_cut_at_two_hundred_characters` |
| a `message` attribute · an indented text · CDATA · an empty element · `error` before `failure` | the attribute · the first line · the text as it is · an empty reason · the first element | `the_phar_reads_junit_files_other_tools_write` |
| Pest and a job with a failure that says nothing | the lines under each test, the class without its namespace, `(no message)` | `the_text_report_lists_each_failure_under_its_test` |
