# Factors — InputFiles ↔ job.paths matcher

Componente: `ExecutionContext::fileIsInPaths(string $file, array $paths): bool`
(usado por `filterFilesForPaths()` y `filterFilesForMode()`).

## Invariante

`fileIsInPaths` devuelve `true` si y solo si `$file` apunta físicamente al
mismo recurso que algún `$path` (igualdad de fichero) o vive bajo el directorio
`$path`, **independientemente de si `$file` es CWD-relativo o absoluto** —
siempre que el path absoluto, si lo es, viva bajo el CWD del proceso. Los
paths absolutos fuera del CWD se consideran fuera de cualquier `$path` del
job (que siempre es relativo a la raíz del proyecto).

## Factores

| Factor | Clases de equivalencia | Valores AVL |
|---|---|---|
| Forma de `$file` | rel-CWD, abs-en-CWD, abs-fuera-CWD | `src/Foo.php`, `/cwd/src/Foo.php`, `/other/Foo.php` |
| Forma de `$path` (job) | rel-CWD (siempre — viene del config) | `src`, `src/Foo.php` |
| Tipo de `$path` | dir prefijo, fichero exacto | `src` (`is_dir`), `src/Foo.php` (`is_file`) |
| Match físico | dentro/igual, fuera | — |

## Decision table

| # | `$file` | `$path` | Tipo | Esperado | Estado pre-fix |
|---|---|---|---|---|---|
| 1 | rel `src/Foo.php`              | `src`         | dir prefijo    | `true`  | OK (control)             |
| 2 | abs-en-CWD `/cwd/src/Foo.php`  | `src`         | dir prefijo    | `true`  | **FAIL (V33-029)**       |
| 3 | rel `src/Foo.php`              | `src/Foo.php` | fichero exacto | `true`  | OK (control)             |
| 4 | abs-en-CWD `/cwd/src/Foo.php`  | `src/Foo.php` | fichero exacto | `true`  | **FAIL**                 |
| 5 | rel `tests/Bar.php`            | `src`         | dir prefijo    | `false` | OK (control)             |
| 6 | abs-en-CWD `/cwd/tests/Bar.php`| `src`         | dir prefijo    | `false` | OK (accidental: el normalize-fail acertó) |
| 7 | abs-fuera-CWD `/other/Foo.php` | `src`         | dir prefijo    | `false` | OK (no comparte prefijo) |

## Clase patógena

Filas 2 y 4: `$file` absoluto y dentro del CWD vs `$path` relativo. El matcher
real (`FileUtils::directoryContainsFile` y `FileUtils::isSameFile`) compara
strings literalmente sin normalizar, así que la igualdad falla.

## Fix

En `fileIsInPaths`, normalizar `$file` a CWD-relative cuando es absoluto y
comparte prefijo con el CWD, antes de delegar al matcher. La fila 7 sigue
devolviendo `false` porque la normalización no acorta paths fuera del CWD.

Output del filtro: se preserva el `$file` original (lo que el usuario pasó).
La normalización es solo para el cruce contra `paths`.

---

## Ampliación: forma de la ruta (rutas no canónicas)

La tabla de arriba asume que `$file` y el CWD están escritos «por el mismo camino». No siempre:
un fichero se puede nombrar con `..` en la ruta o a través de un symlink al proyecto — que es lo
que muestra el shell cuando `getcwd()` de PHP devuelve la ruta física. Comparado como cadena, ese
fichero quedaba fuera de `paths` y el job se saltaba con `no input files match its paths`.

Invariante ampliado: `fileIsInPaths` depende del fichero al que apunta `$file`, no del camino
por el que se le nombra.

Factor nuevo:

