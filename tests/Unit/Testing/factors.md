# Factores — la carpeta de cada proceso de PHPUnit

Componentes: `Tests\Utils\TestsPath` (el nombre y el cerrojo) y `FileSystemTrait` (la guarda y
qué queda al acabar un test). Tests: `TestsPathTest`, `FolderClaimTest` y `FailedTestFolderTest`.

Invariantes:

1. Dos procesos que corren a la vez en el mismo checkout no comparten carpeta. Cada uno borra
   la suya antes y después de cada test; compartida, uno le borra los ficheros al otro (fue el
   rojo de `AgentOptionTest` en el CI del 2026-12-31, con `phpunit` y `phpunit-git` en paralelo).
2. La carpeta se borra entera y parte de su nombre viene de fuera (línea de comandos, entorno):
   el resultado está siempre dentro de `testsDir/`.

## Nombre de la carpeta (`TestsPath::forProcess`)

| Factor | Clases | Frontera |
|---|---|---|
| A. `--group` | ausente · `--group X` · `--group=X` · dos veces · sin valor (`--group`, `--group=`) | último argumento |
| B. `--exclude-group` | ausente · con espacio · con `=` · junto a `--group` | no es `--group` |
| C. Valor del grupo | uno · lista `a,b` · con espacios y símbolos · ruta hacia fuera (`../../src`) · solo salida (`../..`) | queda vacío tras limpiar |
| D. `TEST_TOKEN` | no definido (`false`) · `''` · `'0'` · un dígito · dos dígitos · ruta hacia fuera | `'0'` (es falsy) |

Quién da cada cosa: los tres jobs de `ci-tests` se distinguen por A (sin D); los procesos de
ParaTest y los hilos de Infection por D (ambos ponen `TEST_TOKEN`); ParaTest sobre un grupo, por
los dos. De ahí que hagan falta ambos: solo con D chocan los jobs del CI, solo con A choca ParaTest.

| A | C | D | Carpeta |
|---|---|---|---|
| ausente | — | no definido | `testsDir/main` |
| `--group git` / `--group=git` | uno | no definido | `testsDir/git` |
| `--group release,git` | lista | no definido | `testsDir/release-git` |
| dos veces | — | no definido | la del último (como PHPUnit) |
| sin valor | vacío | no definido | `testsDir/main` |
| solo `--exclude-group` | — | no definido | `testsDir/main` |
| ausente | — | `'1'` / `'0'` / `'10'` | `testsDir/main-1` / `-0` / `-10` |
| ausente | — | `''` | `testsDir/main` |
| `--group git` | uno | `'3'` | `testsDir/git-3` |
| `--group=../../src` | hacia fuera | no definido | `testsDir/src` |
| `--group ../..` | solo salida | no definido | `testsDir/main` |
| ausente | — | `'../../src'` | `testsDir/main-src` |

**Clase patógena:** C y D con una ruta hacia fuera. Sin la limpieza, `--group=../../src` haría
que el `setUp` del primer test de sistema borrase `src/`.

Dos ejecuciones del mismo grupo sin `TEST_TOKEN` a la vez (dos terminales, o el job `coverage` y
un `phpunit` a mano) reciben el mismo nombre. Eso lo cubre el cerrojo de la sección siguiente; el
pid en el nombre lo evitaría, pero cada ejecución que muere dejaría una carpeta que nadie reutiliza.

## Una carpeta, un proceso (`TestsPath::claim` y la guarda de `FileSystemTrait`)

Invariante: un proceso no borra el contenido de la carpeta que tiene otro proceso vivo. La toma
antes de tocarla por primera vez (un `flock` sobre `testsDir/.<carpeta>.lock`, junto a la carpeta
porque esta aparece y desaparece con cada test); si no puede, no toca nada y se para.

| Factor | Clases |
|---|---|
| I. Estado del cerrojo | libre sin fichero · lo tiene este proceso · lo tiene otro proceso vivo · lo tuvo un proceso que ya acabó · lo tuvo un proceso que acabó dejando un hijo vivo |
| J. Carpeta pedida | la misma · otra |
| K. Carpeta que toca el test | la del proceso · otra cualquiera (un sandbox de `/tmp`) |
| L. Directorio actual del proceso | el del proyecto · otro (un test que ha hecho `chdir`) |

| I | J | `claim()` |
|---|---|---|
| libre sin fichero | — | `true`, crea `.<carpeta>.lock` |
| este proceso | la misma | `true` (ya la tiene) |
| otro proceso vivo | la misma | `false` |
| otro proceso vivo | otra | `true` (un cerrojo por carpeta) |
| proceso que ya acabó | la misma | `true` |
| proceso que acabó dejando un hijo | la misma | `true` |

