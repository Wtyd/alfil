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
- (b) el payload emitido tiene siempre la forma del evento pedido, también con una salida que no es
  UTF-8 (`factors-encoding.md`);
- (c) una `--hook-event` que no se puede honrar nunca se ignora en silencio.

Clases patógenas: (1) la opción leída en un comando y no en los otros dos; (2) una salida que
`json_encode` rechaza, por no ser UTF-8, deja al agente sin el motivo; (3) un evento válido con un formato que no es el de hook,
aceptado sin efecto.

## Factores

| Factor | Clases de equivalencia | Valores |
|---|---|---|
| F1 — `--hook-event` | ausente, vacía, cada valor válido, casi-acierto | —, `''`, `stop`, `pre-tool-use`, `post-tool-use`, `PreToolUse`, `pre_tool_use`, `pretooluse`, `Stop`, `␠stop`, `stop,pre-tool-use`, `commit` |
| F2 — formato | hook (2 grafías), ausente/vacío, texto, estructurado, desconocido | `agent-hook`, `claude-code`, —, `''`, `text`, `json`, `junit`, `csv`, `agent_hook` |
| F3 — resultado | pasa, falla un job, falla solo por budget, salida que no es UTF-8 | pass, KO, time-budget, byte `\xB1` |
| F4 — comando | `flow`, `flows`, `job` | los tres |

## Decision table

| F1 | F2 | F3 | Salida |
|---|---|---|---|
| ausente / vacía / `stop` / `post-tool-use` | hook | KO | `{"decision":"block","reason":R}`, exit 0 |
| `pre-tool-use` | hook | KO | `{"hookSpecificOutput":{"hookEventName":"PreToolUse","permissionDecision":"deny","permissionDecisionReason":R}}`, exit 0 |
| cualquiera válido | hook | budget | la forma del evento, con el motivo del budget |
| cualquiera válido | hook | no es UTF-8 | la forma del evento, con `U+FFFD` en lugar del byte |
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
evento en `flow`, en `flows` y en `job`; no validarlo en `job`; el renderer sin pasarlo; aceptar un
formato no-hook.

---

# `--hook-input` — el evento del hook leído de stdin

Componentes: `AgentHookInput::fromJson()` (parser, `src/Execution`) y
`ResolvesHookInput::resolveAgentHook()` (precedencias y guardas, `app/`).

Invariantes:

- (a) sin `--hook-input` nunca se lee stdin;
- (b) con `stop_hook_active: true` no se ejecuta ningún job, en ningún comando;
- (c) un evento que no se puede interpretar nunca se convierte en una ejecución normal;
- (d) lo que se teclea gana a lo que trae el evento.

Clases patógenas: (1) leer stdin sin la opción (bloquearía una ejecución en terminal);
(2) la guarda del Stop ausente en uno de los tres comandos; (3) un fichero que aún no existe
(PreToolUse de `Write`) convertido en el error «all input files are invalid»; (4) una ruta con
coma partida como CSV de `--files`; (5) el JSON `[]` aceptado como objeto vacío
(`json_decode(..., true)` no los distingue).

## A. Parser

| Factor | Clases | Valores |
|---|---|---|
| A1 — texto | vacío, blancos, JSON inválido, JSON válido no-objeto, objeto vacío, objeto | `''`, blancos, `{`, `{"stop_hook_active":`, `nope`, objeto + basura, `[]`, `[{…}]`, `"s"`, `42`, `null`, `true`, `{}`, `{…}` |
| A2 — `stop_hook_active` | ausente, `true`, `false`, casi-verdadero, mal situado | —, `true`, `false`, `"true"`, `1`, `null`, dentro de `tool_input`, `stopHookActive` |
| A3 — `hook_event_name` | ausente, los tres conocidos, otro, casi-acierto, tipo erróneo | —, `Stop`, `PreToolUse`, `PostToolUse`, `SubagentStop`, `pretooluse`, `pre-tool-use`, `PreToolUse␠`, `''`, `123`, lista, `hookEventName` |
| A4 — `tool_input.file_path` | sin `tool_input`, `tool_input` no-objeto, sin `file_path`, mal situado, cadena, vacía, tipo erróneo, con NUL, con coma/espacio/no-ASCII | —, cadena, lista, `null`, `{command}`, `file_path` arriba, absoluta, relativa, `''`, `123`, lista, `null`, `a,b ñ.php`, con espacios alrededor, `\/`, Windows, `\u0000` |

