# Factor tables — the job and the tool it launches

## 1. How the tool ended × what it printed × type

Invariant: the exit code of a tool that did not run, or that died, is never a success.

| Factor | Classes |
|---|---|
| Exit code | 126, the shell cannot run it · 127, there is no such tool · 137, killed · 255, a PHP fatal error |
| It printed | nothing · an error · a whole report of phpcbf, with everything fixed |
| Type | all of `JobRegistry` but `commit-msg`, which launches nothing |

Failed in every cell: `JobAbstractTest::a_tool_that_did_not_run_or_died_is_never_a_success`.

Pathological: any of the four with a whole report, in phpcbf. It is the only type that reads what the tool
printed, because its 1 and its 2 changed meaning in PHPCS 4. The table of those two is in
`tests/Unit/Execution/FlowExecutorPhpcbfVerdictTest.php`.

The other fixers have an exit code for "there is something to fix". With `dry-run` or `test` it is a failure:

| Type | Exit code |
|---|---|
| php-cs-fixer | 8 |
| rector | 2 |
| pint | 1 |

`JobAbstractTest::a_fixer_that_only_checks_fails_when_there_is_something_to_fix`.

## 2. What a `custom` job launches

| `script` | `executable-path` | `paths` | It launches |
|---|---|---|---|
| yes | yes | yes | the executable, with the paths |
| yes | yes | no | the script |
| yes | no | yes | the script, with the paths |
| yes | no | no | the script |
| no | yes | yes | the executable, with the paths |

The same with `executable-prefix`, which goes in front of what is launched. `executable-path` alone, with neither
of the other two, gives an empty command. It has no test: that is not what it should do.

The first three are in `JobBuildCommandTest::custom_job_launches_the_executable_with_paths_and_the_script_without_them`;
the other two, in `::custom_job_runs_script_verbatim` and `::custom_job_with_paths_builds_structured_command`.