| Factor | Clases de equivalencia | Valores |
|---|---|---|
| Camino de `$file` | directo, con `..` hacia dentro de `$path`, con `..` desde fuera hacia dentro, con `.`, por symlink al proyecto, symlink + `..`, con `..` que sale de `$path`, proyecto hermano con el mismo prefijo, no existe en disco | `src/Foo.php`, `src/../src/Foo.php`, `tests/../src/Foo.php`, `./src/Foo.php`, `/link/src/Foo.php`, `/link/tests/../src/Foo.php`, `src/../tests/Bar.php`, `/proj-other/src/Foo.php`, `src/../src/Ghost.php` |
| Camino del CWD | físico, lógico (symlink) | `/proj`, `/link` |

| # | `$file` | CWD | Esperado | Estado pre-fix |
|---|---|---|---|---|
| 8 | abs con `..` hacia dentro | físico | `true` | **FAIL** |
| 9 | abs con `..` desde fuera hacia dentro | físico | `true` | **FAIL** |
| 10 | abs con `.` | físico | `true` | **FAIL** |
| 11 | abs por symlink | físico | `true` | **FAIL** |
| 12 | abs por symlink + `..` | físico | `true` | **FAIL** |
| 13 | abs físico | lógico | `true` | **FAIL** |
| 14 | abs por symlink | lógico | `true` | OK (accidental: mismo prefijo) |
| 15 | rel con `..` hacia dentro | físico | `true` | **FAIL** |
| 16 | rel con `.` | físico | `true` | **FAIL** |
| 17 | `..` que sale de `$path` (abs y rel) | físico | `false` | OK |
| 18 | por symlink, fuera de `$path` | físico | `false` | OK |
| 19 | proyecto hermano con el mismo prefijo (directo y por `..`) | físico | `false` | OK |
| 20 | `..` hacia un fichero que no existe | físico | `false` | OK |

Fix: `normaliseToCwdRelative()` resuelve con `realpath()` el fichero **y** el CWD antes de quitar
el prefijo (`canonicalPair()`). Se resuelven los dos o ninguno: comparar un nombre resuelto con
uno sin resolver es justo el desajuste que se evita. Un fichero que no está en disco no tiene
nombre canónico y se compara tal como se escribió, así que las filas 1-7 no cambian.

Se mantiene la regla de salida: al job le llega `$file` como lo escribió el usuario.

Cobertura: `ExecutionContextTest::fileIsInPaths_matches_a_file_whatever_route_names_it` (filas
8-20, sobre un directorio real), `FilesCanonicalPathTest` (los tres comandos, `--files` y
`--files-from`, con el `FileUtils` real) y
`FilesModeReleaseTest::phar_matches_a_file_named_by_a_roundabout_route`.

## Enlaces dentro de `$path`

Un symlink **dentro** de un `$path` (p. ej. `src/shared` → `../shared`) hacía que cualquier modo
que filtra ficheros reventara: `FileUtils::directoryContainsFile()` listaba el directorio y el
adaptador local de flysystem lanzaba al encontrar el enlace (`Links are not supported` en flysystem
1, `Unable to list contents` en flysystem 3). Los discos de `config/filesystems.php` llevan ahora
`'links' => 'skip'`.

| Enlace bajo `$path` | `$file` pedido | Esperado | Estado pre-fix |
|---|---|---|---|
| a un directorio | un fichero normal de `$path` | `true`, sin excepción | **excepción** |
| a un fichero | un fichero normal de `$path` | `true`, sin excepción | **excepción** |
| roto | un fichero normal de `$path` | `true`, sin excepción | **excepción** |
| a un directorio de fuera de `$path` | un fichero a través del enlace | `false`: el fichero es el de destino, que está fuera | **excepción** |

Cobertura: `FilesCanonicalPathTest::a_symlink_inside_the_paths_does_not_break_the_run` (los tres
comandos × los tres tipos de enlace), `…a_file_reached_through_a_link_inside_the_paths_is_where_the_link_points`
y `FilesModeReleaseTest::phar_runs_files_mode_with_a_symlink_inside_the_paths` (los dos tiers
embeben majors distintas de flysystem).


## Camino del `$path` del job

