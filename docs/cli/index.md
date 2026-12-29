# CLI Reference

Alfil is built on [Laravel Zero](https://laravel-zero.com/). Run `alfil list` to see all available commands. Every command that reads a configuration file accepts `--config=PATH` (absolute or relative); every command that produces structured output accepts `--format=json` and writes a stable [JSON v2 schema](../how-to/output-formats.md#json-v2) on stdout.

The commands fall into four groups by purpose.

## Execution

Run a flow, a combined plan or a single job. These commands honour the [execution modes](../execution-modes.md), the [thread budget](../configuration/options.md#thread-budget), the time and memory budgets, and the structured-output contracts.

| Command | What it does |
|---|---|
| [`alfil flow <name>`](flow.md) | Run a single flow. |
| [`alfil flows <name1> <name2>…`](flows.md) | Run several flows or a declarative [meta-flow](../configuration/flows.md#meta-flows) as a single combined plan. Replaces the "two CI steps with two `composer install`" pattern with a single invocation. |
| [`alfil job <name>`](job.md) | Run a single job in isolation. Useful when iterating on one tool's config. Accepts `-- <args>` to forward extra arguments to the underlying tool. |

## Configuration

Generate, validate and upgrade the configuration file.

| Command | What it does |
|---|---|
| [`alfil conf:init`](conf-init.md) | Generate `.alfil/alfil.php`, optionally auto-detecting tools under `vendor/bin/`. Interactive or non-interactive. |
| [`alfil conf:check`](conf-check.md) | Deep validation: structure, references, paths, executables, configs, deprecations and *did-you-mean* suggestions. Exits 1 when there is any error. The first thing to run when something looks wrong — see [Troubleshooting](../troubleshooting.md). |

## Inspection

Look at the system, the install, and the on-disk state without modifying anything.

| Command | What it does |
|---|---|
| [`alfil status`](status.md) | Show whether hooks are installed for the current repository and which `core.hooksPath` is active. |
| [`alfil system:info`](system-info.md) | Show CPU detection (cgroup-aware) and how `processes` resolves on the current host. Use to size budgets in CI runners. |
| [`alfil cache:clear`](cache-clear.md) | Clear QA tool cache directories. Resolves the **effective** cache path per tool (reads `.neon` / `psalm.xml` / `phpunit.xml` / etc.) rather than relying on hard-coded defaults. |

## Hook management

| Command | What it does |
|---|---|
| [`alfil hook`](hook.md) | Install git hooks in `.alfil/hooks` via `core.hooksPath` (no overwrite of `.git/hooks/`, but git stops running what is there). It keeps no copy of a script it replaces. |

## Common flags

Most flags are shared across `flow`, `flows` and `job`. Rather than repeat them here, see each command page — or [Configuration: Options](../configuration/options.md) for the canonical reference (the page CLI flags override).
