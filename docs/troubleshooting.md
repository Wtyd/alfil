# Troubleshooting

Common error and warning messages emitted by [`conf:check`](cli/conf-check.md), by the runtime when executing a flow or job, and by the hook installer. Look up the literal text you got in the snippets below.

## `conf:check` errors

Run [`alfil conf:check`](cli/conf-check.md) to validate your configuration without executing any tool. The command exits 1 when there is any error. It lists them all, except that inside one flow it may stop at the first, so run it again after fixing it.

### Flows

| Message | Cause | Fix |
|---|---|---|
| `Flow 'X' declares both 'jobs' and 'flows'; pick one.` | A flow has both keys. A flow is either a regular flow (`jobs`) or a meta-flow (`flows`). | Remove the one you don't need. See [Meta-flows](configuration/flows.md#meta-flows). |
| `Flow 'X' has neither 'jobs' nor 'flows'.` | The flow entry is empty. | Declare `jobs: [...]` (regular) or `flows: [...]` (meta-flow). |
| `Flow 'X' must have a non-empty 'jobs' array.` | `jobs: []` or wrong type. | Add at least one job ref. |
| `Meta-flow 'X' must have a 'flows' array.` / `'flows' must be a list of non-empty strings.` | Wrong shape for a meta-flow. | Use `'flows' => ['qa', 'lint']` referencing existing regular flows. |
| `Flow 'X': 'execution' must be one of: full, fast, fast-branch, fast-dirty.` | Unknown value in `flows.<X>.execution`. | Pick a valid [execution mode](execution-modes.md). |

### Branch-driven execution mode (`on`)

| Message | Cause | Fix |
|---|---|---|
| `Flow 'X': 'on' must be an array of branch patterns.` | `on` is not a map. | Use `'on' => ['master' => ['execution' => 'full'], '*' => ['execution' => 'fast-branch']]`. |
| `Flow 'X' on rule: branch pattern must not be empty.` | Empty key in the `on` map. | Remove the empty entry. |
| `Flow 'X' on rule for 'pattern': attributes must be an object.` | The value next to a branch pattern is not an array. | Wrap attributes in an array: `'master' => ['execution' => 'full']`. |
| `Flow 'X' on rule for 'pattern': 'execution' must be one of: …. Did you mean '…'?` | Typo in the mode name. | Apply the suggestion. |
| `Flow 'X' on rule for 'pattern': unknown attribute 'executon'. Did you mean 'execution'?` | Unknown attribute under `on.<pattern>`. | Today only `execution` is supported. |

