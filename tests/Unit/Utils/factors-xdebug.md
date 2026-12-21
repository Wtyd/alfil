# Factores — aviso de Xdebug

Componentes: `XdebugProbe::warning()` (detección) y `WarnsAboutXdebug` (cuándo se emite).
Tests: `XdebugProbeTest` (unitario) y `tests/System/Commands/XdebugWarningTest.php` (subproceso).

## Detección (`XdebugProbeTest`)

| Factor | Clases | Frontera |
|---|---|---|
| A. Extensión | no cargada · Xdebug 2 · Xdebug 3.0 (sin `xdebug_info`) · Xdebug 3.1+ | 3.0.0 exacto |
| B. Modos que informa 3.1+ | `[]` · uno · varios | `[]` |
| C. Modo en 3.0 | `XDEBUG_MODE` definido (gana) · solo ini · `off` · lista con `off` y espacios · vacío | `XDEBUG_MODE=""` frente a ini `debug` |

| # | A | B/C | Esperado |
|---|---|---|---|
| 1 | no cargada | — | sin aviso |
| 2 | 2.9.8 | — | aviso de versión 2, sin `XDEBUG_MODE` (no lo entiende) |
| 3 | 3.1+ | `[]` | sin aviso |
| 4 | 3.1+ | `[debug]` | aviso con `mode: debug` |
| 5 | 3.1+ | `[debug, coverage]` | `mode: debug,coverage` |
| 6 | 3.0.0 | env `off`, ini `debug` | sin aviso (env gana) |
| 7 | 3.0.0 | env no definido, ini `develop` | aviso `develop` |
| 8 | 3.0.0 | env `" debug , off "` | aviso `debug` |
| 9 | 3.0.0 | env `""`, ini `debug` | sin aviso (env vacío gana) |

## Emisión (`XdebugWarningTest`)

| Factor | Clases |
|---|---|
| D. Comando | `flow`, `flows`, `job`, `hook:run` |
| E. `XDEBUG_MODE` | `debug` · `off` |
| F. Formato | text · json · agent-hook |

Pairwise: cada comando con `debug` y `off` (8 casos); json con `debug` → aviso en stderr y stdout parseable;
agent-hook con `debug` → sin aviso; exit code igual con y sin aviso.
