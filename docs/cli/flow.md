# alfil flow

Run a flow by name. A flow executes its configured jobs with the flow's options.

## Synopsis

```
alfil flow <name> [options]
```

## Options

Most flags below are CLI overrides for keys declared under `flows.options` or per-flow `options:`. The table here describes the CLI form; the linked sections in [Configuration: Options](../configuration/options.md) carry defaults, types, cascade rules and validation semantics.

| Option | Description |
|---|---|
| `--fail-fast` | Stop on first job failure. Overrides config value. See [Options: Fail-fast and ignore-errors-on-exit](../configuration/options.md#fail-fast-and-ignore-errors-on-exit). |
| `--processes=N` | Number of parallel processes. Overrides config value. `N` is a thread budget that is distributed across internally-parallel tools — see [Options: Thread budget](../configuration/options.md#thread-budget). |
| `--exclude-jobs=a,b` | Comma-separated list of jobs to skip. |
| `--only-jobs=a,b` | Comma-separated list of jobs to run. The others are left out of the run and of the report, as with `--exclude-jobs`: they do not appear as skipped. Cannot combine with `--exclude-jobs`. |
| `--dry-run` | Show the **full plan** without executing — the jobs that would run (with their resolved command) **and** the ones the mode discards (as `skipped` with a reason), with parity to a real run. The payload is marked `dryRun: true`. Combine with `--fast`/`--fast-branch`/`--fast-dirty` to preview "what would this flow run in that mode?". Works with all `--format` options. |
| `--format=FORMAT` | Output format: `text` (default), `json`, `junit`, `codeclimate`, `sarif`, `agent-hook`. See [How-To: Output Formats](../how-to/output-formats.md). |
| `--hook-event=EVENT` | With `--format=agent-hook`: the agent event the hook runs on — `stop` (default), `pre-tool-use` or `post-tool-use`. It selects the shape of the payload. An unknown value, or the option with another format, is an error (exit 1, nothing runs). See [How-To: AI Agent Hooks](../how-to/ai-hooks.md#run-around-a-tool-call-pretooluse-and-posttooluse). |
| `--agent=AGENT` | With `--format=agent-hook`: the agent that runs the hook — `claude` (default), `copilot`, `codex`, `gemini` or `cursor`. Its protocol sets the shape of the payload and where `--hook-input` reads the event, the edited files and the loop guard. An unknown value, or the option with another format, is an error (exit 1, nothing runs). See [How-To: AI Agent Hooks](../how-to/ai-hooks.md#choose-the-agent-agent). |
| `--hook-input` | With `--format=agent-hook`: read the hook event the agent sends on stdin. Skips the run when the agent is already continuing from a stop hook (`stop_hook_active`, or the field of the agent in `--agent`), checks only the edited files (`tool_input.file_path`, or where that agent puts them) unless `--files`, `--files-from` or a `--fast*` mode is given, and takes the event from `hook_event_name` unless `--hook-event` is given. See [How-To: AI Agent Hooks](../how-to/ai-hooks.md#what-hook-input-reads). |
| `--output=PATH` | Write the structured payload to `PATH` (only for `json` / `junit` / `codeclimate` / `sarif`). Default: stdout. See [Writing a report to a file](../how-to/output-formats.md#writing-a-report-to-a-file). |
| `--report-FORMAT=PATH` | Emit an extra report file alongside whatever `--format` writes. One flag per format: `--report-json`, `--report-junit`, `--report-sarif`, `--report-codeclimate`. CLI overrides config entry by entry. See [Multi-report](../configuration/options.md#multi-report). |
| `--no-reports` | Ignore the `reports` section from config (CLI `--report-*` flags still apply). PHPUnit `--no-coverage` style. |
| `--fast` | Fast mode — accelerable jobs analyze only staged files. See [Execution Modes](../execution-modes.md). |
| `--fast-branch` | Fast-branch mode — analyze files that differ from the main branch. The branch name comes from the [`main-branch` option](../configuration/options.md#available-options); see [Execution Modes](../execution-modes.md) and [Fast-branch fallback](../execution-modes.md#fast-branch-fallback). |
| `--fast-dirty` | Fast-dirty mode — analyze the unified working tree: tracked files modified vs `HEAD` (staged or unstaged) ∪ non-ignored untracked. Ideal for AI agentic hooks and mid-review checks. Clean tree → every job skipped, accelerable or not, exit 0 (no fallback to `full`). Mutually exclusive with `--fast`, `--fast-branch`, `--files`, `--files-from`. See [Fast-dirty mode](../execution-modes.md#fast-dirty-mode-fast-dirty). |
| `--files=a,b,c` | Files mode — accelerable jobs analyze only the explicit list (CSV). Mutually exclusive with `--files-from`, `--fast`, `--fast-branch`, `--fast-dirty`. See [How-To: --files / --files-from](../how-to/files-flag.md). |
| `--files-from=PATH` | Files mode — read the list of paths from `PATH` (one per line; `#` comments and blanks ignored; UTF-8 + CRLF tolerated). Use this when the list exceeds the shell `ARG_MAX` or comes from `git diff --name-only`. |
| `--exclude-pattern=glob1,glob2` | Drop input paths that match any glob (`*`, `**`, `?`). Requires `--files` or `--files-from`. See [How-To: --files / --files-from](../how-to/files-flag.md#-exclude-pattern). |
| `--branch=X` | Override the detected branch name used to resolve `flows.<name>.on => [branch_pattern => …]`. Wins over `$ALFIL_BRANCH`, CI env vars (`CI_COMMIT_REF_NAME`, `GITHUB_REF_NAME`, …) and `git rev-parse --abbrev-ref HEAD`. Only meaningful when the flow declares `on`. See [Branch-driven execution mode (`on`)](../configuration/flows.md#branch-driven-execution-mode-on). |
| `--repeat=N` | Run the flow `N` times (every pass runs, whatever its outcome) and report, test by test, which tests passed in some passes and failed in others, and with which exception and message each one failed. Reads the junit file of each job that declares `junit` (or `log-junit` on `phpunit`/`paratest`). `--repeat=1` is a normal run; with `--dry-run` it is ignored. Only `--format=text` and `--format=json` are accepted. See [How-To: Finding Flaky Tests](../how-to/flaky-tests.md). |
| `--flap-threshold=N` | With `--repeat`: a test that both passed and failed is **flaky** when its rarer outcome happened at least `N` times (default `1`); below that it is listed as **suspect** and does not fail the command. Without `--repeat` it warns and is ignored. |
| `--keep-junit=DIR` | With `--repeat`: copy the junit file of each job to `DIR` after every pass, as `<job>.pass-<N>.xml`, so the file of every pass survives and not only the last one. `DIR` is created when missing, and the pass files an earlier run left there for the same jobs are removed first. A pass that wrote no junit file leaves none. It changes neither the report nor the exit code. Without `--repeat` it warns and is ignored. See [How-To: Finding Flaky Tests](../how-to/flaky-tests.md#keeping-the-junit-file-of-every-pass). |
| `--monitor` | Show thread usage report after execution. With a structured `--format` (or `agent-hook`) the report goes to **stderr**, so stdout stays a single parseable payload. See [Options: Thread budget](../configuration/options.md#thread-budget). |
| `--save-history` | Persist this run to `.alfil/history/` for [`profile`](profile.md), even when `history-size` is not configured (window defaults to 100). Never persists on `--dry-run`. See [`alfil profile`](profile.md#enabling-history). |
| `--warn-after=N` / `--fail-after=N` | Override flow-level time-budget thresholds (seconds). See [Options: Time budget](../configuration/options.md#time-budget-time-budget). |
| `--no-time-budget` | Disable both per-job and flow-level time evaluation for this run. Mixing with `--warn-after` / `--fail-after` emits a stderr warning and ignores them. |
| `--memory-warn-above=N` / `--memory-fail-above=N` | Override flow-level memory-budget thresholds (MB). See [Options: Memory budget](../configuration/options.md#memory-budget-memory-budget). |
| `--no-memory-budget` | Disable both per-job and flow-level memory evaluation for this run. |
| `--allocator=fifo\|greedy` | Override the admission strategy. See [Options: Allocator strategy](../configuration/options.md#allocator-strategy-allocator). |
| `--stats` | Activate RSS sampling and the 5-column summary table after the run. See [Options: Stats](../configuration/options.md#stats-stats). |
| `--stats-sort=exec\|name\|type` | Sort the `--stats` table: `exec` (default, completion order), `name`, or `type`. A non-`exec` value adds a leading `#` column with the execution order. Text table only; JSON keeps execution order (see [`executionOrder`](../how-to/output-formats.md#per-job-fields)). An unknown value warns on stderr and falls back to `exec`: `Warning: --stats-sort expects one of: exec, name, type (got 'nmae'). Falling back to exec.` |
| `--no-ci` | Disable auto-detection of CI annotations (GitHub Actions / GitLab CI). See [CI Annotations](../how-to/ci-cd.md#ci-annotations). |
| `--show-progress` | Force progress emission on stderr even when not a TTY. Useful in CI with `--format=json\|junit\|sarif\|codeclimate` to make long pipelines visible in the runner log. Every minute it also says [what is still running](../how-to/output-formats.md#force-progress-with-show-progress), in text format too. |
| `--diag` | Print a runtime diagnostics block (alfil version, platform, CPU/cgroup limit, available memory, load averages, start timestamp) before the run. Opt-in locally; **auto-on in CI** regardless of the flag. See [Runtime diagnostics](../how-to/output-formats.md#runtime-diagnostics-and-absolute-timestamps). |
| `--config=PATH` | Path to configuration file. |

## Examples

```bash
alfil flow qa                                    # Run the 'qa' flow
alfil flow lint --fail-fast                      # Run with fail-fast
alfil flow qa --exclude-jobs=phpunit,phpcpd      # Skip specific jobs
alfil flow qa --only-jobs=phpstan_src,phpmd_src  # Run only these jobs
alfil flow qa --dry-run                          # Full plan (would-run + skipped), no execution
alfil flow qa --dry-run --format=json            # Dry-run plan as JSON (dryRun: true)
alfil flow qa --fast --dry-run                   # Preview which jobs fast mode would run vs skip
alfil flow qa --processes=4                      # Run with 4 parallel processes
alfil flow qa --format=json                      # JSON v2 (AI / CI / scripts), to stdout
alfil flow qa --format=junit                     # JUnit XML for test reporting, to stdout
alfil flow qa --format=codeclimate               # GitLab Code Quality report, to stdout
alfil flow qa --format=sarif                     # SARIF 2.1.0, to stdout
alfil flow qa --format=sarif --output=reports/qa.sarif   # SARIF to a file
alfil flow qa --report-sarif=reports/qa.sarif --report-junit=reports/junit.xml \
                                                    # Multi-report: 4 formats in one run
                 --report-codeclimate=reports/cc.json --report-json=reports/qa.json
alfil flow qa --format=json --no-reports         # AI/script: JSON to stdout, no side-effect files
alfil flow qa --fast                             # Only staged files
alfil flow qa --fast-branch                      # Only branch diff files
alfil flow qa --fast-dirty                       # Working tree diff vs HEAD ∪ untracked
alfil flow ci --branch=master                    # Force branch for flows.ci.on resolution
alfil flow qa --files=src/User.php               # Files mode: explicit single file
alfil flow qa --files-from=changed.txt           # Files mode: from manifest
alfil flow qa --files-from=changed.txt --exclude-pattern='**/*Test.php'
                                                    # Drop tests from the manifest
alfil flow qa --monitor                          # Show thread usage report
alfil flow qa --diag                             # Print runtime diagnostics block first
alfil flow qa --no-ci                            # Opt out of CI annotations
alfil flow qa --config=qa/custom-alfil.php    # Use custom config
```

## Structured output

- **`--format=json`** emits JSON v2: top-level `version`, `executionMode` (reflects the actual `--fast`/`--fast-branch`/`--fast-dirty` flag), `passed`, `failed`, `skipped`, and a `jobs` array with `type`, `exitCode`, `paths`, `skipped`, `skipReason`, `fixApplied`, `command` and `output`. Jobs cancelled by `--fail-fast` appear with `skipped: true` and `skipReason: "skipped by fail-fast"`.
- **`--format=junit`** emits JUnit XML compatible with `mikepenz/action-junit-report` and similar. Skipped jobs emit `<skipped>` elements.
- **`--format=codeclimate`** emits a GitLab Code Quality JSON array. `location.path` is relative to the CWD.
- **`--format=sarif`** emits a SARIF 2.1.0 report for GitHub Code Scanning. `artifactLocation.uri` is relative to the CWD.

All four structured formats print to **stdout** by default. Pass `--output=PATH` to write the payload to a file instead (equivalent to `--format=FORMAT > PATH` for scripts that already rely on shell redirection).

### stderr progress is TTY-aware

Progress lines (`OK`, `Done.`, colours) write to **stderr** **only when a TTY is attached** (interactive terminal). From scripts, agents, pipes or CI stderr is **silent by default** — `--format=json | jq …` works without `2>/dev/null`:

```bash
# No redirection needed — stderr is naturally empty off a TTY
alfil flow qa --format=json | jq '.jobs[] | select(.success == false)'
```

Force progress in long-running CI pipelines with `--show-progress`:

```bash
alfil flow qa --format=json --show-progress --output=reports/qa.json
```

`--dry-run` never emits progress (no real execution to measure). See [How-To: Output Formats](../how-to/output-formats.md) for the full schema and stderr rules.

## Exit codes

| Code | Meaning |
|---|---|
| `0` | All jobs passed. |
| `1` | One or more jobs failed. |
| `129` / `130` / `143` | The run was stopped from outside by `SIGHUP` / `SIGINT` (Ctrl-C) / `SIGTERM`, whatever the format. See [Stopping a run](../troubleshooting.md#stopping-a-run). |

With `--repeat`, the exit code comes from the flaky test report instead: `1` when a test is flaky or failed in every pass, or when a job declaring `junit` produced no readable file in any pass; `0` otherwise, `suspect` tests included. An invalid `--repeat` / `--flap-threshold`, a single-run `--format`, a flow without any junit file, two jobs sharing one, or a `--keep-junit` directory that cannot be used exit `1` before running anything.

## Conditions header

`flow` prints a **conditions header** at the start of every run with the resolved options and their source — one row per option, aligned, every row carries its `(source)` parenthesis (including `(default)`):

```
Settings:
  processes     = 4     (cli)
  fail-fast     = false (default)
  mode          = full  (default)
  time-budget   = none  (default)
  memory-budget = none  (default)
  allocator     = fifo  (default)
  stats         = false (default)
```

The header writes to stdout in text mode and to stderr when a structured format is combined with `--show-progress`. Its machine-readable counterpart is the [`effectiveOptions`](../how-to/output-formats.md#effective-options-and-conditions-header) block in JSON v2.

## See also

- [Configuration: Flows](../configuration/flows.md)
- [Configuration: Options](../configuration/options.md)
- [`alfil flows`](flows.md) — run several flows or a meta-flow in a single plan.
- [`alfil job`](job.md) — run a single job.
- [How-To: Finding Flaky Tests](../how-to/flaky-tests.md) — `--repeat`, `--flap-threshold` and `--keep-junit` in practice.