| K | `claim()` | L | Qué hace el proceso |
|---|---|---|---|
| la del proceso | `true` | — | sigue |
| la del proceso | `false` | el del proyecto / otro | mensaje por stderr, `exit 1`, la carpeta queda como estaba |
| otra | — (no se pide) | — | sigue, sin fichero de cerrojo |

**Clase patógena:** el hijo que queda vivo. Un proceso lanzado por un test hereda los descriptores
abiertos de PHPUnit; con el cerrojo entre ellos, la carpeta seguiría tomada con los tests ya
acabados y la siguiente ejecución esperaría a nadie. El fichero se abre con el modo `e` (cerrar al
ejecutar); comprobado en PHP 7.4 y 8.4 que sin él el cerrojo sobrevive al padre.

Decisiones:

- **Se pide al borrar, no al arrancar.** Quien no usa la carpeta (la suite unitaria, el grupo
  `integration`, el proceso padre de ParaTest) no la toma, así que un test unitario se puede lanzar
  mientras corre la suite.
- **Parar, no esperar ni cambiar de carpeta.** La constante ya está repartida por los data
  providers cuando se descubre el conflicto. El mensaje da la salida: `TEST_TOKEN=2`.
- **Los ficheros `.lock` no se borran.** Borrarlos al salir abre una carrera entre quien lo suelta
  y quien acaba de abrirlo. Están ocultos y los ignora el `.gitignore` de `testsDir/`.

## Qué queda al acabar un test (`deleteOrKeepDirStructure`)

| Factor | Clases |
|---|---|
| E. Cómo acaba el test | pasa · se salta · falla una aserción · lanza una excepción |
| F. Infection | no · sí (`INFECTION` en el entorno) |
| G. Fila del provider | sin filas · con nombre (símbolos) · sin nombre (`0`) |
| H. Lo que dejó la vez anterior | nada · su propia carpeta · la de otro test |

| E | F | H | Carpeta del test | `failed/` |
|---|---|---|---|---|
| pasa / se salta | — | — | se borra | nada |
| falla / lanza | no | nada | se mueve | `failed/<Clase>-<test>[-<fila>]@<carpeta>` con todo lo que tenía |
| falla / lanza | sí | — | se borra | nada |
| falla | no | la suya y la de otro | se mueve | la suya sustituida, la del otro intacta |

Bajo Infection los tests fallan a propósito miles de veces: guardar cada carpeta sería ruido y
disco. `failed/` no se limpia sola (un proceso que la vaciase al arrancar se llevaría lo de los
demás); se sustituye por test y se borra a mano.

Nombre del residuo (`TestsPath::ofFailedTest`): clase sin namespace, método, fila (`0` cuenta
como fila), todo limpiado igual que el grupo y cortado a 180 caracteres para que quepa en una
entrada de directorio junto a `@<carpeta>`.

## Los dobles de los comandos (`CreatesApplication::createApplication`)

Invariantes: (1) en los tests, ningún comando se crea con el instalador de hooks, el parser o el
disco reales; (2) lo que lleva el `.phar` (`app/`, `bootstrap/`, `compat/`, `config/`, `src/`) no
nombra nada de `tests/`.

Los comandos se crean dentro de `Kernel::bootstrap()` (Laravel Zero pide Artisan ahí para fijar el
comando por defecto) y reciben sus dependencias en el constructor: un `setUp()` llega tarde. Los
dobles entran con `afterBootstrapping()` sobre el paso que registra los providers.

| Quién arranca la aplicación | El gancho se ejecuta | Resultado |
|---|---|---|
| los tests | sí | dobles puestos antes de que exista ningún comando |
| los tests | no (Laravel Zero renombra o quita el paso) | `createApplication()` lanza una excepción: ningún test llega a ejecutar un comando |
| `alfil` (fuente o `.phar`) | — | bindings de producción; nada de `tests/` a la vista |

**Clase patógena:** la segunda fila sin la comprobación. Los tests de `hook` y `hook:clean`
instalarían y borrarían los hooks del propio repositorio sin que nada fallase.

Tests: `ShippedCodeTest` (invariante 2). La segunda fila se comprobó rompiendo el gancho a mano:
los 48 tests de `CreateHookCommandTest` dan la excepción. No tiene test propio: arrancar una
aplicación sin dobles dentro de la suite cambia la aplicación de las fachadas para los tests
siguientes.

## Fuera de la tabla

- `ReleaseTestCase` quita del residuo la copia del binario (7 MB por test fallido).
- El grupo `release` es secuencial aunque tenga su carpeta: escribe en la raíz del repositorio
  (`alfil.php`, `core.hooksPath`, `.alfil/hooks/`).
- Las clases del grupo `git` que trabajan en un sandbox de `/tmp` heredan de `ConsoleTestCase`,
  no de `SystemTestCase`: no crean ni toman la carpeta del proceso.
