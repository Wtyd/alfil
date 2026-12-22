# Factores — lo que solo se puede comprobar en un Windows real

Estos tests llevan `@requires OS WIN`: corren en la fila `windows-latest` de CI y se saltan en
Linux y macOS. Cubren el código cuyo resultado depende del sistema operativo, no las ramas que un
doble puede forzar desde Linux (para eso están `CpuDetectorTest`, `PlatformTest` y
`PathHandlingTest`, que corren en todas partes).

**Regla:** toda rama `Platform::isWindows()` de `src/`, y toda llamada que el sistema operativo
resuelve de otra forma (shell, rutas, procesos, permisos), tiene aquí al menos una fila.

## Invariantes

- I1. Un argumento que entra en una línea de comando llega al proceso hijo como **un** argumento.
- I2. Una ruta nombra el mismo fichero con `\`, con `/` o con las dos mezcladas.
- I3. Lo que Alfil devuelve al usuario (informes, entrada de ficheros) usa `/`.
- I4. Un job que se mata no deja procesos vivos.
- I5. Lo que en Windows no existe (permisos, señales, muestreo de memoria) se declara como no
  disponible; no se finge ni revienta.

## A. Shell — `ShellOnWindowsTest`

| Componente | Factor | Clases | Esperado |
|---|---|---|---|
| `ShellArgument::quote` + `cmd.exe`, con `Process` y con `exec()` | carácter del nombre | llano · `\` · espacio · `&` · `(` `)` · `^` · `'` · `;` · `,` · no ASCII | I1: llega idéntico |
| | | `%` · `%NOMBRE%` · `!` | **clase patógena** (era un bug): `escapeshellarg` los cambiaba por un espacio |
| `Platform::stderrRedirect` | comando que escribe en stderr | con · sin redirección | con `2>NUL` no sale nada |
| `ConfigurationChecker::executableExists` | cómo se nombra | en PATH sin extensión (`php`) · con extensión (`php.exe`) · en otra caja (`PHP`) · inexistente · línea de comando (`php -v`) · fichero por su ruta, solo o con argumentos | T · T · T · F · T · T |
| redirección POSIX escrita a mano | `2>/dev/null` | — | `cmd.exe` rechaza el comando entero (por eso existe `stderrRedirect`) |

## B. Rutas — `PathsOnWindowsTest`

