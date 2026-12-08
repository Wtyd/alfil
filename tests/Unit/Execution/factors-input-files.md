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
que filtra ficheros reventara: `FileUtils::directoryContainsFile()` lista el directorio y el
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