See [Branch-driven execution mode (`on`)](configuration/flows.md#branch-driven-execution-mode-on).

### Per-entry admission (`only-files` / `exclude-files`)

| Message | Cause | Fix |
|---|---|---|
| `Flow 'X' job ref 'Y': 'only-files' must be a string, array of strings, or null.` | Wrong type. | Use an array of glob strings, or `null` to cancel an inherited rule. |
| `Flow 'X' job ref 'Y': 'only-files' must not be empty. Use null to disable an inherited rule.` | `'only-files' => []`. | Use `null` to disable inheritance; an empty list is meaningless. |
| `Flow 'X' job ref 'Y': 'only-files' contains an empty pattern.` | One element is `''`. | Remove or replace with a real glob. |
| `Flow 'X' job ref 'Y': 'only-files' contains duplicate pattern 'P'.` | Same pattern listed twice. | Deduplicate. |
| `Flow 'X' job ref 'Y': unknown key 'K'. Did you mean '…'?` | A flow-entry object accepts only `job`, `needs`, `only-files`, `exclude-files`. | Fix the typo. |

See [Per-entry admission rules](configuration/flows.md#per-entry-admission-rules-only-files-exclude-files).

### Job dependencies (`needs`)

| Message | Cause | Fix |
|---|---|---|
| `Flow 'X': 'needs' has a cycle: A -> B -> A.` | The dependency graph contains a cycle. | Break the cycle. Self-loops (`A -> A`) and transitive cycles are both reported. |
| `Flow 'X': job 'Y' is declared more than once.` | The same job appears twice under `flows.<X>.jobs`. | Keep one entry; merge `needs` / admission rules into it. |
| `Flow 'X' job ref 'Y': 'needs' must be a string, array of strings, or null.` | Wrong type. | Use an array of job names, or `null` to cancel an inherited rule. |
| `Flow 'X' job ref 'Y': 'needs' must not be empty. Use null to disable an inherited rule.` | `'needs' => []`. | Use `null` instead. |
| `Flow 'X' job ref 'Y': 'needs' contains an empty job name.` / `duplicate job name 'Z'.` | Bad item in the list. | Fix or remove the offending entry. |

See [Job dependencies (`needs`)](configuration/flows.md#job-dependencies-needs).

### Options and budgets

| Message | Cause | Fix |
|---|---|---|
| `'warn-after' (N) must be less than 'fail-after' (M).` | Inverted thresholds. | `warn-after` must trigger before `fail-after`. |
| `'warn-above' (N) must be less than 'fail-above' (M).` | Inverted memory thresholds. | Same rule. |
| `'fail-after' must be a positive integer (seconds).` | Zero, negative or non-integer. | Use a positive integer. |
| `Flows 'X' run jobs in parallel with no 'memory-budget': …` (`conf:check`) | `processes` above 1, two or more jobs that can run at the same time and no `memory-budget`: jobs are admitted by cores alone. | Declare a [`memory-budget`](how-to/parallel-execution.md#memory-budget-and-2d-scheduling), or ignore it on a machine with memory to spare. |
| `Flow 'X': 'merge-files' is only read from 'flows.options'; it is ignored here.` | The key is in the `options` of a flow. | Move it to `flows.options`: hook conditions need it before any flow is chosen. |
| `'timeout' (N) is lower than 'fail-after' (M), which will never be reached.` | The job is killed before the threshold can judge it. | Raise `timeout` or drop the threshold. |
| `'warn-above' must be a positive integer (MB).` | Same family for memory budgets. | Use a positive integer in megabytes. |
| `'memory' must be either a positive integer (MB) or an object …` | Wrong shape on per-job `memory`. | Use `'memory' => 1500` (short form) to reserve memory, or `'memory' => ['warn-above' => N, 'fail-above' => M]` to set thresholds. |
| `'reports' must be a map of format => path.` | Wrong shape. | Use `'reports' => ['sarif' => 'reports/qa.sarif']`. |

See [Options reference](configuration/options.md).

### Job keys (warnings)

| Message | Cause | Fix |
|---|---|---|
| `Job 'X': key 'paths' is an empty list; the tool will run without any path.` | `'paths' => []`, often an array built from a filter that came back empty. `conf:check` still reports the configuration as valid, but the tool runs without a single path and usually fails with a usage error. | List at least one path, or leave the job out of the flow when there is nothing to analyse. |

### Removed keys (errors)

| Message | Cause | Fix |
|---|---|---|
| `Job 'X': key 'executablePath' was removed in 4.0. Use 'executable-path'.` | One of the camelCase keys inherited from v2 (`executablePath`, `otherArguments`, `ignoreErrorsOnExit`, `failFast`), deprecated in 3.3 and removed in 4.0. The job is rejected; every removed key present is reported, each naming its kebab-case form. | Rename the key as the message says. See [Upgrading from v2](migration/v2-to-v3.md#step-2-rename-the-camelcase-keys). |

### Unknown keys (warnings)

Unknown keys never block execution — they always surface as **warnings** with a *did-you-mean* suggestion when the typo is close to a known key. Example:

```
⚠ Flow 'qa' job ref 'phpstan_src': unknown key 'only_files'. Did you mean 'only-files'?
```

Apply the suggestion; the canonical keys use kebab-case.

## CLI conflicts

| Message | Cause | Fix |
|---|---|---|
| `--files and --files-from are mutually exclusive` | Both flags supplied. | Pick one — CSV list or manifest file. |
| `--fast-dirty and --fast are mutually exclusive` (or any other pair from `--fast` / `--fast-branch` / `--fast-dirty` / `--files` / `--files-from`) | More than one input-set flag. | Each flag defines a different "what to analyse" semantics; pick one. |
| `no input files provided` (exit 1, nothing runs) | The `--files-from` manifest is empty once blanks and comments are left out. | Skip the command when there is nothing to check. |
| `--exclude-pattern requires --files or --files-from` | It was used alone or with a `--fast*` mode. | It only filters an explicit list. |
| `Options --exclude-jobs and --only-jobs cannot be used together.` | Both flags supplied. | Use one or the other. |

## Runtime — why a job was skipped (`skipReason`)

When a job has `skipped: true` in `--format=json` (or appears with `⏩` in text mode), the `skipReason` field tells you why. Reference of the values you can see:

| `skipReason` | Meaning |
|---|---|
| `no changes to validate` | `--fast` / `--fast-branch` / `--fast-dirty` produced an empty input set (clean working tree, branch matches base, no staged files). The mode intentionally does **not** fall back to `full`. |
| `no staged files match its paths` | `--fast`, `--fast-branch` or `--fast-dirty`: the change set is non-empty but no file of it falls under the job's `paths`. |
| `no input files match its paths` | `--files` / `--files-from`: no file in the supplied list matches the job's `paths`. |
| `tool reported no input files after applying internal exclusions` | PHPStan (`No files found to analyse`) or PHPCS (`All specified files were excluded`) dropped 100 % of the input through its own ruleset. Tolerated since 3.3.3. |
| `no files in the change set match its only-files rule` | The [`only-files`](configuration/flows.md#per-entry-admission-rules-only-files-exclude-files) of the job in this flow matches none of the changed files. |
| `every file in the change set is filtered by its exclude-files rule` | Its `exclude-files` leaves none. |
| `needs X failed` | Upstream dependency in `needs` failed. |
| `needs X was skipped` | Upstream dependency was skipped (e.g. by `only-files` or by an earlier `needs` propagation). |
| `needs A, B failed` / `needs A, B were skipped` | Multiple upstream failures, or multiple upstream skips. |
| `needs X did not run` | The run ended before that dependency could start. |
| `does not fit the cores or memory budget of the run` | The job reserves more than the budget, so it can never be admitted. |
| `needs A failed, B was skipped` | Mixed causes. |
| `skipped by fail-fast` | A previous job in the flow failed while `fail-fast: true` was active and this job had not yet started. |
| `flow memory-budget exceeded` | The flow-level memory budget fired `fail-above`; the job was either killed or never admitted. |
| `interrupted by SIGTERM` (`SIGINT`, `SIGHUP`) | The run was [stopped from outside](#stopping-a-run) before this job started. |

## Hook installation

| Message | Cause | Fix |
|---|---|---|
| `No hooks defined in configuration. Nothing to install.` | The config file has no `hooks` block or it is empty. | Declare at least one hook event under `hooks`. See [Configuration: Hooks](configuration/hooks.md). |
| `Could not delete $hook hook` / `Error installing hook $hook` | Permission issue writing to the hooks directory. | Check filesystem permissions; ensure `.alfil/hooks/` (or `.githooks/`) is writable. |
| Existing hooks from another tool | `alfil hook` keeps no copy. It overwrites a script with the same name in its directory (in `.git/hooks/` with `--legacy`), and once `core.hooksPath` is set git no longer runs what is in `.git/hooks/`. | Copy your scripts elsewhere before installing, and call them from a [`custom`](tools/custom.md) job. |

## Configuration file loading

| Message | Cause | Fix |
|---|---|---|
| `Configuration file not found: $path` | `--config=PATH` points at a non-existent file. `$path` is the path as resolved against the current directory (a relative `--config=qa/x.php` shows up as `/your/project/qa/x.php`), so the message tells you which file was actually looked up. Same text and exit code `1` in `conf:check`, `flow`, `flows` and `job`; with `conf:check --format=json` it is `errors[0]` and `valid` is `false`. | Check the path against the directory you run the command from. |
| `Configuration file not found. Expected alfil.php in .alfil/, in the project root or in qa/ (or pass --config=PATH).` | No `--config` given and no `alfil.php` in `.alfil/`, in the project root nor in `qa/`. | Create one with [`conf:init`](cli/conf-init.md), or pass `--config=PATH`. |
| `v2 configuration format (Options/Tools) is not supported since 4.0: $path. Migrate it with GitHooks 3.8 ('githooks conf:migrate') before upgrading.` | The file is a v2 configuration: `Options` and/or `Tools` at the top level and no `hooks` / `flows` / `jobs`. 4.0 does not read it. Same text and exit code `1` in every command; `conf:check --format=json` puts it in `errors[0]`. | Migrate with GitHooks 3.8 first, or write the v3 file by hand. See [Upgrading from v2](migration/v2-to-v3.md). |
| `YAML configuration files are not supported since 4.0: $path. Migrate it with GitHooks 3.8 ('githooks conf:migrate') to githooks.php before upgrading.` | A `.yml` / `.yaml` file, either passed with `--config` or left behind in the project root or `qa/` with no `alfil.php` next to it. The file is rejected on its extension and never parsed. | Migrate with 3.8 (it converts YAML to PHP), then delete the `.yml`. |
| `Unsupported configuration file type '.json': $path. Expected a .php file.` | `--config` points at a file whose extension is neither `.php` nor `.yml`. | Pass a `.php` file. |
| `PHP configuration file does not return an array.` | The `.php` config file is missing `return [ ... ];`. | Ensure the file ends with `return $config;` or similar. |

## CI- and environment-specific

### `--fast-branch` with shallow clones

`actions/checkout@v4` defaults to `fetch-depth: 1`, which leaves no history to diff against the base branch. Alfil fetches what is missing from `origin`, in steps of 50, 200 and 1,000 commits, until it finds where the branch started. The run falls back according to [`fast-branch-fallback`](configuration/options.md#available-options) (defaults to `full`) when that point is further away, when the fetches take more than 60 seconds together, or when the runner cannot reach the remote from the job (no credentials, no network). Up to 4.1 it always fell back.

If it still falls back, check that the main branch is known — a clone of a single branch does not say which one it is, so set [`main-branch`](configuration/options.md#available-options) unless your CI exports it — or bring the history with the checkout:

```yaml
- uses: actions/checkout@v4
  with:
    fetch-depth: 0   # full history
```

### Stopping a run

When a CI runner cancels the job, or you press Ctrl-C, Alfil stops the jobs in flight with everything they started (`SIGTERM`, then `SIGKILL` after 5 seconds), skips the ones that had not started, prints the report of what it got to and exits with `128` + the signal: `143` for `SIGTERM`, `130` for Ctrl-C, `129` for a closed terminal. The jobs cut short carry `killedReason: "interrupted by SIGTERM"`. A run stopped this way is not saved to the history. With `--repeat`, a run stopped during its first pass prints no report.

This needs the `pcntl` PHP extension. Debian and Ubuntu packages and Homebrew include it in the CLI; the official Docker images do not (`docker-php-ext-install pcntl`). Without it, and always on Windows, the signal kills Alfil at once and what its jobs had started may keep running; `--stats` says so on stderr.

`nohup` does not keep a run alive when its terminal closes: the jobs never inherited its protection. Start the run in its own session (`setsid alfil flow qa`) instead.

### Detached HEAD with `flows.<X>.on`

If a flow declares an [`on`](configuration/flows.md#branch-driven-execution-mode-on) map and the run happens on a detached HEAD (`git rev-parse --abbrev-ref HEAD` returns `HEAD`), the resolver errors out and points you at:

- `--branch=X` (CLI flag on `alfil flow`)
- `$ALFIL_BRANCH` (environment variable)

Set one of those when running on detached HEAD. Flows without `on` continue to work on detached HEAD unchanged.

### Memory budget on Windows

RSS sampling is not available on Windows. The runtime emits a one-time warning:

```
⚠ Memory budget disabled: RSS sampling not available on Windows
```

…and disables `memory-budget` and per-job `memory:` thresholds. The 2D allocator still schedules using reservations; `--stats` still reports cores info.

### Xdebug slows Alfil down

When the PHP that runs Alfil has Xdebug on, `flow`, `flows`, `job` and `hook:run` say so once on stderr:

```
⚠ Xdebug is on (mode: debug) and slows Alfil down. Run it with XDEBUG_MODE=off to go faster.
```

Xdebug makes Alfil's own work (reading the diff, deciding which files each job gets) slower, how much depending on its mode, and in a large project that work is the time before the first job starts. Run it with `XDEBUG_MODE=off alfil flow qa`, or set `xdebug.mode=off` in the `php.ini` of the CLI. With Xdebug 2, which has no `XDEBUG_MODE`, the warning asks for a PHP without the extension. The tools each job starts are not affected: they handle their own Xdebug. The warning does not change stdout or the exit code, and it is not printed with `--format=agent-hook`, where stderr is the feedback the agent reads.

## Surprising behaviours and how to avoid them

### Skip cascades from `needs`

Declaring `only-files` on an upstream job but not on its dependents propagates as `skipReason: 'needs X was skipped'`. This is correct but can surprise. To make both skip in lockstep (the intended pattern in monorepos), declare the **same** `only-files` on the dependent:

```php
'jobs' => [
    ['job' => 'yarn_install', 'only-files' => ['**/*.{js,ts,vue,json}']],
    ['job' => 'eslint',
     'needs'      => ['yarn_install'],
     'only-files' => ['**/*.{js,ts,vue,json}'],   // mirror the upstream
    ],
],
```

See [Composition with `only-files` / `exclude-files`](configuration/flows.md#composition-with-only-files-exclude-files).

### `fail-fast` in 3.4 no longer terminates running jobs

Jobs already running when another fails are allowed to finish naturally. `fail-fast` cancels **pending** work, not in-flight work. Direct or transitive descendants in the `needs` DAG receive `skipReason: 'needs X failed'`; siblings receive `skipped by fail-fast`. Previous releases sent SIGTERM to running jobs — that behaviour is gone.

### Per-flow options ignored in multi-flow runs

When you invoke `alfil flows X Y` (two normal flows) or a mixed meta-flow + extra flows run, per-flow `options:` blocks are intentionally ignored. The cascade collapses to `cli > flows.options > default`. A notice on stderr names the ignored sources so you know what is not being applied.

See [`alfil flows` invocation modes](cli/flows.md#invocation-modes).
