# Factores — Code Climate y SARIF para phpcpd, php-cs-fixer, pint y rector

Componentes: `PhpcpdOutputParser`, `PhpCsFixerOutputParser` (php-cs-fixer y pint comparten clase
solo si comparten formato: no es el caso, ver pint), `PintOutputParser`, `RectorOutputParser`,
`CodeIssue::getFingerprint()` y `applyStructuredOutputFormat()` de los tres fixers.

Fixtures reales en `tests/fixtures/tool-outputs/{phpcpd,php-cs-fixer,pint,rector}/` (rutas del
proyecto sustituidas por `__CWD__`).

## Factores

| Factor | Clases | Frontera |
|---|---|---|
| A. Herramienta | phpcpd · php-cs-fixer · pint · rector · las 5 actuales | — |
| B. Modo | comprobar (`dry-run` / `test`) · aplicar | aplicar (no se pide formato → texto → sin incidencias) |
| C. Salida | limpia · con incidencias · con errores (rector `errors[]`) · ilegible · vacía | limpia `[]` / `"passed"` |
| D. Formato de alfil | text · json · codeclimate · sarif | text/json no cambian el comando |
| E. phpcpd: forma del clon | 2 ficheros · 3+ ficheros · dos posiciones en el mismo fichero · misma posición en dos clones | misma posición en dos clones (huella) |
| F. Ruta | absoluta bajo cwd · relativa (rector) · fuera de cwd | fuera de cwd: se deja tal cual |

## Decisiones

| # | A | B | C / E | D | Esperado |
|---|---|---|---|---|---|
| 1 | phpcpd | — | 3 ficheros + 2 posiciones en D.php | codeclimate | 5 incidencias, una por posición, cada una cita las otras 4; ruta relativa; `begin` = inicio |
| 2 | phpcpd | — | repo (76 clones, posiciones repetidas entre clones) | codeclimate | una incidencia por posición y ninguna huella repetida (AC-003) |
| 3 | phpcpd | — | "No clones found" / ilegible / vacía | — | `[]` |
| 4 | php-cs-fixer | comprobar | gitlab con `--diff` | — | una incidencia por regla y bloque, línea = `begin` ≥ 1, regla sin prefijo `PHP-CS-Fixer.` |
| 5 | php-cs-fixer | comprobar | `begin: 0` (sin `--diff`) | — | línea 1 |
| 6 | php-cs-fixer | comprobar | `[]` / ilegible | — | `[]` |
| 7 | pint | comprobar | `files[].appliedFixers`, que solo sale con `-v` | — | una incidencia por fichero y regla, línea 1 (pint no da líneas) |
| 7b | pint | comprobar | lo lanza un agente de IA: `files[].fixers`, con cualquier opción | — | las mismas que en 7 |
| 7c | pint | comprobar | hasta la 1.27, `name` es la ruta entera | — | las mismas que en 7, con la ruta relativa |
| 8 | pint | comprobar | `"result":"passed"` / ilegible / ficheros sin reglas | — | `[]` |
| 9 | rector | comprobar | `file_diffs[].changes[]` + `errors[]` | — | una por cambio (regla = nombre corto) y una `error` por cada error |
| 10 | rector | comprobar | sin cambios / ilegible | — | `[]` |
| 11 | php-cs-fixer, pint, rector | aplicar | — | codeclimate | `applyStructuredOutputFormat()` = false y el comando no cambia (AC-005) |
| 12 | php-cs-fixer, pint, rector | comprobar | — | codeclimate | el comando añade el formato (`--format=gitlab --diff`, `--format=json -v`, `--output-format=json`) |
| 12b | php-cs-fixer, pint, rector | comprobar, con un `format` u `output-format` ya puesto en el job | — | codeclimate | el de la fila 12 ocupa el sitio del que había, que es para la consola, y sale una sola vez |
| 13 | las 5 actuales | — | — | — | huella igual que antes (`md5(file:line:rule)`, sin detalle) (AC-008) |
| 14 | php-cs-fixer | — | argumento `diff` | text | `--diff` (antes `--show-diff`, que 3.95 rechaza) |

## phpcpd-next (FEAT-47)

`type: phpcpd` cubre también phpcpd-next (`phpcpd-next/phpcpd` 2.x), que instala el mismo
binario. Fixtures reales capturadas con phpcpd-next 2.0.1 en `tests/fixtures/tool-outputs/phpcpd-next/`.
Formato de la cabeza de un clon:

```
  - src/A.php:3-19 (17 lines) [reordered] [demoted: acknowledged] +1.39
    src/B.php:3-19
    · in compute
    → Consider extracting the shared lines into a reusable method, class, or trait.
```

La salida real pone las etiquetas **antes** de la puntuación; el README de phpcpd-next las pone
después. Se aceptan los dos órdenes.

### Factores

| Factor | Clases | Clase adversaria |
|---|---|---|
| F. Herramienta | sebastian 6.x (rutas absolutas, sin cola) · phpcpd-next 2.x (rutas relativas) | — |
| G. Cola de la cabeza | nada · puntuación `+N.NN` · puntuación negativa · una etiqueta · varias · etiqueta + puntuación · puntuación + etiqueta (README) | etiqueta con paréntesis dentro: `[literals differ (2)]` |
| H. Rebaja | ninguna · `[demoted: acknowledged]` · `[demoted: table]` (otro motivo) | rebaja en un clon de 3+ posiciones: todas las posiciones son `info` |
| I. Líneas dentro del bloque | solo posiciones · `· in X` · `→ Consider…` · `· confidence …` · código de `--verbose` | código que sigue a la última posición |
| J. Ruta | simple · con espacios · con paréntesis | `src/with space/E (copy).php` |
| K. Bloques fuera de los clones | `Triage:` · `Scan root:` / `Scan roots:` + rutas absolutas · huérfanos (`src/A.php:3`, sin rango) · resumen `N asserted, M demoted` | huérfano con ruta y línea, sin `-M` |

### Decisiones

| # | F | G / H | I / J / K | Esperado |
|---|---|---|---|---|
| 15 | sebastian | — | fixtures C y D | `CodeIssue` idénticos campo a campo a los de 4.2 sin el cambio (equivalencia, AC-002) |
| 16 | next | puntuación | 4 clones (2, 2, 4 y 2 posiciones), ruta con espacios y paréntesis | 10 incidencias `warning`; la ruta con espacios entera |
| 17 | next | rebaja parcial | `--verbose` con código | las posiciones de los clones rebajados `info` y con `Demoted: acknowledged.`; las otras `warning`; el código no da incidencias |
| 18 | next | todo rebajado | — | 10 incidencias `info` |
| 19 | next | varias etiquetas, puntuación negativa, `[literals differ (2)]` | — | 11 incidencias; 9 `info` (4 clones rebajados) y 2 `warning` (I/J) |
| 20 | next | — | triage + huérfanos | solo las 2 posiciones del clon de `config`; los huérfanos no dan incidencias |
| 21 | next | — | `No code clones found.` + huérfanos | `[]` |
| 22 | next | orden del README (puntuación, después etiqueta) | sintética | `info`, igual que en el orden real |
| 23 | next | `[demoted: table]` | sintética | `info` con `Demoted: table.` |
| 24 | next | etiqueta sin puntuación / puntuación sin etiqueta | sintética | se reconoce la cabeza (2 incidencias) |
| 25 | next | cola que no es etiqueta ni puntuación (`(8 lines) foo`) | sintética | no es una posición: como en 4.1 |

## Entradas a medias y fronteras de línea

Lo que ninguna fila de arriba ejercía: una entrada que no se puede situar seguida de otra válida
(el `continue` de cada bucle) y los valores de línea en la frontera.

| # | Herramienta | Entrada | Esperado |
|---|---|---|---|
| 26 | php-cs-fixer | una entrada sin `location`; rangos `1-1` y `7-7`; una sin `lines` | la primera no da incidencia ni corta las siguientes; `1-1` y `7-7` conservan el fin; sin `lines`, línea 1 y sin fin |
| 27 | pint | un fichero sin reglas y, después, uno con una | sale la del segundo |
| 28 | rector | diffs sin `file`, sin `changes` y con `changes` que no es una lista; después, uno con cambios sin línea, en la línea 1 y en la 0 | solo los dos cambios con línea, los dos en la línea 1 |
| 29 | rector | errores sin `message`, sin `line`, con línea 0 y con línea 1 | el primero no da incidencia; los otros tres, en la línea 1 |
| 30 | phpcpd | dos clones seguidos sin línea en blanco, el primero con `[demoted: table ]`, y salida sin salto de línea final | 4 incidencias, dos por clon; el motivo sin el espacio: `Demoted: table.` |
