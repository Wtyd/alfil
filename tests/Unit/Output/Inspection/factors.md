# Factor tables — diagnostic JSON output (FEAT-20)

Components that add `--format=json` to the diagnostic commands (`conf:check`,
`status`, `system:info`). Each table is materialised as a `@dataProvider` in the
sibling test file.

## A. `ResolvesDiagnosticFormat::resolveDiagnosticFormat()`

INVARIANT: returns `'text'` or `'json'`; warns to stderr **iff** the input is a
non-empty, unsupported value.

| Factor | Equivalence classes | AVL |
|---|---|---|
| `--format` value | absent (`''`), `text`, `json`, invalid (`csv`) | the empty string vs a present value |

| `--format` | output | warning |
|---|---|---|
| `''` (absent) | `text` | no |
| `text` | `text` | no |
| `json` | `json` | no |
| `csv` (invalid) | `text` | yes |

PATHOGENIC CLASS: invalid value must NOT raise/exit — it falls back to `text`
(consistency with `flow`). Covered: `ResolvesDiagnosticFormatTest::formatCases`.

## B. `SystemInfo::status()`

INVARIANT: classification of `processes` against `cpus` is correct at the
boundary `processes == cpus`.

| Factor | Equivalence classes | AVL |
|---|---|---|
| configFound | false (`processes === null`), true | — |
| processes vs cpus | `>`, `== cpus`, `== 1`, `2..cpus` | `cpus`, `cpus + 1`, `1`, `2` |

| configFound | processes vs cpus | status | warning |
|---|---|---|---|
| false | — | `no-config` | null |
| true | `processes > cpus` | `warning` | message |
| true | `processes == 1` (1 ≤ cpus) | `tip` | null |
| true | `2 ≤ processes ≤ cpus` | `ok` | null |

### B2. Memory (4.2)

| available memory | largest job (p95 of the history) | processes × largest vs available | status |
|---|---|---|---|
| known | known | `>` | `warning` (after the CPU one, which wins) |
| known | known | `==` | `ok` |
| known | unknown (no history) | — | as table B |
| unknown (Windows) | known | — | as table B |

PATHOGENIC CLASS: `processes == cpus` → `ok` (a `>`→`>=` mutant would mislabel it
`warning`). Covered: `SystemInfoTest::statusCases` (`processes == cpus` row).

## C. `conf:check` job status (assembled in `CheckConfigurationFileCommand::buildJobsPayload`)

INVARIANT: a job is `ok` only when it builds AND validates clean.

| validateJob | buildCommand | status | issues |
|---|---|---|---|
| `[]` | ok | `ok` | `[]` |
| `[w1, …]` | ok | `warning` | `[w1, …]` |
| — | throws | `error` | `[exception message]` |

PATHOGENIC CLASS: a job whose `buildCommand()` throws must be `error` (not `ok`)
and must NOT change the exit code (job issues never flip `valid`). Covered at the
command level: `CheckConfigurationFileJsonTest`.

### C2. Verdict × format

INVARIANT: `valid`, the errors and the exit code are the same in text and in JSON.
Each format adds them up on its own.

| what is wrong | `errors` | exit | last line of the text |
|---|---|---|---|
| nothing | `[]` | 0 | `… has the correct format.` |
| a warning of the parser (an unknown key) | `[]` | 0 | the same |
| a warning about the command of a job | `[]` | 0 | `… is correct, but some jobs have validation warnings …` |
| an error of the parser | it | 1 | — |
| a report that cannot be written, of `flows.options` or of one flow | it | 1 | — |
| an error in `options`, `jobs`, `flows` and `hooks`, and a report | the five | 1 | — |

PATHOGENIC CLASS: the reports. The command checks them and not the parser, so
each format has to carry them to its own verdict, once for `flows.options` and
once per flow. Covered: `CheckConfigurationFileJsonTest::configurationsAndTheirErrors`.

### C3. Where the error is × what is launched

INVARIANT: a configuration is valid or not as a whole: what the parser rejects, no
command runs. The reports of C2 are not the parser's.

| where the error is | `flow`, `flows`, `job`, `hook:run` |
|---|---|
| nowhere | run |
| in another flow · in a job no flow has · in the hook of another event | exit 1, nothing runs |

Covered: `CheckConfigurationFileJsonTest::errorsAwayFromWhatRuns`.

## D. `StatusJsonFormatter` targets

INVARIANT: targets are emitted raw for every status; the text placeholders
(`—`, `(not in configuration)`) never leak into JSON.

| status | targets | json targets |
|---|---|---|
| synced/missing/orphan | `[a, b]` | `[a, b]` |
| synced | `[]` | `[]` |
| orphan | `[]` | `[]` (NOT `(not in configuration)`) |

Covered: `StatusJsonFormatterTest::rawTargetsCases`.
