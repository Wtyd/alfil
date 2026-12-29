# Tabla de factores — `job <name> -- ARGS`

Componente: `JobCommand::getCliExtraArguments()` (lee lo que sigue a `--` en el `argv` del proceso)
y los cuatro puntos que lo añaden al comando: `JobAbstract::buildCommand()`,
`CustomJob::buildCommand()` (con y sin `paths`), `ScriptJob::buildCommand()` y
`PhpmdJob::buildCommand()`.

Invariante: **la herramienta recibe exactamente los argumentos tecleados tras `--`, uno por
argumento y byte a byte, y la shell no ejecuta nada más**. Un argumento de caracteres planos deja
el comando generado como estaba.

Clase patógena: el argumento que ya pasó por la shell del usuario. Las comillas que lo protegían
se consumieron allí; unido con espacios y añadido tal cual, `sh` lo lee otra vez.
`-- --filter='A|B'` ejecutaba `… --filter=A|B`: una tubería hacia un comando llamado `B`.

## Factores

| Factor | Clases de equivalencia | Valores |
|---|---|---|
| F1 — contenido del argumento | plano, tubería, separadores (`;` `&`), sustitución (`$(…)`, `` ` ``), variable, glob, redirección, paréntesis, espacio, comilla simple, comilla doble, comilla + sustitución, barra invertida, vacío, todo junto | ver `JobPassthroughArgumentsTest::argumentLists` |
| F2 — número de argumentos | sin `--`, `--` sin nada detrás, uno, varios | `[]`, `['--']`, uno, tres |
| F3 — argumentos que parecen de Alfil | un segundo `--`, una opción conocida (`--config=…`, `--dry-run`) | pasan a la herramienta sin interpretarse |
| F4 — tipo de job | genérico (phpcs), custom sin `paths`, custom con `paths`, script, phpmd | los cinco; los demás tipos heredan el genérico |

## Decision table

| F1 | F2 | En el comando |
|---|---|---|
| plano | ≥ 1 | tal cual, separados por espacios (el comando no cambia respecto a 4.0) |
| cualquier otro | ≥ 1 | cada argumento entre comillas simples; una comilla simple como `'\''`; el vacío como `''` |
| — | sin `--` / `--` sin nada | no se añade nada, ni un espacio |

Posición por tipo de job (F4): genérico, antes de los `paths`; custom con `paths`, después; custom
sin `paths`, script y phpmd, al final.

## Cambio de comportamiento

Quien rodeaba el bug con un segundo par de comillas (`-- "--filter='A|B'"`) pasa ahora las
comillas simples literales a la herramienta. Y varios argumentos escritos dentro de una sola
cadena (`-- "--filter=Foo --stop-on-failure"`) son un único argumento. Anotado en el changelog.

## Cobertura

| Fila | Test |
|---|---|
| F1 × ejecución real, con testigo | `JobPassthroughArgumentsTest::the_tool_receives_each_argument_as_it_was_typed` (20 filas) |
| F1 plano, comando idéntico | `…::plain_arguments_leave_the_generated_command_unchanged` |
| F2 sin argumentos | `…::nothing_is_appended_when_there_are_no_arguments` |
| F3 | filas «a second separator» y «looks like an option of alfil» |
| F4 | `…::every_kind_of_job_gets_the_arguments_quoted` |
| Que ningún tipo del registro se los deje | `JobBuildCommandTest::every_type_of_job_passes_on_the_cli_extra_arguments` |
| El entrecomillado en sí | `ShellArgumentTest` (formas exactas y viaje por `sh` real) |
| Binario distribuido | `ExtraArgsReleaseTest::job_hands_each_extra_argument_to_the_tool_as_it_was_typed` |
