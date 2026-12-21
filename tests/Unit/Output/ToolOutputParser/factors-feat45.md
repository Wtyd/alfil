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
| 7 | pint | comprobar | `files[].fixers` | — | una incidencia por fichero y regla, línea 1 (pint no da líneas) |
| 8 | pint | comprobar | `"result":"passed"` / ilegible | — | `[]` |
| 9 | rector | comprobar | `file_diffs[].changes[]` + `errors[]` | — | una por cambio (regla = nombre corto) y una `error` por cada error |
| 10 | rector | comprobar | sin cambios / ilegible | — | `[]` |
| 11 | php-cs-fixer, pint, rector | aplicar | — | codeclimate | `applyStructuredOutputFormat()` = false y el comando no cambia (AC-005) |
| 12 | php-cs-fixer, pint, rector | comprobar | — | codeclimate | el comando añade el formato (`--format=gitlab --diff`, `--format=json`, `--output-format=json`) |
| 13 | las 5 actuales | — | — | — | huella igual que antes (`md5(file:line:rule)`, sin detalle) (AC-008) |
| 14 | php-cs-fixer | — | argumento `diff` | text | `--diff` (antes `--show-diff`, que 3.95 rechaza) |
