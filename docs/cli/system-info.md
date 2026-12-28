# alfil system:info

Show the CPUs and the memory of the machine and the configured `processes`.

## Synopsis

```
alfil system:info [--config=PATH] [--format=text|json]
```

## Options

| Option | Description |
|---|---|
| `--config=PATH` | Path to configuration file. |
| `--format=text\|json` | Output format: `text` (default, human-readable) or `json` (machine-readable, clean stdout). An unknown value warns on stderr and falls back to `text`. |

## Output

- **CPU count** detected on the system.
- **Memory**, total and available. Inside a container, the limit of the container; the disk cache that the system can free counts as available.
- **Largest job**: the 95th percentile of the memory peak of the job that uses the most, over the [run history](profile.md#enabling-history). Only shown when the history recorded peaks (runs with `--stats`).
- **Processes** configured in the configuration file.
- **Warning** if `processes` exceeds the available CPUs, or if `processes` copies of the largest job do not fit in the available memory.

### JSON payload

```json
{
  "version": 2,
  "cpus": 32,
  "processes": 6,
  "memory": {
    "totalMb": 12000,
    "availableMb": 10000,
    "perProcessMb": 1666,
    "largestJobMb": 1700
  },
  "warning": "'processes' (6) times the memory of the largest job (1700 MB) exceeds the available memory (10000 MB). Declare a 'memory-budget'."
}
```

`processes` is `null` when no usable configuration is found. Each `memory` field is `null` when it cannot be known: on Windows, which does not report memory, or without a history for `largestJobMb`. `warning` is `null` unless the processes over-subscribe the CPUs or the memory; the CPUs are reported first.

!!! note "Version 2"
    4.2 added the `memory` object and the memory warning. A consumer that read `version: 1` keeps its fields.

## Examples

```bash
alfil system:info
alfil system:info --config=qa/alfil.php
alfil system:info --format=json
```

## See also

- [Configuration: Options](../configuration/options.md) — the `processes` option.
- [How-To: Parallel Execution](../how-to/parallel-execution.md)
