# alfil conf:check

Validate the configuration file with deep checks.

## Synopsis

```
alfil conf:check [--config=PATH] [--format=text|json]
```

## Options

| Option | Description |
|---|---|
| `--config=PATH` | Path to configuration file. |
| `--format=text\|json` | Output format: `text` (default, tables) or `json` (machine-readable, clean stdout). An unknown value warns on stderr and falls back to `text`. The exit code is the same in both formats (invalid config exits non-zero). |

## What it checks

- File exists in the expected location.
- Structure is correct (hooks/flows/jobs).
- Job types are supported.
- Argument types are valid (paths must be array, rules must be string, etc.).
- `paths` is not an empty list. An empty `'paths' => []` is not "analyse everything": the command is built without any path and most tools answer with a usage error at run time. It is reported as a warning, since the run itself is unchanged.
- Flow and hook references point to existing jobs/flows.
- Hook names are valid git events.
- Unknown configuration keys (warnings, with did-you-mean suggestions for typos).
- [Meta-flows](../configuration/flows.md#meta-flows): each `flows.<X>` declares exactly one of `jobs` or `flows`; `flows.<alias>.flows` only references existing **normal** flows (no nesting); the jobs/flows/meta-flows namespace is flat.
- [Multi-report](../configuration/options.md#multi-report): only `json`, `junit`, `sarif`, `codeclimate` keys are accepted; paths must be strings and writable.
- [Time budget](../configuration/options.md#time-budget-time-budget): positive integers; `warn-after < fail-after`; `time-budget` rejected inside a job (canonical keys at job level are flat `warn-after` / `fail-after`).
- [Job timeout](../configuration/jobs.md#killing-a-job-that-hangs-timeout): positive integer; a warning when it is lower than the job's `warn-after` or `fail-after`.
- [Memory budget](../configuration/options.md#memory-budget-memory-budget): positive integers; `warn-above < fail-above`; per-job `memory > memory-budget.warn-above` is flagged as a could-never-run configuration.
- [Allocator](../configuration/options.md#allocator-strategy-allocator): only `fifo` and `greedy` are valid.
- [Cores / native thread flag](../configuration/jobs.md#reserving-cores-cores-or-the-tools-native-flag): `cores` must be a positive integer; declaring both `cores` and the tool's native flag (`parallel`, `threads`, `jobs`, `processes`) emits a conflict warning; declaring `cores > 1` on a single-threaded tool (`phpmd`, `phpunit`, `phpcpd`) emits a no-benefit warning.
- [The flow rules](../configuration/jobs.md#the-flow-rules): for uncontrollable jobs whose declaration cannot be clamped by the runtime (`phpstan` reads `.neon`, `type: custom` is opaque), `conf:check` emits a cross-flow warning when `cores` (custom) or `maximumNumberOfProcesses` (phpstan) exceeds a flow's `processes`. The warning names the affected flow and explains that other jobs in it will wait in serial while the offending job runs. Same job referenced from multiple flows is validated against each flow independently.
- [Executable prefix](../configuration/options.md#executable-prefix): a warning when a job's script or executable already starts with the prefix it gets from its own `executable-prefix`, the global options or a flow that runs it, since the command would carry the prefix twice. The warning names the job and where the prefix comes from. `./x` and `x` count as the same word; `./x-2` does not match `./x`.
- [phpcpd](../tools/phpcpd.md): a deprecation when a `phpcpd` job would run `sebastian/phpcpd`, read from `vendor/composer/installed.json` in the directory the command runs in. A job whose `executable-path` points at another binary does not run it, and does not count. It is abandoned; its successor `phpcpd-next/phpcpd` installs the same binary.
- `--files` / `--files-from`: rejected when declared as keys inside `flow.options` or a job (CLI-only by design).
- [Per-entry admission rules (`only-files` / `exclude-files`)](../configuration/flows.md#per-entry-admission-rules-only-files-exclude-files): flow entries declared as `{job, only-files?, exclude-files?}` accept arrays of glob strings or `null` (cancels an inherited rule from `.local.php`). Empty list `[]` is rejected with a pointer to `null` for the cancel-inheritance pattern.
- [Branch-driven execution mode (`on`)](../configuration/flows.md#branch-driven-execution-mode-on): `flows.<X>.on` must be a `branch_pattern => attrs` map. Each `attrs` array accepts only scalar keys (today only `execution`). Unsupported `execution` values are rejected with a did-you-mean suggestion (`full`, `fast`, `fast-branch`, `fast-dirty`). Missing catch-all `*` pattern emits a warning. `flows.<X>.on.<branch>.execution` typos surface the same did-you-mean.
- [Job dependencies (`needs`)](../configuration/flows.md#job-dependencies-needs): the per-flow DAG is validated with DFS. Cycles of any length (`A -> A`, `A -> B -> A`, …) are rejected with the offending chain in the error message. `needs` targets must exist as job declarations in the same flow. The same job declared twice in `flows.<X>.jobs` is rejected. An empty `needs => []` list is rejected — the user is pointed at `null` (which cancels an inherited rule from `.local.php`).
- [Fast-dirty execution mode (`fast-dirty`)](../execution-modes.md#fast-dirty-mode-fast-dirty): accepted as a valid value of `execution` in `flows.<X>.execution`, `flows.<X>.on.<branch>.execution` and `jobs.<X>.execution`, alongside `full`, `fast`, `fast-branch`.

### Deep validation

The output includes tables with Options, Hooks, Flows, Jobs and the full command each job will execute. That command does not include the `executable-prefix`, which can differ from one flow to another, nor the thread flags (`--parallel`, `--threads`…), which depend on the budget of the run: `flow --dry-run` shows both. The table cuts a long command to 80 characters; `--format=json` has it whole. The Jobs table includes a **Status** column with:

- **Executable** — checks that the binary exists in the filesystem or PATH.
- **Paths** — checks that configured directories exist.
- **Config files** — checks that referenced config files (`.neon`, `.xml`) are accessible.

## Error levels

- **Errors** prevent execution.
- **Warnings** allow execution but indicate potential issues.

## JSON output

`--format=json` emits the full check as a single parseable document: global
`options`, `hooks`, `flows`, and a `jobs` array where each job carries its
resolved `command`, a `status` (`ok` / `warning` / `error`) and the list of
`issues`. Top-level `errors`, `warnings` and `deprecations` mirror the text
report; `valid` is `true` only when there are no errors (same exit code as text
mode).

```json
{
  "version": 2,
  "valid": true,
  "file": { "path": "/srv/app/alfil.php", "localPath": null },
  "options": { "processes": 8, "failFast": false, "timeBudget": null, "memoryBudget": null, "...": "..." },
  "hooks": [ { "event": "pre-commit", "targets": [ { "target": "qa", "onlyOn": [], "excludeOn": [], "onlyFiles": [], "excludeFiles": [] } ] } ],
  "flows": [ { "name": "qa", "meta": false, "jobs": ["phpstan", "phpcs"], "flows": [] } ],
  "jobs": [ { "name": "phpstan", "command": "…", "status": "ok", "issues": [] } ],
  "errors": [],
  "warnings": [],
  "deprecations": []
}
```

The `options` object always carries the **full execution-option set** with a
stable shape — `processes`, `failFast`, `mainBranch`, `fastBranchFallback`,
`executablePrefix`, `reports`, `timeBudget`, `memoryBudget`, `allocator`,
`stats`, `historySize`, `mergeFiles`. The two budgets are serialised **symmetrically**: `null`
when unset, or an object (`timeBudget: {warnAfter, failAfter}`,
`memoryBudget: {warnAbove, failAbove}`) when declared — so a consumer never has
to guess whether a key is simply absent. `reports` is always an object, `{}`
when no report is configured.

Every job declared in the file appears in `jobs[]`, including the ones the
parser rejected: those carry `"status": "error"`, an empty `command` and the
rejection reasons in `issues`, so `jobs[] | select(.status != "ok")` never
misses the most broken entries.

A configuration that cannot be read — a v2 (`Options`/`Tools`) shape, a YAML file, a
missing path — is not parsed: the payload is the error form (`valid: false`, the
message in `errors[0]`, no v3 blocks) and the exit code is 1. See
[Upgrading from v2](../migration/v2-to-v3.md). Schema version 1 (GitHooks 3.x)
carried a `legacy` marker and a `hint` for the v2 case; version 2 does not.

## Examples

```bash
alfil conf:check
alfil conf:check --config=qa/custom-alfil.php
alfil conf:check --format=json                              # machine-readable, clean stdout
alfil conf:check --format=json | jq '.jobs[] | select(.status != "ok")'
```

## See also

- [Configuration File](../configuration/file.md)
- [`alfil conf:init`](conf-init.md) — generate a configuration file.
