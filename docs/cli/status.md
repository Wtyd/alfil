# alfil status

Show the state of installed hooks and their synchronization with the configuration.

## Synopsis

```
alfil status [--config=PATH] [--format=text|json]
```

## Options

| Option | Description |
|---|---|
| `--config=PATH` | Path to configuration file. |
| `--format=text\|json` | Output format: `text` (default, human-readable table) or `json` (machine-readable, clean stdout). An unknown value warns on stderr and falls back to `text`. |

## Output

Shows:

- **hooks path** — whether `core.hooksPath` points at the hooks directory in use: `.alfil/hooks`, or `.githooks` for an installation made before 4.1. The report says when that directory is the deprecated one, and when `.githooks` still holds scripts that are no longer run because `.alfil/hooks` exists.
- **Event table** — each configured hook event with its status and targets:

| Status | Meaning |
|---|---|
| **synced** | Installed and matches configuration. |
| **missing** | Configured but not installed. Run `alfil hook` to fix. |
| **orphan** | Installed but not in configuration. |

An installed hook is a regular file of the hooks directory. Directories in it — `.githooks/history/`, where the run history was kept until 4.0 — are not listed.

### JSON payload

```json
{
  "version": 1,
  "hooksPath": { "configured": true, "value": ".alfil/hooks", "directory": ".alfil/hooks", "legacy": false },
  "events": [
    { "event": "pre-commit", "status": "synced", "executable": true, "targets": ["qa"], "callsRemovedBinary": false }
  ]
}
```

`hooksPath.directory` is the hooks directory in use and `hooksPath.legacy` is `true` when it is the deprecated `.githooks` (both added in 4.1); `configured` is `true` only when `core.hooksPath` equals that directory. Targets are emitted raw. `callsRemovedBinary` is `true` when the installed script still runs the `githooks` binary of 3.x, which no longer exists: the event looks synced but fails on every trigger until `alfil hook` regenerates the scripts. The text report lists those events with the same hint. A configuration that cannot be read (missing, v2 shape,
YAML) produces `{"version":1,"error":"…"}` and exit code 1.

## Examples

```bash
alfil status
alfil status --config=qa/alfil.php
alfil status --format=json
```

## See also

- [`alfil hook`](hook.md) — install hooks.
