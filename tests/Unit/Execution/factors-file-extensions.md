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

## Ficheros sin extensión con PHPCS 4

PHPCS 4 analiza un fichero que recibe por nombre cuando su nombre no tiene punto o
empieza por uno (`Filter::shouldProcessFile()`): un script de shell da «No PHP code was
found» y exit 2. PHPCS 3 lo ignoraba. phpmd 2.15 los ignora (medido: exit 0 con una
violación dentro). Clase nueva del factor A: 4 sin lista pero con `READS_FILES_WITHOUT_EXTENSION`
(phpcs, phpcbf). Clase nueva del factor B: g dotfile (`.gitignore`, `.hidden.php`).

| # | A | B | C | Esperado |
|---|---|---|---|---|
| 13 | 4 | a+d+e+g + `.inc`/`.js` | i | se descartan e y g; el resto llega (phpcs elige por su lista) |
| 13 | 4 | e con un punto en el directorio | i | se descarta: cuenta el nombre, no la ruta |
| 14 | 3 (phpmd) | e+g | i | se conservan |
| 15 | 4 | a+e | ii | solo el `.php` (el caso reportado) |
| 16 | 4 | e | i | skip: "no staged files match its paths" |

Factor E, el locale del proceso: UTF-8 · sin UTF-8 (`LC_ALL=C`, lo normal en un contenedor
de CI). Solo cuenta en PHP 7.4, donde `basename()` se salta los bytes que no entiende al
principio del nombre: `日本.php` quedaba en `.php`, la clase g.

| # | A | B | E | Esperado |
|---|---|---|---|---|
| 17 | 4 | a, e y g con un nombre que empieza fuera de ASCII | sin UTF-8 | solo el `.php` que no es dotfile |
