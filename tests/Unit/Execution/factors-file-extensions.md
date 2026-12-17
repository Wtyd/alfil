# Factores — ficheros que un job no lee en los modos rápidos

Componente: `FlowPreparer::keepReadableFiles()` dentro de `filterJobForMode()`.
Test: `FlowPreparerFileExtensionsTest`.

## Factores

| Factor | Clases de equivalencia | Frontera |
|---|---|---|
| A. Tipo del job | 1 lista `php` (phpstan, psalm, rector, php-cs-fixer, pint) · 2 lista propia (parallel-lint) · 3 sin lista (phpcs, phpmd, custom con `accelerable`) | — |
| B. Extensión del fichero | a `.php` · b `.PHP` (mayúsculas) · c `.phtml` · d no-PHP (`.md`, `.json`) · e sin extensión (`bin/console`) · f extensión que contiene `php` (`.php.dist`) | b, e, f |
| C. Origen de la lista | i fast (staged) · ii fast-branch · iii fallback de fast-branch a fast · iv `--files` | iii (rama aparte del código) |
| D. Qué queda tras filtrar | parte · nada (→ skip con el motivo de siempre) · diff fallido (`null`, no es "nada") | nada, `null` |

## Decisión

| # | A | B | C | Esperado |
|---|---|---|---|---|
| 1 | 1 | a+d | i | solo el `.php` llega al comando |
| 2 | 1 | b | i | `.PHP` se conserva |
| 3 | 1 | c, e, f | i | se descartan |
| 4 | 2 | a+c+d | i | `.php` y `.phtml` se conservan, `.md` no |
| 5 | 3 | a+d | i | todos se conservan (phpcs, phpmd y custom) |
| 6 | 1 | d | i | skip: "no staged files match its paths" |
| 7 | 1 | a+d | ii | solo el `.php` |
| 8 | 1 | d | iii | skip con el motivo del fallback |
| 9 | 1 | a+d | iii | solo el `.php` |
| 10 | 1 | d | iv | skip: "no input files match its paths" |
| 11 | 1 | — | ii con diff `null` y fallback `full` | paths originales (el filtro no convierte `null` en vacío) |
| 12 | 1 | d | modo full | paths originales: el filtro no actúa fuera de los modos rápidos |
