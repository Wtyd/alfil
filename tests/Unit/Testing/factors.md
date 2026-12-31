# Factores — la carpeta de cada proceso de PHPUnit

Componentes: `Tests\Utils\TestsPath` (el nombre) y `FileSystemTrait::deleteOrKeepDirStructure()`
(qué queda al acabar un test). Tests: `TestsPathTest` y `FailedTestFolderTest`.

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

**Hueco conocido:** dos ejecuciones del mismo grupo sin `TEST_TOKEN` a la vez (dos terminales, o
el job `coverage` y un `phpunit` a mano) comparten carpeta. Cerrarlo pide el pid en el nombre, y
entonces cada ejecución que muere deja una carpeta que nadie reutiliza.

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

## Fuera de la tabla

- `ReleaseTestCase` quita del residuo la copia del binario (7 MB por test fallido).
- El grupo `release` no es paralelizable aunque tenga su carpeta: escribe en la raíz del
  repositorio (`alfil.php`, `core.hooksPath`, `.alfil/hooks/`).
