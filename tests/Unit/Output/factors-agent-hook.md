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

---

# `--hook-event` — forma del payload por evento del agente

Componentes: `ResolvesHookEventFlag::resolveHookEventFlag()` (validación, en `app/`) y
`ClaudeCodeResultFormatter::format()` (forma del payload).

Invariantes:

- (a) sin `--hook-event` la salida es idéntica a la de 4.0;
- (b) el payload emitido tiene siempre la forma del evento pedido, también en el sustituto de
  «JSON encoding failed»;
- (c) una `--hook-event` que no se puede honrar nunca se ignora en silencio.

Clases patógenas: (1) la opción leída en un comando y no en los otros dos; (2) el sustituto de
codificación con la forma de Stop bajo `pre-tool-use` (alcanzable: `json_encode` rechaza UTF-8
inválido en la salida de un job); (3) un evento válido con un formato que no es el de hook,
aceptado sin efecto.

## Factores

| Factor | Clases de equivalencia | Valores |
|---|---|---|
| F1 — `--hook-event` | ausente, vacía, cada valor válido, casi-acierto | —, `''`, `stop`, `pre-tool-use`, `post-tool-use`, `PreToolUse`, `pre_tool_use`, `pretooluse`, `Stop`, `␠stop`, `stop,pre-tool-use`, `commit` |
| F2 — formato | hook (2 grafías), ausente/vacío, texto, estructurado, desconocido | `agent-hook`, `claude-code`, —, `''`, `text`, `json`, `junit`, `csv`, `agent_hook` |
| F3 — resultado | pasa, falla un job, falla solo por budget, salida no codificable | pass, KO, time-budget, byte `\xB1` |
| F4 — comando | `flow`, `flows`, `job` | los tres |

## Decision table

| F1 | F2 | F3 | Salida |
|---|---|---|---|
| ausente / vacía / `stop` / `post-tool-use` | hook | KO | `{"decision":"block","reason":R}`, exit 0 |
| `pre-tool-use` | hook | KO | `{"hookSpecificOutput":{"hookEventName":"PreToolUse","permissionDecision":"deny","permissionDecisionReason":R}}`, exit 0 |
| cualquiera válido | hook | budget | la forma del evento, con el motivo del budget |
| cualquiera válido | hook | no codificable | la forma del evento, con `alfil: JSON encoding failed` |
| cualquiera válido | hook | pass | vacío, exit 0 |
| casi-acierto | cualquiera | — | exit 1, `--hook-event expects one of: stop, pre-tool-use, post-tool-use; got 'X'.`; no corre ningún job |
| válido | no hook | — | exit 1, `--hook-event only applies to --format=agent-hook.`; no corre ningún job |
| ausente / vacía | no hook | — | sin cambios |

Casi-acierto con formato también erróneo: se informa del valor, no del formato.

## Cobertura

| Fila | Test |
|---|---|
| F1 × F2 completo, mensajes exactos | `ResolvesHookEventFlagTest` (`honouredCases`, `refusedCases`) |
| F1 válido × F3 completo, payload exacto | `ClaudeCodeResultFormatterTest::it_wraps_the_reason_in_the_shape_of_the_hook_event` |
| el renderer entrega el evento | `FlowResultRendererTest::agent_hook_format_hands_the_hook_event_to_the_formatter` |
| F4 × F1 de extremo a extremo; rechazo sin ejecutar jobs (fichero marcador) | `HookEventOptionTest` |
| invariante (a): `stop` y vacío ≡ sin opción, salida completa | `HookEventOptionTest::stop_and_an_empty_value_are_the_same_run_as_no_option` |
| binario distribuido | `OutputFormatsReleaseTest::hook_event_shapes_the_agent_hook_payload` |

Mutaciones comprobadas a mano al implementar (cada una pone ≥ 1 test en rojo): no propagar el
evento en `flow`, en `flows` y en `job`; no validarlo en `job`; el renderer sin pasarlo; el
sustituto de codificación con la forma de Stop; aceptar un formato no-hook.
