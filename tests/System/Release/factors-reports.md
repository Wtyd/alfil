# Factor tables — what a run hands over, as seen from the `.phar`

The formatters have their own tables beside their unit tests. These are the conditions that only cross
in the binary: how the run ends, where it runs and what it was asked for.

```
INVARIANTE(S):
  I1. Every report asked for is written, whole, however the run ends.
  I2. With a structured format, stdout is the report byte for byte, and so is the file of `--output`.
      stderr has nothing that was not asked for.
  I3. In CI, what each job says goes inside its own group or section, which is always closed.
```

## 1. What makes the run fail × the four reports

| What fails | Exit | In JSON and JUnit |
|---|---|---|
| a job | 1 | that job failed, the next one ran |
| a job, with `--fail-fast` | 1 | the ones left, `skipped by fail-fast` |
| the `timeout` of a job | 1 | that job killed, with its reason |
| the memory budget | 1 | that job killed, with its reason |
| the time budget | 1 | every job passed and the run did not |
| SIGTERM | 143 | one job over, one interrupted, one that never started |

In every row, SARIF and Code Climate have the issues of the tool that finished.
`MultiReportReleaseTest::phar_writes_every_report_of_a_run_that_fails`, in a folder that does not exist yet
and with one more row for the main format in a file. The last row of the table is
`InterruptedRunReleaseTest::phar_writes_the_reports_of_the_run_a_signal_stops`.

## 2. Format × environment × options

| Factor | Classes |
|---|---|
| Format | json · junit · codeclimate · sarif |
| Environment | none · GitHub · GitLab · a PHP that shows its own warnings |
| Options | none · all that write something: `--show-progress --stats --diag`, with 4 processes |

Eight rows: each format and each CI with both classes of options, but for junit with none, which is in the
test of `--output`. Pathological: every option at once, for each of them writes through its own class.
`OutputFormatsReleaseTest::stdout_is_the_report_and_stderr_only_what_was_asked_for` and
`::output_flag_writes_payload_to_file_for_each_structured_format`.

## 3. CI × processes × how the job ends

| | passes | fails | killed by its `timeout` |
|---|---|---|---|
| GitHub, one process | its group, closed | and its annotation, with the message | the same |
| GitLab, several | its section, folded | open, with what it said, once | the same |
| either with `--no-ci`, one and several | the text of a run outside CI | the same | |

`CIIntegrationReleaseTest`. Two cells are left out on purpose, because what they do today is not what they
should: GitHub with several processes, whose groups cross, and GitLab with one, which shows the output of a
failed job twice.

## 4. Tool × what it is asked for

| Tool | It has to get | Issues in its sample |
|---|---|---|
| phpstan | `--error-format=json` | 2 |
| phpcs | `--report=json` | 2 |
| phpmd | `json`, in second place | 2 |
| psalm | `--output-format=json` | 2 |
| parallel-lint | `--json` | 2 |
| rector, checking | `--output-format=json` | 2 changes and an error |

All of them in SARIF and in Code Climate, with rule, path and line. php-cs-fixer, pint and phpcpd have their
own tests in the same class.
`CodeQualityReportsReleaseTest::phar_asks_each_tool_for_its_report_and_gives_every_issue_in_it`.

## 5. The same job, by `flow` and by `job`

Both runners take the same steps, and nothing but this keeps them the same: stdout, stderr, exit code and the
four reports. `JobCommandTest::it_says_the_same_as_a_flow_with_only_that_job`.