Reglas: A1 vacío/blancos → «stdin is empty»; resto de no-objetos → «not a JSON object».
A2 solo cuenta el booleano `true`. A3 solo los tres nombres exactos; cualquier otro → sin evento
(el comando usa `stop`). A4 se devuelve byte a byte, sin recortar; con NUL → ausente.

## B. Resolución (`H` = `--hook-input`)

| H | Formato | stdin | `--hook-event` | `stop_hook_active` | `file_path` | Flag de conjunto | Resultado |
|---|---|---|---|---|---|---|---|
| no | — | — | — | — | — | — | como sin la opción; stdin **no se lee** |
| sí | no hook | — | — | — | — | — | exit 1, `--hook-input only applies to --format=agent-hook.`; stdin no se lee |
| sí | hook | vacío / inválido / no-objeto | — | — | — | — | exit 1 con el mensaje del parser; ningún job |
| sí | hook | válido | inválida | cualquiera | — | — | exit 1 (también con `stop_hook_active`) |
| sí | hook | válido | — | `true` | cualquiera | cualquiera | vacío, exit 0, ningún job |
| sí | hook | válido | — | no | es un fichero | ninguno | conjunto de entrada = ese fichero, por su **ruta canónica** (`realpath`: symlinks y `..` resueltos) |
| sí | hook | válido | — | no | no existe / es un directorio | ninguno | vacío, exit 0, ningún job |
| sí | hook | válido | — | no | cualquiera | `--files` / `--files-from` / `--fast*` | manda el flag; el fichero se ignora, exista o no |
| sí | hook | válido | — | no | ausente | cualquiera | se ejecuta según los flags |
| sí | hook | válido | ausente / vacía | no | — | — | evento de `hook_event_name` (o `stop`) |
| sí | hook | válido | dada | no | — | — | gana `--hook-event` |

`--files=` vacío no define conjunto: el fichero del evento sigue aplicando.

Ruta canónica (bug encontrado en el pase de QA de la rc-4.1.0): el agente puede nombrar el fichero
a través de un symlink al proyecto o con `..`, mientras que `getcwd()` da la ruta física y el
matcher de `paths` compara cadenas. Sin `realpath()` el fichero quedaba «fuera de paths» y el hook
callaba en cada edición. Clases: ruta directa, por symlink, con `..` hacia dentro de `paths`, con
`..` desde fuera hacia dentro, symlink + `..`, y `..` que sale de `paths` (sigue fuera).

## Cobertura

| Fila | Test |
|---|---|
| Tabla A completa | `AgentHookInputTest` |
| Tabla B, con lector espía (lecturas de stdin) y ficheros reales | `ResolvesHookInputTest` |
| Evento de stdin frente a `--hook-event` | `ResolvesHookEventFlagTest` (`hookInputCases`) |
| Los tres comandos de extremo a extremo; el log de argumentos del job dice qué recibió y si corrió | `HookInputOptionTest` |
| Fichero fuera de `paths`, directorio hermano con el mismo prefijo, fichero inexistente | `HookInputOptionTest::a_file_no_job_checks_ends_the_run_in_silence` |
| Junto al job que recibe el fichero, uno que no es `accelerable`: revisa sus `paths`, con el fichero editado dentro o fuera de ellos (3 comandos × 2) | `HookInputOptionTest::a_job_that_is_not_accelerable_checks_its_paths_whatever_was_edited` |
| Coma en el nombre | `HookInputOptionTest::a_comma_in_the_file_name_is_not_a_separator`, `ResolvesHookInputTest::the_file_of_the_event_becomes_the_input_set` |
| Ruta por symlink o con `..` | `HookInputOptionTest::a_file_named_through_a_symlink_or_dot_dot_is_still_the_file_it_is`, `…a_dot_dot_route_that_leaves_the_paths_is_outside_them`, `ResolvesHookInputTest::the_file_enters_the_input_set_under_its_canonical_path`, `OutputFormatsReleaseTest::hook_input_checks_a_file_named_by_a_roundabout_path` |
| Tubería real contra el binario | `OutputFormatsReleaseTest::hook_input_reads_the_agent_event_from_a_real_pipe` |

Mutaciones comprobadas a mano al implementar (cada una pone ≥ 1 test en rojo): leer stdin
siempre; ignorar `silent` en `flow`, en `flows` y en `job`; partir el fichero por comas; no
comprobar que existe; dejar que el evento gane a los flags; no usar el fichero del evento en
`flow`, en `flows` y en `job`; quitar la guarda del Stop; `stop_hook_active` con `==`; aceptar un
formato no-hook; ignorar el evento de stdin.