La ampliación de arriba resolvió el fichero y el CWD, y dejó sin resolver el tercer operando: el
`$path` del job. Un path que no estaba escrito «por el camino canónico» no casaba con ningún
fichero, y el job se saltaba con exit 0 en todos los modos que filtran ficheros mientras el modo
completo analizaba ese mismo directorio. Con un path que es un symlink a un directorio fue además
una regresión de la 4.1: en 4.0 `link/Foo.php` casaba con `link` como cadena, y al canonizar solo
el fichero dejó de hacerlo.

Invariante: `fileIsInPaths` depende del directorio (o fichero) al que apunta `$path`, no de cómo
esté escrito.

| Factor | Clases de equivalencia | Valores |
|---|---|---|
| Camino de `$path` | directo, con `./`, con `/` final, con `..`, absoluto, absoluto por symlink al proyecto, symlink a un directorio (relativo y absoluto), fichero, fichero absoluto, symlink a un fichero, raíz del proyecto (`.`, absoluta, por symlink), otro directorio (directo, absoluto, por symlink), otro fichero, proyecto hermano con el mismo prefijo, no existe | `src`, `./src`, `src/`, `tests/../src`, `/proj/src`, `/link/src`, `src-link`, `/proj/src-link`, `src/Foo.php`, `/proj/src/Foo.php`, `foo-link.php`, `.`, `/proj`, `/link`, `tests`, `/proj/tests`, `tests-link`, `tests/Bar.php`, `/proj-other/src`, `ghost` |
| Camino del CWD | físico, lógico (symlink) | `/proj`, `/link` |
| Camino de `$file` | relativo, absoluto, a través del symlink del path | `src/Foo.php`, `/proj/src/Foo.php`, `src-link/Foo.php` |

| # | `$path` | Esperado | Estado pre-fix (binario) |
|---|---|---|---|
| 21 | `./src`, `src/`, `tests/../src` | `true` | OK (lo normalizaba flysystem) |
| 22 | absoluto, absoluto por symlink al proyecto | `true` | **FAIL** (también en 4.0) |
| 23 | symlink a un directorio, fichero nombrado por el enlace | `true` | **FAIL — regresión 4.1** |
| 24 | symlink a un directorio, fichero por su nombre real o absoluto | `true` | **FAIL** (también en 4.0) |
| 25 | fichero absoluto, symlink a un fichero | `true` | **FAIL** |
| 26 | raíz del proyecto absoluta o por symlink | `true` | **FAIL** |
| 27 | otro directorio / otro fichero, en cualquiera de las grafías | `false` | OK |
| 28 | proyecto hermano con el mismo prefijo | `false` | OK |
| 29 | no existe | `false` | OK |

Fix: `fileIsInPaths()` pasa también `$path` por `normaliseToCwdRelative()`, que devuelve `.`
cuando el nombre canónico es el propio CWD. Al job le sigue llegando el fichero como se escribió,
y en modo completo el path como está en la configuración.

Cobertura: `ExecutionContextTest::fileIsInPaths_matches_a_job_path_whatever_route_names_it`
(22 filas sobre un directorio real; el colaborador solo responde «dentro» para el par canónico),
`FilesCanonicalPathTest::a_job_path_is_matched_whatever_route_names_it` y
`…a_roundabout_job_path_still_leaves_other_files_out` (con el `FileUtils` real) y
`FilesModeReleaseTest::phar_matches_a_job_path_named_by_a_roundabout_route`.

## Comparar nombres en vez de listar el directorio

`FileUtils::directoryContainsFile()` listaba el directorio entero, recursivo, por cada par (fichero,
path) y job: 400 ficheros sobre un directorio de 10 000 tardaban 58 s antes de arrancar el primer
job, sin aparecer en `totalTime`. Ahora compara el prefijo de los dos nombres canónicos y solo
pregunta al disco si el fichero existe.

Invariante: el conjunto admitido es el mismo que daba el listado, con un coste que no depende de lo
que haya en el directorio.

