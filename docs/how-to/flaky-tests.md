# Finding Flaky Tests

A flaky test passes on one run and fails on the next with no code change in between: random data from factories, shared state between parallel workers, timing, ordering. It usually shows up as a red CI job that someone re-runs until it goes green, and nobody learns *which* test it was.

`alfil flow <name> --repeat=N` runs the flow N times, reads the junit file each test job writes, and crosses the results **test by test**. A test that passed every time is stable, one that failed every time is broken, and one that did both is flaky.

!!! important "Repeat, not retry"
    `--repeat` always runs the N passes, whatever their outcome, and reports what changed. It never re-runs a failure until it passes: that would hide the flaky test instead of finding it.

## 1. Tell each test job where its junit file is

`--repeat` reads the junit XML your test runner already knows how to write. Declare its path with the `junit` key:

```php
'jobs' => [
    'tests' => [
        'type'   => 'custom',
        'script' => 'php artisan test --parallel --log-junit=reports/junit.xml',
        'junit'  => 'reports/junit.xml',
    ],
],
'flows' => [
    'flaky' => ['jobs' => ['tests']],
],
```

The flow needs a name of its own: a flow and a job cannot share one.

`phpunit` and `paratest` jobs that already declare `log-junit` need nothing else: that path is used when `junit` is absent. A `pest` job, or any `custom` job, needs `junit` — Alfil cannot guess where the tool writes.

A relative path is resolved from the directory you run Alfil in. Each job needs its own path: two jobs writing the same file would overwrite each other's results, so `--repeat` refuses to start.

## 2. Run the flow N times

A flow made of the test jobs only keeps the passes short. `--only-jobs` does the same on an existing flow.

```bash
alfil flow flaky --repeat=10
alfil flow qa --repeat=10 --only-jobs=tests
```

Every pass runs, even after a failure. Before each pass, the declared junit files are deleted, so a pass that crashes without writing one is reported as such and never read as the previous pass's results. To keep the file of every pass, see [Keeping the junit file of every pass](#keeping-the-junit-file-of-every-pass).

## 3. Read the report

```text
Pass 1/10: jobs 1 passed, 0 failed, 0 skipped (41.02s)
Pass 2/10: jobs 0 passed, 1 failed, 0 skipped (40.87s)
…

Flaky test report: flow 'flaky', 10 passes, flap threshold 1

  FLAKY     7/10 passed  Tests.Feature.OrderTest::it_applies_the_discount  (tests)
            2x PDOException: SQLSTATE[HY000] [2002] Connection refused
            1x ExpectationFailedException: Failed asserting that 90 is identical to 100.
  FAILING   0/10 passed  Tests.Unit.PriceTest::it_rounds_half_up  (tests)
            10x ExpectationFailedException: Failed asserting that 2.5 is identical to 3.

Summary: 812 stable, 1 flaky, 0 suspect, 1 failing, 3 always skipped.
```

| Class | Meaning | Fails the command |
|---|---|---|
| `stable-pass` | Passed every time it ran. | No |
| `flaky` | Both passed and failed, and the rarer outcome reached the threshold. | **Yes** |
| `suspect` | Both passed and failed, below the threshold. Listed so you can keep an eye on it. | No |
| `stable-fail` | Failed every time it ran: a real failure, not a flaky one. | **Yes** |
| `always-skipped` | Skipped (or incomplete) every time. | No |

A `skipped` or `incomplete` outcome is neither a pass nor a failure. `stable-pass` and `stable-fail` get a `-with-skips` variant when some passes skipped the test or did not report it at all.

### Why a test failed

Under each test, the report lists the failures it gave and in how many passes: the class of the exception and the first line of its message. That is what tells a broken environment from an unstable test — two passes lost to a `PDOException` because the database went away are not the same finding as one pass where the assertion did not hold.

The same failure rarely reads the same twice: messages carry durations, ids, temporary paths. Two passes count as one failure when they have the same exception class and their messages differ only in numbers, hexadecimal ids or UUIDs — `Timeout after 5.123s reading /tmp/run-6b1bdc0e/cache.json` and `Timeout after 0.5s reading /tmp/run-9f3c2a71/cache.json` are one line with `2x`. The message shown is the one of the first pass it was seen in, cut at 200 characters. The most frequent failure comes first.

