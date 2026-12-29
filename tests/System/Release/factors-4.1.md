# Factor table — what 4.1 fixes and adds, as seen from the `.phar`

The unit and system suites own the decision tables (`tests/Unit/Hooks/factors-githooks-entries.md`,
`tests/Unit/Flaky/factors.md` tables D and E). They run against the source. This table is the part of
them a user can reach from the command line, run against the binary that is shipped: every row fails
against the 4.1 release candidate built before these changes.

```
INVARIANTE(S):
  I1. Only a regular file of the hooks directory is a hook: `status` reports nothing else and
      `hook:clean` removes nothing else. `hook:clean` always ends with core.hooksPath unset.
  I2. `--keep-junit` changes neither the flap report nor the exit code, and a directory it cannot
      use stops the command before the first pass.
  I3. The failures of a test add up to the passes it failed in, whatever tool wrote the junit file.
```

## `status` and `hook:clean` — what is in the hooks directory

The binary runs against the repository's own hooks directory, `.alfil/hooks/` since the repository
moved its hooks there; `ReleaseTestCase` puts its scripts and `core.hooksPath` back after every test.
The run history only ever sat beside the hooks in the `.githooks/` of before 4.1, so those rows make
that directory themselves: one in a throwaway repository, the other in this tree, where it is a
leftover that `hook:clean` also goes through.

| in the hooks directory | command | result | test |
|---|---|---|---|
| `.githooks/`: a script and `history/` | `status`, text and JSON | `history` is not an event and has no row | `AlfilDirectoryReleaseTest::the_run_history_beside_the_hooks_of_before_is_not_reported_as_a_hook` |
| `.alfil/hooks/`: a directory named after a configured event, a script that is not configured | `status --format=json` | the event is `missing`, not executable; the script is `orphan` | `StatusReleaseTest::a_directory_named_after_a_configured_event_leaves_it_missing` |
| `.githooks/`: a script and `history/` with a run | `hook:clean` | exit 0, scripts removed, the run intact, `core.hooksPath` unset | `CleanHookTest::it_removes_the_hooks_and_keeps_the_run_history` |
| `.alfil/hooks/`: scripts and an empty directory · a dotfile | `hook:clean` | exit 0, scripts removed, the entry and `.alfil/hooks/` kept, message says so | `CleanHookTest::it_keeps_what_is_not_a_hook_and_the_directory_with_it` |
| `.alfil/hooks/`: scripts only | `hook:clean` | `.alfil/hooks/` removed | `CleanHookTest::it_removes_the_directory_when_only_hook_scripts_were_in_it` |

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

## The `.alfil/` directory

`AlfilDirectoryReleaseTest` runs the binary in a throwaway git repository: the hooks are installed
for real and a commit has to fire them. The decision tables are in
`tests/Unit/Configuration/factors.md`, `tests/Unit/Hooks/factors-githooks-entries.md` («4.1 · two
locations») and `tests/Unit/History/factors.md`; every row below fails against the release candidate
built before the directory existed, except the ones marked *unchanged*.

```
INVARIANTE(S):
  I4. A project of before 4.1 needs to move nothing: its configuration is read, its hooks fire
      and its history is charted exactly as they were.
  I5. The new location wins wherever both exist, and what that leaves unread or unused is said.
  I6. No command moves or deletes anything by itself; moving the hooks is `hook:clean` + `hook`.
```

| Part | Found in the project | Result | test |
|---|---|---|---|
| configuration | `.alfil/alfil.php` and `alfil.php` | the first is read by `conf:check` and by a run; the other is named as ignored | `the_configuration_of_the_alfil_directory_is_read_first` |
| configuration | `.alfil/alfil.php` with its `.local.php`, and `alfil.php` | the nine commands that read a configuration read the first, with its override | `every_command_reads_the_same_file` |
| configuration | the same, and `--config` naming a third file, in a directory with a space | the nine read that one | `every_command_reads_the_same_file` |
| configuration | `.alfil/alfil.php` with a relative tool, `paths` and report; run from the root, and from `sub/` with `--config` | the three start in the working directory, never beside the file | `the_paths_of_the_configuration_start_in_the_working_directory` |
| configuration | only `alfil.php` (*unchanged*) | read, no warning, no deprecation | `a_project_without_the_directory_reads_its_configuration_as_before` |
| configuration | `.alfil/alfil.php`, `alfil.local.php` in the root | the override is reported as not applied | `an_override_left_behind_in_the_root_is_reported` |
| configuration | none; `conf:init -n` | `.alfil/alfil.php` created and read; no `.gitignore` written | `conf_init_creates_the_configuration_in_the_alfil_directory` |
| history | none; a run with `--save-history` | written to `.alfil/history`; `git status` lists the configuration and nothing of the history | `the_run_history_is_written_to_the_alfil_directory_and_git_does_not_see_it` |
| history | two runs in `.githooks/history` | `profile:list` shows them with the new one; a window of three, at the fourth run, drops the oldest from the old directory | `a_history_recorded_before_is_read_and_rotated_with_the_new_one` |
| hooks | none | `.alfil/hooks`, `core.hooksPath` set to it, a commit fires the hook | `a_new_project_gets_its_hooks_in_the_alfil_directory` |
| hooks | `.alfil/hooks`; `hook` again | the same script, executable, and one value of `core.hooksPath` | `installing_the_hooks_twice_is_the_same_as_installing_them_once` |
| hooks | installed; then the flow gets another job (*unchanged*) | the commit runs the new one, without `hook` | `a_change_in_the_jobs_of_the_flow_needs_no_reinstall` |
| hooks | `.githooks/pre-commit` | rewritten in place, the commit fires it, no `.alfil`; `hook`, `status` (text and JSON) and `conf:check` (JSON and stderr) report the deprecation | `hooks_installed_before_keep_working_in_githooks_and_are_reported_as_deprecated` |
| hooks | `.githooks` with only `history/` | not an installation: `.alfil/hooks` | `a_githooks_directory_with_only_the_history_does_not_keep_the_hooks_there` |
| hooks | `.githooks/pre-commit` and `history/`; `hook:clean`, then `hook` | hooks in `.alfil/hooks`, the commit fires them, no deprecation left, the history where it was | `hook_clean_and_then_hook_move_the_hooks_to_the_alfil_directory` |
| hooks | `.alfil/hooks`, `core.hooksPath` still `.githooks` | `status` says to run `alfil hook`; `hook` fixes it | `a_clone_still_pointing_at_githooks_is_told_to_run_hook` |
| hooks | scripts in both | `.alfil/hooks` used, the leftover reported and kept; `hook:clean` empties both and unsets `core.hooksPath` | `hooks_left_in_githooks_are_reported_and_hook_clean_removes_both` |

The release tests that run against this repository's own tree (`StatusReleaseTest`, `CleanHookTest`,
`HookV3ReleaseTest`) cover `.alfil/hooks`, where the repository keeps its hooks. `.githooks` is
covered by the rows above, which make it in the throwaway repository.