| Factor | Clases de equivalencia | Valores |
|---|---|---|
| Relación de nombres | hijo directo, nieto, hermano con el mismo prefijo, el prefijo más abajo en la ruta, padre del path | `src/Foo.php`, `src/Sub/Deep/Foo.php`, `src2/Foo.php`, `tests/src/Foo.php`, `src/Foo.php` contra `src/Sub` |
| Forma de `$path` | directa, con `/` final, con `./`, raíz (`.` y `./`), no existe | `src`, `src/`, `./src`, `.`, `./`, `ghost` |
| Qué hay en `$file` | fichero, fichero oculto, directorio (git nombra así un submódulo), nada (borrado) | `src/Foo.php`, `src/.hidden.php`, `src/Sub`, `src/Deleted.php` |
| Dónde está `$file` | dentro del proyecto, fuera (absoluto, con `..`, por un enlace bajo `$path`) | `/outside/Other.php`, `../../outside/Other.php`, `src/link/Other.php` |

| # | Caso | Esperado | Estado pre-fix |
|---|---|---|---|
| 30 | hijo directo, nieto, path anidado | `true` | OK, lento |
| 31 | `$path` con `/` final o `./`; `$file` con `./` | `true` | OK, lento (`./` en `$file`: no casaba llamando al método directamente) |
| 32 | fichero oculto | `true` | OK |
| 33 | hermano con el mismo prefijo, prefijo más abajo, padre | `false` | OK |
| 34 | borrado, bajo un path o bajo la raíz | `false` | OK |
| 35 | directorio (submódulo en el diff) | `false` | OK: el listado solo tenía ficheros |
| 36 | raíz (`.`, `./`) y cualquier fichero del proyecto | `true` | OK |
| 37 | fuera del proyecto, absoluto | `false` | OK |
| 38 | fuera del proyecto, con `..` | `false` | **excepción sin capturar** |
| 39 | fuera del proyecto, por un enlace bajo `$path` | `false` | OK (el listado se salta los enlaces) |
| 40 | `$path` que está fuera del proyecto (enlace o `../lib`) y contiene el fichero | `true` | solo si el fichero se nombraba por el mismo enlace; con `..`, **excepción** |

Clases patógenas: 33 (sin la barra final del prefijo, `src` admite `src2/`), 35 (con
`file_exists()` en vez de `is_file()`, un submódulo llega a la herramienta como si fuera un
fichero), 36 (la raíz llega como `.`, no como `./`) y 39. Esta última se resuelve en
`normaliseToCwdRelative()`: un fichero de fuera se compara también por su nombre canónico
(absoluto), no por el que se escribió, así que el enlace no lo mete en `$path`. Es la misma regla
que ya valía para un enlace hacia otra parte del proyecto.

Cobertura: `FileUtilsTest::directoryContainsFile_*` (tabla y equivalencia contra el listado, que se
conserva en el test como referencia), `FilesCanonicalPathTest::a_file_outside_the_project_is_in_no_job_path`
(filas 37-39) y `FilesModeReleaseTest::phar_matches_many_files_without_listing_the_directory_for_each`
y `…phar_skips_the_job_for_a_file_outside_the_project`.

## Los flags que eligen los ficheros, de dos en dos

`--fast-dirty`, `--fast`, `--fast-branch`, `--files` y `--files-from`. Cada uno dice qué ficheros se miran, así que
las diez parejas son un error: exit 1, no corre nada y el mensaje las nombra en ese orden, se escriban como se
escriban.

`FastDirtyTest::flagsThatExcludeEachOther`, con `flow`, `job` y `flows` (`FlowsCommandTest`).

## Qué se dice de la lista

| La lista trae | En stderr | Cabecera |
|---|---|---|
| un fichero | nada | `1 input file` |
| un directorio con dos | nada | `2 input files` |
| uno que existe y dos que no | un aviso por cada uno que no | `1 input file, 2 invalid skipped` |
| una línea del manifiesto que no existe | un aviso | como con `--files` |
| un manifiesto con BOM | que se ha quitado | como con `--files` |

En stdout no sale ningún aviso, que con `--format=json` lo rompería. `FilesFlagTest`.

## El bloque `inputFiles` del JSON