Límite conocido, ajeno a esta opción: los jobs unen sus rutas con espacios sin escapar, así que
un fichero con espacios en el nombre se parte al llegar al shell — igual que con `--files`.

---

# Motivo de un job que no falla por lo que imprime

Componente: `ClaudeCodeResultFormatter::section()` / `failureCauses()`.

Invariante: **la sección de un job fallido nunca es solo su cabecera**. El agente al que se
bloquea recibe siempre algo sobre lo que actuar.

Clase patógena: el job cuya herramienta pasa (exit 0, quizá sin salida) y al que lo que falla es
su propio umbral. `success` es `false`, la salida está vacía, y la sección era `## job\n`.

| Factor | Clases de equivalencia |
|---|---|
| F1 — salida | con texto, vacía, solo blancos |
| F2 — umbral de tiempo del job | ninguno, avisado (`warn-after`), fallado (`fail-after`) |
| F3 — umbral de memoria del job | ninguno, avisado, fallado |
| F4 — `killedReason` | ausente, presente |
| F5 — exit code | `null`, `0`, `≠ 0` |

| F1 | F2 / F3 fallado | F4 | Cuerpo de la sección |
|---|---|---|---|
| con texto | no | no | la salida (sin cambios) |
| vacía / blancos | no | no | `No output (exit code N)`; `No output` si el exit code es `null` |
| vacía | tiempo | no | `Job time threshold exceeded: took Xs, fail-after Ns` |
| vacía | memoria | no | `Job memory threshold exceeded: peak P MB, fail-above M MB` |
| vacía | ambos | no | las dos líneas, tiempo primero |
| con texto | tiempo | no | la salida y, debajo, la línea del umbral (también si la herramienta falló por sí misma) |
| cualquiera | — | sí | lo anterior y `Job killed: <motivo>` |
| vacía | solo avisado | no | `No output (exit code N)`: un aviso no es un motivo |

Cobertura: `ClaudeCodeResultFormatterTest::it_explains_a_failed_job_whatever_made_it_fail`
(13 filas) y `OutputFormatsReleaseTest::agent_hook_explains_a_job_that_did_not_fail_by_what_it_printed`.

# El payload en stdout es dato, no mensaje de consola

Componentes: `FlowResultRenderer::writePayload()` y el trait `WritesPayload` de `conf:check`,
`status` y `system:info`.

Invariante: **lo que llega a stdout son los bytes que construyó el formateador**, con cualquier
verbosidad distinta de `--silent`.

| Factor | Clases de equivalencia | Efecto pre-fix |
|---|---|---|
| Texto dentro del payload | plano, etiqueta de estilo (`<info>`, `<fg=red>`, `</>`), etiqueta que no es de estilo (`<b>`), corchete escapado (`\<`, `\>`) | las de estilo desaparecían; `\<` perdía la barra → escape ilegal en JSON |
| Verbosidad | normal, `-q`, `-v`…`-vvv` | con `-q` no se escribía nada |
| Formato | `agent-hook`, `claude-code`, `json`, `junit`, `sarif`, `codeclimate`, y el JSON de los tres comandos de diagnóstico | todos por el mismo `writeln()` |

Cobertura: `FlowResultRendererTest::the_payload_reaches_stdout_exactly_as_the_formatter_built_it`,
`…the_payload_is_written_on_a_quiet_stream` (los seis formatos), `CheckConfigurationFileJsonTest`
y `StatusCommandJsonTest` (comando y mensaje de error con marcado, `-q`),
`OutputFormatsReleaseTest::stdout_is_the_payload_whatever_the_job_prints_and_the_verbosity`
(incluye `-vv`/`-vvv`, que solo el binario puede probar: el informe lo imprimía Box) y
`ConfCheckJsonReleaseTest::payload_survives_a_command_that_reads_like_console_markup`.

---

# `--agent` — el protocolo de cada agente (4.2)

Componentes: `ResolvesHookEventFlag::resolveAgentFlag()` (validación, `app/`),
`AgentHookInput::fromJson($json, $agent)` (lectura de stdin) y `AgentHookPayload::shape()` (forma
de la respuesta). Fuente: la documentación de cada agente consultada el 17-12-2026; **ninguna fila
salvo `claude` está probada con el agente real**.

Invariantes:

- (a) sin `--agent`, o con `--agent=claude`, entrada y salida son byte a byte las de 4.1;
- (b) la respuesta tiene siempre la forma que documenta el agente para el evento, también
  con una salida que no es UTF-8;
- (c) un agente desconocido, o `--agent` sin el formato de hook, es un error de invocación (exit 1,
  sin ejecutar jobs), nunca una respuesta que el agente ignora.

Clases patógenas: (1) leer las claves de un agente con las de otro (`file_path` en la raíz, que la
4.1 rechaza a propósito para Claude); (2) `decision: "block"` tras la herramienta en Codex y Gemini,
que **sustituye** el resultado real (el agente creería que la edición falló); (3) un parche de Codex
con varios ficheros reducido a uno; (4) el anti-bucle de Cursor (`loop_count`) leído como el de
Claude; (5) `toolArgs` de Copilot como cadena JSON.

## A. Salida (agente × evento)

| Agente | `stop` | `pre-tool-use` | `post-tool-use` |
|---|---|---|---|
| claude | `{"decision":"block","reason":R}` | `{"hookSpecificOutput":{"hookEventName":"PreToolUse","permissionDecision":"deny","permissionDecisionReason":R}}` | `{"decision":"block","reason":R}` |
| copilot | `{"decision":"block","reason":R}` | `{"permissionDecision":"deny","permissionDecisionReason":R}` | `{"additionalContext":R}` |
| codex | `{"decision":"block","reason":R}` | como claude | `{"hookSpecificOutput":{"hookEventName":"PostToolUse","additionalContext":R}}` |
| gemini | `{"decision":"deny","reason":R}` | `{"decision":"deny","reason":R}` | `{"hookSpecificOutput":{"additionalContext":R}}` |
| cursor | `{"followup_message":R}` | `{"permission":"deny","user_message":U,"agent_message":R}` | `{"additional_context":R}` |

Las 15 celdas × {KO, budget, no es UTF-8, pass}: `AgentHookPayloadTest` y
`ClaudeCodeResultFormatterTest`. Pass → vacío en todas. Las 12 que no son de `claude`, en KO y por los
tres comandos: `AgentOptionTest::each_agent_gets_the_answer_its_protocol_reads`.

## B. Entrada (agente × campo)

| Agente | Anti-bucle | Evento (`hook_event_name`) | Fichero(s) |
|---|---|---|---|
| claude | `stop_hook_active === true` | `Stop`, `PreToolUse`, `PostToolUse` | `tool_input.file_path` |
| copilot | `stop_hook_active === true` | como claude (hooks en PascalCase; en camelCase no llega) | `tool_input.file_path` · `tool_input.path` · `toolArgs` (objeto o cadena JSON) `.path` / `.file_path` |
| codex | `stop_hook_active === true` | como claude | rutas de `*** Add File:` / `*** Update File:` / `*** Move to:` en `tool_input.command`; varias |
| gemini | `stop_hook_active === true` | `AfterAgent`, `BeforeTool`, `AfterTool` | `tool_input.file_path` |
| cursor | `loop_count` entero > 0 | `stop`, `preToolUse`, `postToolUse` | `file_path` en la raíz (`afterFileEdit`) · `tool_input.file_path` |

Valores frontera por agente: anti-bucle `true`/`false`/`"true"`/`1`; `loop_count` `0`/`1`/`"1"`/
ausente; nombres de otro agente (p. ej. `AfterAgent` con `--agent=claude` → sin evento); `toolArgs`
cadena válida, cadena inválida, objeto; parche con 1 y 2 ficheros, `Delete File` (no se cuenta),
`Move to`, comando de shell que no es parche; `file_path` en la raíz con `--agent=claude` → ausente.
Cobertura: `AgentHookInputTest` (las filas de 4.1 intactas para claude + `agentCases`).

## C. Resolución de `--agent`

| `--agent` | Formato | Resultado |
|---|---|---|
| ausente / vacío | cualquiera | `claude` (sin cambios) |
| uno de los cinco | hook | ese protocolo |
| uno de los cinco | no hook | exit 1, `--agent only applies to --format=agent-hook.` |
| casi-acierto (`Claude`, `copilot-cli`, `grok`) | cualquiera | exit 1, `--agent expects one of: claude, copilot, codex, gemini, cursor; got 'X'.` |

Cobertura: `ResolvesHookEventFlagTest` (`agentCases`), `AgentOptionTest` (los tres comandos de
extremo a extremo, fichero marcador para «no corre ningún job»).
