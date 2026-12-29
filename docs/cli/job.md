# alfil job

Run a single job in isolation. Useful for debugging job configuration or running a specific check.

## Synopsis

```
alfil job <name> [options]
```

## Options

Most flags below are CLI overrides for keys declared under `flows.options` or in the job definition. The table here describes the CLI form; the linked sections in [Configuration: Options](../configuration/options.md) and [Configuration: Jobs](../configuration/jobs.md) carry defaults, types and validation semantics.

| Option | Description |
|---|---|
| `--fail-fast` | Forwarded to the flow-preparer infrastructure; for a single-job run it only affects re-stage behaviour on fix jobs. See [Options: Fail-fast and ignore-errors-on-exit](../configuration/options.md#fail-fast-and-ignore-errors-on-exit). |
| `--ignore-errors-on-exit` | Return exit code 0 even if the job fails (useful for advisory checks). See [Options: Fail-fast and ignore-errors-on-exit](../configuration/options.md#fail-fast-and-ignore-errors-on-exit). |
| `--dry-run` | Show command without executing. |
| `--format=FORMAT` | Output format: `text` (default), `json`, `junit`, `codeclimate`, `sarif`, `agent-hook`. See [How-To: Output Formats](../how-to/output-formats.md). |
| `--hook-event=EVENT` | With `--format=agent-hook`: the agent event the hook runs on — `stop` (default), `pre-tool-use` or `post-tool-use`. It selects the shape of the payload. An unknown value, or the option with another format, is an error (exit 1, nothing runs). See [How-To: AI Agent Hooks](../how-to/ai-hooks.md#run-around-a-tool-call-pretooluse-and-posttooluse). |
| `--agent=AGENT` | With `--format=agent-hook`: the agent that runs the hook — `claude` (default), `copilot`, `codex`, `gemini` or `cursor`. Its protocol sets the shape of the payload and where `--hook-input` reads the event, the edited files and the loop guard. An unknown value, or the option with another format, is an error (exit 1, nothing runs). See [How-To: AI Agent Hooks](../how-to/ai-hooks.md#choose-the-agent-agent). |
| `--hook-input` | With `--format=agent-hook`: read the hook event the agent sends on stdin. Skips the run when the agent is already continuing from a stop hook (`stop_hook_active`, or the field of the agent in `--agent`), checks only the edited files (`tool_input.file_path`, or where that agent puts them) unless `--files`, `--files-from` or a `--fast*` mode is given, and takes the event from `hook_event_name` unless `--hook-event` is given. See [How-To: AI Agent Hooks](../how-to/ai-hooks.md#what-hook-input-reads). |
| `--output=PATH` | Write the structured payload to `PATH` (only for `json` / `junit` / `codeclimate` / `sarif`). Default: stdout. See [Writing a report to a file](../how-to/output-formats.md#writing-a-report-to-a-file). |
| `--report-FORMAT=PATH` | Emit an extra report file alongside `--format`. One flag per format: `--report-json`, `--report-junit`, `--report-sarif`, `--report-codeclimate`. CLI overrides config entry by entry. See [Multi-report](../configuration/options.md#multi-report). |
| `--no-reports` | Ignore the `reports` section from config (CLI `--report-*` flags still apply). |
| `--fast` | Fast mode — analyze only staged files. See [Execution Modes](../execution-modes.md). |
| `--fast-branch` | Fast-branch mode — analyze branch diff files. The branch name comes from the [`main-branch` option](../configuration/options.md#available-options); see [Execution Modes](../execution-modes.md) and [Fast-branch fallback](../execution-modes.md#fast-branch-fallback). |
| `--fast-dirty` | Fast-dirty mode — analyze the unified working tree (tracked files modified vs `HEAD`, staged or unstaged, ∪ non-ignored untracked). Clean tree → job skipped, exit 0 (no fallback to `full`). Mutually exclusive with `--fast`, `--fast-branch`, `--files`, `--files-from`. See [Fast-dirty mode](../execution-modes.md#fast-dirty-mode-fast-dirty). |
| `--files=a,b,c` | Files mode — explicit list (CSV). Mutually exclusive with `--files-from`, `--fast`, `--fast-branch`, `--fast-dirty`. See [How-To: --files / --files-from](../how-to/files-flag.md). |
| `--files-from=PATH` | Files mode — read paths from a manifest file (one per line). |
| `--exclude-pattern=glob1,glob2` | Drop input paths that match any glob. Requires `--files` or `--files-from`. |
| `--no-ci` | Disable auto-detection of CI annotations. See [CI Annotations](../how-to/ci-cd.md#ci-annotations). |
| `--warn-after=N` / `--fail-after=N` | Override per-job time thresholds (seconds). See [Jobs: Per-job time threshold](../configuration/jobs.md#per-job-time-threshold-warn-after-fail-after). |
| `--no-time-budget` | Disable the per-job time threshold for this run. |
| `--memory-warn-above=N` / `--memory-fail-above=N` | Override per-job RSS thresholds (MB). See [Jobs: Per-job memory threshold](../configuration/jobs.md#per-job-memory-threshold-memory). |
| `--no-memory-budget` | Disable the per-job memory threshold for this run. |
| `--stats` | Activate RSS sampling and the summary table after the run. See [Options: Stats](../configuration/options.md#stats-stats). |
| `--stats-sort=exec\|name\|type` | Sort the `--stats` table: `exec` (default, completion order), `name`, or `type`. A non-`exec` value adds a leading `#` column with the execution order. Text table only. An unknown value warns on stderr and falls back to `exec`: `Warning: --stats-sort expects one of: exec, name, type (got 'nmae'). Falling back to exec.` |
| `--show-progress` | Force progress emission on stderr even when not a TTY. Useful in CI with `--format=json\|junit\|sarif\|codeclimate` to make long pipelines visible in the runner log. Every minute it also says [what is still running](../how-to/output-formats.md#force-progress-with-show-progress), in text format too. |
| `--diag` | Print a runtime diagnostics block (alfil version, platform, CPU/cgroup limit, available memory, load averages, start timestamp) before the run. Opt-in locally; **auto-on in CI**. See [Runtime diagnostics](../how-to/output-formats.md#runtime-diagnostics-and-absolute-timestamps). |
| `--message=TEXT` / `--message-file=PATH` | The commit message to validate, literal or from a file. Only for [`commit-msg`](../tools/commit-msg.md#manual-invocation) jobs, and mutually exclusive. |
| `--config=PATH` | Path to configuration file. |
| `-- ARGS...` | Extra arguments passed to the tool. Place after `--` separator. Each one reaches the tool as you typed it, as a single argument: quote it for your own shell and nothing else. |

## Examples

```bash
alfil job phpstan_src                  # Run a single job
alfil job phpstan_src --dry-run        # Show command without running
alfil job phpunit_all --format=json    # JSON v2 output to stdout
alfil job phpstan_src --format=sarif   # SARIF 2.1.0 to stdout
alfil job phpstan_src --format=sarif --output=reports/phpstan.sarif   # SARIF to a file
alfil job phpcs_src --fast             # Only staged files
alfil job phpcs_src --fast-dirty       # Working tree diff vs HEAD ∪ untracked
alfil job phpstan_src --files=src/User.php   # Files mode: single explicit file (IDE on-save)
alfil job phpstan_src --files-from=changed.txt   # Files mode: read paths from manifest
alfil job phpunit_all -- --filter=testFoo          # Pass extra args to the tool
alfil job phpstan_src -- --memory-limit=2G         # Override memory limit
alfil job phpunit_all -- --filter='UserTest|OrderTest'   # A value with a shell metacharacter: one argument
```

## Structured output

`job` accepts the same output formats as `flow` — `json`, `junit`, `codeclimate`, `sarif`. Payload on **stdout**; progress on **stderr only when attached to a TTY** (otherwise silent). Use `--show-progress` to force progress in scripts or CI; `--dry-run` never emits progress. Passing extra args after `--` (e.g. `-- --filter=...`) is preserved end-to-end in the generated command.

See [How-To: Output Formats](../how-to/output-formats.md) for the full schema.

## Exit codes

| Code | Meaning |
|---|---|
| `0` | Job passed. |
| `1` | Job failed. |
| `129` / `130` / `143` | The run was stopped from outside by `SIGHUP` / `SIGINT` (Ctrl-C) / `SIGTERM`, whatever the format. See [Stopping a run](../troubleshooting.md#stopping-a-run). |

## Conditions header

`job` prints the same `Settings:` **header** as [`flow` / `flows`](flows.md#conditions-header), one option per line, resolved through the `flows.options > default` cascade (per-flow options do not apply to standalone jobs). Its machine-readable counterpart is the [`effectiveOptions`](../how-to/output-formats.md#effective-options-and-conditions-header) block in JSON v2.

## See also

- [Configuration: Jobs](../configuration/jobs.md)
- [`alfil flow`](flow.md) — run a group of jobs.
- [`alfil flows`](flows.md) — run several flows or a meta-flow in a single plan.