| Factor | Clases |
|---|---|
| Quién nombra los ficheros | nadie (`full`) · git (`fast`, `fast-branch`, `fast-dirty`) · quien lanza (`--files`, `--files-from`) |
| De los que se dan | existe · no existe · lo quita `--exclude-pattern` · está fuera de los `paths` del job |

| Quién | Bloque |
|---|---|
| nadie, o git | no hay, ni en la raíz ni en los jobs |
| quien lanza | `invalid` y `excluded` por separado; `totalAfterExclude` es lo que queda, y cada job que recibe ficheros dice cuáles son suyos, también cuando no es ninguno |

Clase patógena: los que no existen junto a los excluidos. Con unos u otros solos, los totales coinciden.
`JsonInputFilesContractTest`. `totalValid` y el `source` de `--files` van sin test: la documentación y el JSON no
dicen lo mismo.

## Nombres de fichero con metacaracteres de shell

Los ficheros a los que una ejecución reduce un job los nombra otro: git (`--fast*`), quien escribe
la lista (`--files`, `--files-from`) o un agente (`--hook-input`). Entraban en la línea de comandos
del job tal cual: `q$(touch x).php` ejecutaba `touch x`, `Foo (copy).php` era un error de sintaxis
de `sh` y un nombre con espacio eran dos argumentos.

Invariante: la herramienta recibe cada fichero de la ejecución como **un** argumento, byte a byte,
y la shell no ejecuta nada más.

Componentes: `ShellArgument::quote()`, `JobAbstract::pathsForCommand()` (y los `buildCommand()` de
`CustomJob` y `PhpmdJob`), `JobConfiguration::withInputFiles()`, `FlowPreparer`.

| Factor | Clases de equivalencia | Valores |
|---|---|---|
| F1 — carácter | solo caracteres planos, vacío, blanco (espacio, tab, salto), sustitución (`$(…)`, `` ` ``), variable, separadores (`;` `&` `\|`), redirección, paréntesis/llaves/corchetes, glob, `~` y `#` iniciales, `!`, comilla doble, barra invertida, comilla simple, no ASCII, todo junto | ver `ShellArgumentTest::hostileNames` |
| F2 — posición de la comilla simple | inicio, medio, final, solo comillas | `'a`, `it's`, `a'`, `'''` |
| F3 — origen de los paths | configuración (`paths`), ejecución | `JobConfiguration`, `->withInputFiles()` |
| F4 — forma del comando | genérica (paths al final, separados por espacio), custom (tras el script), phpmd (un posicional separado por comas) | `PhpcsJob`, `CustomJob`, `PhpmdJob` |
| F5 — vía de entrada | `--files`, `--files-from`, `--hook-input`, `--fast` | los cuatro |

| F1 | F3 | En el comando |
|---|---|---|
| plano | cualquiera | tal cual (el comando generado no cambia) |
| cualquier otro | ejecución | entre comillas simples; una comilla simple como `'\''` |
| cualquier otro | configuración | tal cual: es texto del usuario para la shell (glob, variable, sus propias comillas) |

Clase patógena: la comilla simple, que cierra el entrecomillado (`'; touch x; '`), y el nombre que
combina comilla y sustitución. No se usa `escapeshellarg()`: con un locale que no es UTF-8 elimina
los bytes de un nombre multibyte.

Fuera de alcance: un nombre relativo que empieza por `-` sigue llegando a la herramienta como una
opción (no es la shell quien lo interpreta). Solo se da con ficheros en la raíz del proyecto y un
job cuyo `paths` la incluye; con `--hook-input` la ruta es siempre absoluta.

Cobertura: `ShellArgumentTest` (formas exactas y viaje de ida y vuelta por `sh` real: un argumento,
los mismos bytes, sin testigo), `InputFilesInCommandTest` (F3 × F4),
`InputFileNamesTest` (F1 × F5 de extremo a extremo, con testigo) y
`FilesModeReleaseTest::phar_hands_a_hostile_file_name_to_the_tool_as_one_argument`.