!!! note "Read the type first"
    The exception class comes from the `type` attribute of the junit file and is exact. The message is read from the text PHPUnit, ParaTest and Pest write around it, and grouping it is a heuristic: two assertions that differ only in their values (`… 404 is identical to 200`, `… 500 is identical to 200`) count as one failure. To see everything a pass printed, [keep its junit file](#keeping-the-junit-file-of-every-pass).

**Warnings** list what the counts leave out: a pass whose junit file was not written or could not be parsed, a test reported twice in the same file (the worst outcome is kept), and a job that produced no readable junit file in any pass — that one fails the command, because nothing was measured.

## The flap threshold

By default one occurrence is enough: a test that passed 9 times and failed once is flaky. When a suite carries known noise, raise the bar with `--flap-threshold=N`: the rarer outcome must happen at least N times for the test to count as flaky; below that it is listed as `suspect` and does not fail the command.

```bash
alfil flow flaky --repeat=20 --flap-threshold=3
```

The threshold is a count, not a percentage, so its meaning does not change with the number of passes.

## Machine-readable report

`--format=json` prints the report as one JSON document (its own schema, `version: 1`), and `--output=PATH` writes it to a file:

```bash
alfil flow flaky --repeat=10 --format=json --output=reports/flaky.json
jq -r '.tests[] | select(.class == "flaky") | .test' reports/flaky.json
# Tests that lost a pass to the database, whatever their class
jq -r '.tests[] | select(any(.failures[]; .type == "PDOException")) | .test' reports/flaky.json
```

```json
{
    "version": 1,
    "flow": "flaky",
    "repeat": 10,
    "threshold": 1,
    "success": false,
    "summary": { "stable": 812, "flaky": 1, "suspect": 0, "failing": 1, "alwaysSkipped": 3 },
    "tests": [
        { "job": "tests", "test": "Tests.Feature.OrderTest::it_applies_the_discount", "class": "flaky",
          "passed": 7, "failed": 3, "skipped": 0, "absent": 0,
          "failures": [
              { "type": "PDOException", "message": "SQLSTATE[HY000] [2002] Connection refused", "count": 2 },
              { "type": "PHPUnit\\Framework\\ExpectationFailedException",
                "message": "Failed asserting that 90 is identical to 100.", "count": 1 }
          ] }
    ],
    "jobs": [
        { "name": "tests", "junit": "reports/junit.xml", "passed": 7, "failed": 3, "skipped": 0, "readablePasses": 10 }
    ],
    "anomalies": [],
    "collisions": [],
    "inconclusiveJobs": []
}
```

`tests` lists every test with its counts and its `failures` — the distinct failures of the test, each with the exception class as the junit file has it (`type`, empty when the file gives none), one line of `message` and the number of passes it was seen in (`count`). The counts of a test's failures add up to its `failed`; a test that never failed carries an empty list. `anomalies` lists the passes left out (`missing`, `corrupt`, or `stale` when the previous file could not be removed). The other formats (`junit`, `sarif`, `codeclimate`, `agent-hook`) describe a single run and are refused with `--repeat`.

## Keeping the junit file of every pass

Because the junit files are deleted before each pass, only the last pass's file is left when the command ends. To look at what a test printed in the pass where it failed, keep them all with `--keep-junit=DIR`:

```bash
alfil flow flaky --repeat=10 --keep-junit=reports/passes
```

```text
reports/passes/
  tests.pass-1.xml
  tests.pass-2.xml
  …
  tests.pass-10.xml
```

After every pass, the file of each job that declares `junit` is copied to `DIR` as `<job>.pass-<N>.xml`. In the job's name, anything other than letters, digits, `_`, `-` and `.` becomes `-`.

- **`DIR` is created** when it does not exist. A relative path is resolved from the directory you run Alfil in.
- **The files of an earlier run are removed first.** Before the first pass, every `<job>.pass-<N>.xml` of a job of this run is deleted from `DIR`, so a run of 3 passes never leaves the `pass-7` of last week beside its own. Any other file in `DIR` is left alone.
- **Only what the pass wrote is copied.** A pass that wrote no junit file leaves no file for that pass; a file that was written but does not parse is copied as it is — it is the one worth opening.
- **The report does not change.** The classification, the JSON document and the exit code are the same with and without the option.

The command stops before the first pass, with exit `1`, when `DIR` cannot be used — it is a file, it cannot be created or written to — or when two jobs would be kept under the same name. Without `--repeat` (or with `--repeat=1`) the option warns and is ignored.

## A setup job before the tests

Tests that need something done first — a database migrated, a cache cleared, fixtures loaded — can have another job of the flow do it. Make the test job wait for it with [`needs`](../configuration/flows.md#job-dependencies-needs):

```php
'flows' => [
    'flaky' => ['jobs' => ['prepare', ['job' => 'tests', 'needs' => ['prepare']]]],
],
'jobs' => [
    'prepare' => ['type' => 'custom', 'script' => 'php artisan migrate:fresh --seed'],
    'tests'   => [
        'type'   => 'custom',
        'script' => 'php artisan test --log-junit=reports/junit.xml',
        'junit'  => 'reports/junit.xml',
    ],
],
```

The setup job runs again in every pass, before the tests. It declares no `junit`, so it is listed in `jobs` with `"junit": null` and its own counts, and never in `tests`.

What happens when it fails depends on how often:

| The setup job fails | The test job | Report | Exit code |
|---|---|---|---|
| In some passes | Is skipped in those passes: no junit file is written. | Each of those passes is listed in `anomalies` as `missing` and left out of the counts of every test. | Not affected: the passes that did run decide. |
| In every pass | Never runs. | `tests` is empty and the test job is listed in `inconclusiveJobs`: nothing was measured. | `1` |

A pass where the setup failed is never counted against a test: the test did not run, so it neither passed nor failed. The text report says so on its own lines:

```text
Job 'prepare' (no junit file) failed in 1 of 3 passes.

Warnings:
  - Pass 2, job 'tests': junit file was not written; the pass is left out of its counts.
```

## What `--repeat` ignores

`--save-history`, `--monitor`, `--diag`, `--report-*` and the `reports` section describe one run, so a repeated run neither writes them nor prints them; a warning on stderr names the flags you passed. `--dry-run` shows the plan once and does not repeat anything.

## See also

- [`alfil flow`](../cli/flow.md) — every option of the command.
- [Jobs: common keywords](../configuration/jobs.md#common-keywords) — the `junit` key.
- [PHPUnit](../tools/phpunit.md) and [Paratest](../tools/paratest.md) — `log-junit`.