| Componente | Factor | Clases | Esperado |
|---|---|---|---|
| `RelativizesFilePath` | separadores de la ruta | `\` · `/` · mezclados | relativa, con `/` (I3) |
| | relación con el cwd | dentro · fuera · hermano con el mismo prefijo · ya relativa | relativa · absoluta · absoluta · relativa; siempre con `/` |
| | letra de unidad | misma caja · otra caja | relativa en las dos (**patógena**: NTFS no distingue cajas) |
| `InputFilesResolver` | cómo llega el fichero | absoluto `\` · absoluto `/` · relativo `\` · relativo `/` | válido, con `/` |
| `ExecutionContext::filterFilesForPaths` | ruta del fichero frente a `paths` del job | `\` · `/` · `..` · otra caja de unidad | casa |
| `ConfigurationParser` | `--config` | absoluto `\` · absoluto `/` · relativo `\` | el mismo fichero |
| `HookInstaller::scriptConfigPath` | config respecto a la raíz | dentro (con `\`) · fuera | relativa con `/` · absoluta |

Ya cubierto por tests que corren en los dos sistemas, con rutas reales en Windows: la ruta de caché
de `PhpunitJob` / `PsalmJob` / `PhpstanCacheResolver` (`tests/Unit/Jobs/`) y
`FileUtils::expandDirectory` (`FileUtilsTest`).

## C. Procesos — `ProcessesOnWindowsTest`

| Factor | Clases | Esperado |
|---|---|---|
| bucle de ejecución | secuencial · paralelo | lo mismo en los dos |
| resultado del job | exit 0 · exit ≠ 0 | éxito · KO con ese código |
| canal de la salida | stdout · stderr | los dos en `JobResult::getOutput()` |
| salida en vivo | handler que escucha `onJobOutput` | recibe los trozos (**patógena**: el log de CI no la mostraba) |
| entorno | variable puesta por Alfil | el hijo la lee |
| ruta del script | sin espacios · con espacios | se ejecuta |
| `timeout` | job con un nieto que escribe un fichero más tarde | el nieto muere (I4); sin `timeout`, el fichero aparece (control) |

## D. Git — `GitOnWindowsTest`

Contra un repositorio real en el directorio temporal.

| Componente | Factor | Clases | Esperado |
|---|---|---|---|
| `FileUtils::getModifiedFiles` / `getWorktreeDiffFiles` | nombre del fichero | llano · con espacio · en subdirectorio | listado con `/` |
| `FileUtils::getCurrentBranch` | — | rama recién creada | su nombre |
| `GitStager` | nombre del fichero que el job reescribe | llano · con espacio · con `&` | queda en el stage |
| `HookInstaller::install` | — | — | script con finales `\n`, `core.hooksPath` = `.alfil/hooks` |
| `HookInstaller::clean` | — | hooks instalados | se borran y `core.hooksPath` queda sin valor |
| commit real con el hook instalado | veredicto del job | pasa · falla | el commit se hace · se rechaza |
| commit real, hook en modo `fast` | ficheros del commit | bajo `paths` (llano · espacio · `%`) · fuera de `paths` · sin añadir al stage | el job recibe solo los tres primeros |

El commit real recorre el camino entero: Git for Windows ejecuta el script con su `sh`, el script
arranca Alfil y Alfil ejecuta el job bajo `cmd.exe`. `HookStatusInspector` (un hook cuenta como
ejecutable) lo cubre `HookStatusInspectorTest`, que corre en los dos sistemas.

## E. Lo que no existe en Windows — `PlatformLimitsOnWindowsTest`

| Componente | Esperado (I5) |
|---|---|
| `CpuDetector::detect` | el valor de `NUMBER_OF_PROCESSORS`; `cgroupLimit()` es `null` |
| `MemoryDetector::detect` | `availableMb` y `totalMb` a `null` |
| `SignalTrap` | `isAvailable()` falso; `arm()` y `disarm()` no hacen nada |
| `ProcessTreeFactory` | `NullProcessTree`, no disponible, con el motivo |
| `ProcessTerminator` | avisa de que no hay árbol y aun así el proceso acaba |
| `chmod` sobre un hook | no cambia los permisos: por eso `status` no los mira |

## F. Comandos — `CliOnWindowsTest`

El `alfil` real en un proceso propio, dentro de un proyecto del directorio temporal. Es la única
cobertura de `app/Commands` en Windows: la suite de sistema no corre allí.

| Comando | Factor | Clases | Esperado |
|---|---|---|---|
| `flow --format=json` | resultado de los jobs | uno pasa, otro falla | exit 1; cada job con su código y su salida (los dos canales) |
| `job --config=` | cómo se escribe la ruta | relativa · `.\` · absoluta `\` · absoluta `/` | la misma config |
| `job --files=` | cómo se escribe el fichero | relativo `\` · relativo `/` · absoluto `\` · dos ficheros | el job recibe cada uno como un argumento, con `/` |
| | carácter del nombre | espacio · `%` · `!` · `&` | llega idéntico (I1) |
| salida de texto | comando × CI | `job` · `flow` secuencial · `flow` paralelo, dentro y fuera de CI | se ve lo que imprimió el job KO (**patógena**) |
| `job --fast-dirty` | ficheros del árbol de trabajo | modificado · nuevo con espacio · nuevo con `%` | el job recibe los tres |
| `--output=` | ruta con `\` | — | el payload queda en ese fichero |
| `conf:check --format=json` | jobs cuyo ejecutable solo resuelve el PATH | — | válido, sin `executable not found` |
| `system:info --format=json` | — | — | `cpus` = `NUMBER_OF_PROCESSORS`; memoria `null` |
| `hook` + `status --format=json` | — | repo recién creado | hook instalado, `synced`, `executable: true`, `core.hooksPath` = `.alfil/hooks` |
| `job --format=agent-hook --hook-input` | fichero del evento | bajo `paths` con `\` · con `/` · con espacio · fuera de `paths` · no existe | bloquea y el job recibe ese fichero con `/`, como por `--files` · · · silencio · silencio |

## Clases patógenas

- **`%` y `!` en un nombre de fichero.** `escapeshellarg()` de PHP los sustituye por un espacio en
  Windows y el tool recibía otro nombre (`100%.php` → `100 .php`). Lo destapó la primera ejecución
  de estos tests. `ShellArgument::quoteForCmd()` saca esos caracteres de las comillas con un `^`,
  como hace Symfony con sus argumentos; `GitStager` pasa a usarlo también.
- **Letra de unidad en otra caja** (`c:\proyecto` frente a `C:\proyecto`): la misma ruta para
  Windows, dos cadenas distintas para una comparación de prefijos. Los informes dejaban la ruta
  absoluta; ahora la comparación no distingue cajas en Windows. `ExecutionContext` ya lo resolvía
  bien (pasa por `realpath`).
- **Salida en vivo.** En el log de CI de Windows, `alfil job` no mostraba la salida del job KO. El
  executor sí la entrega al handler (el test pasa): la causa está más arriba y sigue sin
  investigar.
- **Nietos de un job.** Sin `posix_kill` no hay árbol de procesos propio: todo descansa en el
  `taskkill /T` de Symfony. Funciona: el nieto muere con el job.
