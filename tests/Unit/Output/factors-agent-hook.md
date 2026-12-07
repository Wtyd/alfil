# Tabla de factores — formato de stop hook (`agent-hook` / `claude-code`)

Componentes: `OutputFormats::isAgentHook()` / `hasCleanStdout()` / `exitCodeFor()`,
`FlowResultRenderer::renderFormattedResult()` y `FlowRunner::repeatFormat()`.

Invariante: **para cualquier invocación, `--format=agent-hook` y `--format=claude-code` producen
la misma salida y el mismo exit code**. Lo único que puede diferir es el eco literal del nombre
tecleado (rechazo de `--repeat`).

Clase patógena: un punto de comparación que solo conoce una grafía. La otra cae a la rama de
texto: exit 1 y resumen humano en stdout. Para un stop hook eso es un bloqueo sin motivo.
Por eso las dos constantes de `OutputFormats` son privadas y el resto del código solo puede
preguntar `isAgentHook()`.

## Factores

| Factor | Clases de equivalencia | Valores |
|---|---|---|
| F1 — grafía | documentada, original, casi-acierto, otro formato, vacío | `agent-hook`, `claude-code`, `Agent-Hook`, `agent_hook`, `agenthook`, `agent-hook␠`, `␠claude-code`, `claude`, `agent-hook,claude-code`, `json`, `text`, `''` |
| F2 — comando | `flow`, `flows`, `job` | los tres |
| F3 — resultado | todo pasa, falla ≥ 1 job (con job saltado por `needs`) | pass, fail |
| F4 — `--repeat` | ausente, presente | sin, `--repeat=2` |
| F5 — flags que el formato ignora | presentes | `--show-progress`, `--report-json=PATH` |

## Decision table

| F1 | F3 | F4 | Salida |
|---|---|---|---|
| documentada / original | pass | no | stdout sin payload, exit 0, sin fichero de report |
| documentada / original | fail | no | una línea JSON `block`, exit 0, sin fichero de report |
| documentada / original | — | sí | exit 1, `--format=<grafía tecleada> describes a single run…` |
| casi-acierto | fail | no | aviso `Unknown format '<valor>'`, resumen de texto, exit 1 |
| otro formato / vacío | fail | no | exit 1 (sin cambios) |

## Cobertura

| Fila | Test |
|---|---|
| F1 completo × predicados | `OutputFormatsTest` (`agentHookSpellings`, `notAgentHookFormats`, `exitCodeCases`) |
| F1 × render | `FlowResultRendererTest` (`agentHookSpellings`, `handlerSelectionCases`) |
| F2 × F3 con F5, equivalencia de salida completa | `AgentHookAliasEquivalenceTest::both_spellings_produce_the_same_run` |
| F4 | `AgentHookAliasEquivalenceTest::repeat_refuses_…`, `RepeatTest` (`singleRunFormats`) |
| casi-acierto de extremo a extremo | `AgentHookAliasEquivalenceTest::a_near_miss_is_an_unknown_format_…` |
| binario distribuido | `OutputFormatsReleaseTest::agent_hook_format_is_the_same_format_as_claude_code` |

El test de equivalencia compara todo lo observable (bytes escritos, exit code, existencia del
report) y no campos elegidos a mano: mutar cualquiera de los tres puntos de comparación a una
sola grafía lo pone en rojo (comprobado al implementar).
