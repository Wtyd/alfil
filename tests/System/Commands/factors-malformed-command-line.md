# Tabla de factores — línea de comandos que no enlaza (`flow`, `flows`, `job`)

Componente: `ValidatesUnknownOptionsBeforeDashDash::assertNoUnknownOptionsBeforeDashDash()` y su
`assertInputBindsBeforeDashDash()`.

Los tres comandos llevan `ignoreValidationErrors()` (`job` reenvía a la herramienta lo que va
detrás de `--`). Symfony sigue parseando la línea, se detiene en el primer token que no puede
enlazar y, con los errores ignorados, vuelve como si nada: ni ese token ni los que le siguen llegan
a leerse.

Invariante: **una línea que no enlaza con la definición del comando se rechaza (exit 1) y no se
ejecuta ningún job**. Nunca se ejecuta con media línea de comandos.

Clase patógena: el token ofensor en primera posición (se pierde todo lo que va detrás, `--config`
incluido, y el comando busca la config por defecto) y en última posición (se ignora solo él: con
`--dry-run=1` el flow se ejecuta de verdad).

## Factores

| Factor | Clases de equivalencia | Valores |
|---|---|---|
| F1 — token | flag correcto, flag con `=valor`, flag con `=` vacío, flag seguido de un valor suelto, argumento de más, opción desconocida, opción con valor correcta, opción con valor sin valor, opción con valor en el token siguiente | `--dry-run`, `--dry-run=1`/`=true`/`=0`, `--dry-run=`, `--dry-run 1`, `extra`, `--foo`, `--config=x`, `--format`, `--config x` |
| F2 — posición | primero, en medio, último | delante de `--config`, entre opciones, al final |
| F3 — comando | un argumento (`flow`, `job`), variádico (`flows`) | los tres |
| F4 — lado de `--` (solo `job`) | antes, después | `job x --dry-run=1 -- y`, `job x -- --dry-run=1` |

## Decision table

| F1 | F4 | Resultado |
|---|---|---|
| flag correcto, opción con valor en cualquiera de sus tres formas | antes | se ejecuta |
| flag con `=valor` o `=` vacío | antes | exit 1, `The "--X" option does not accept a value.`; ningún job |
| argumento de más, o flag seguido de un valor suelto | antes (`flow`, `job`) | exit 1, `Too many arguments…`; ningún job |
| varios nombres | antes (`flows`) | se ejecuta (el argumento es variádico) |
| opción desconocida | antes | exit 1, `The "--X" option does not exist.` (todas las desconocidas, como antes) |
| cualquiera | después | no se toca: es para la herramienta |

Las tres posiciones de F2 dan el mismo resultado. Se informa del primer token que Symfony no puede
enlazar; el texto de «Too many arguments» cambia entre versiones de Symfony y los tests de sistema
y de release solo fijan su prefijo.

## Cobertura

| Fila | Test |
|---|---|
| F1 × F2 × F3, sin ejecutar jobs (fichero marcador) | `MalformedCommandLineTest::a_line_that_does_not_bind_is_refused_before_any_job_runs` (51 casos) |
| líneas correctas, incluido lo que va tras `--` | `MalformedCommandLineTest::a_line_that_binds_still_runs` |
| trait aislado: mensajes exactos, solo se informa del primero, F4 | `ValidatesUnknownOptionsBeforeDashDashTest` (`linesThatDoNotBind`, `linesThatBind`) |
| binario distribuido | `UnknownOptionReleaseTest::a_command_line_that_does_not_bind_is_refused_without_running` |

El flow y el job de `MalformedCommandLineTest` se llaman `guard` y `witness` a propósito: no existen
en la config real del proyecto. Sin el fix, perder `--config` hace que el comando lea `qa/alfil.php`,
y un flow `qa` lanzaría phpunit dentro de phpunit.

Fuera de esta tabla, visto al implementar: `--no-ansi` se rechaza como opción desconocida en los
tres comandos, porque el bucle de nombres usa `hasOption()` y Symfony la define como negación de
`--ansi`.
