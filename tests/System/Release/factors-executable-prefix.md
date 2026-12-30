# Factors — whose `executable-prefix` a job gets

Component: `FlowPreparer::applyExecutablePrefix()`, reached through four commands that hand it
different options. Tests: `ExecutablePrefixReleaseTest`, where the prefix signs in a file for the job
it runs. That a prefix is not written twice is in `tests/Unit/Configuration/factors-repeated-prefix.md`.

```
INVARIANTE(S):
  I1. The nearest one wins: the job, then the flow that runs it, then `flows.options`.
  I2. `''` and `null` are an answer, "none", and not the lack of one.
  I3. The options of a flow count only when that flow is what runs: not with `alfil job`, not with a
      hook that points at the job, and not with several flows at once.
  I4. A job says its prefix with a string, or `null`. Anything else is an error of the file, and
      nothing runs: it is not read as "none".
```

| Who runs it | job says `JOB` | job says `''` | job says `null` | job says nothing |
|---|---|---|---|---|
| `flow qa`, which declares `FLOW` | `JOB` | none | none | `FLOW` |
| `flow bare`, which declares `''` | `JOB` | | | none |
| `flows qa bare` | `JOB` | none | none | `GLOBAL` |
| `job X` | `JOB` | none | none | `GLOBAL` |
| a hook that points at `qa` | `JOB` | none | none | `FLOW` |
| a hook that points at the job | `JOB` | none | none | `GLOBAL` |

`conf:check` runs nothing and shows every command without a prefix.

A job that says a list, a number or a boolean (I4): `conf:check` gives `valid: false` with
`Job 'X': 'executable-prefix' must be a string or null.`, and `flow` ends with exit code 1 before
any job starts. The values, one by one, are in `tests/Unit/Configuration/factors.md`.
