# Tabla de factores — opciones de `flow`, `flows` y `job` por su efecto

La traza (`effectiveOptions`, la cabecera `Settings:`) dice qué valor ganó, no si llegó a usarse, y
un exit 0 sale igual de una ejecución sin ningún job. Estos tests miran lo que pasó: qué jobs
corrieron (cada uno deja su nombre en un fichero), en qué orden y con qué exit.

## 1. Filtros de jobs — `FlowPreparer::optionThatLeavesOut()` y `csvOption()`

| Factor | Clases |
|---|---|
| Opción | `--only-jobs` · `--exclude-jobs` · las dos |
| Lista | un nombre · varios, en otro orden que el flow · con espacios · repetidos |
| Comando | `flow` · `flows` (sobre la unión de los flows) |

| Opción | Corren |
|---|---|
| `--only-jobs` | los nombrados, en el orden del flow |
| `--exclude-jobs` | los demás, en el orden del flow |
| las dos | ninguno; exit 1 |

El número de procesos no es un factor: el filtro se aplica al preparar el plan. Con `needs`, ver
`FlowNeedsLeftOutTest`.

## 2. Límites de tiempo — de la línea de comandos o la config al exit

Dos capas independientes (el `time-budget` del flow y el `warn-after`/`fail-after` de cada job), dos
orígenes para cada una y un flag que apaga las dos.

| Factor | Clases |
|---|---|
| Comando | `flow` · `flows` · `job` |
| Capa | `time-budget` del flow · `fail-after` del job · `timeout` del job |
| Origen | config · flag · flag sobre otro valor de la config |
| El límite | no se cruza · se cruza `warn-after` · se cruza `fail-after` |
| `--no-time-budget` | no · sí |

| Capa | Se cruza | `--no-time-budget` | Exit | Qué dice el informe |
|---|---|---|---|---|
| cualquiera | no | – | 0 | el límite, sin cruzar |
| flow | `warn-after` | no | 0 | `timeBudget.warned` |
| flow | `fail-after` | no | 1 | `timeBudget.failed`; los jobs siguen en OK |
| job | `fail-after` | no | 1 | el job en KO por `threshold`, con `exitCode: 0` |
| flow y job | `fail-after` | **sí** | 0 | ni `timeBudget` ni `threshold` |
| `timeout` | – | **sí** | 1 | `killedReason`: el flag apaga los avisos, no el límite que mata |

**Clase patógena**: `--warn-after` con un `fail-after` en la config del flow. El flag cambia su mitad
del par, no el par entero.

`TimeBudgetTest` cambia solo el reloj del ejecutor, para no esperar segundos de verdad; con el reloj
real, `JobReleaseTest` y `tests/System/CiFeatures/TimeBudgetTest.php`.

## 3. Opciones de un flow frente a las globales

Qué valor gana, clave a clave, es de `EffectiveOptionsResolverTest`. Aquí, que la ejecución use el
que ha ganado.

| Factor | Clases |
|---|---|
| Opción | `fail-fast` · `allocator` · `processes` · `stats` · `memory-budget` · `time-budget` (en §2) |
| Quién la declara | solo el flow · los dos, con valores distintos · solo la global, y el flow declara otra |
| Valor del flow | uno cualquiera · el de por defecto, escrito a mano |

Con dos cores, un job que falla (1 core), uno grande (2 cores) y uno pequeño (1 core):

| `fail-fast` | `allocator` | `processes` | Corren, detrás del que falla |
|---|---|---|---|
| no | `fifo` | 2 | grande, pequeño |
| no | `greedy` | 2 | pequeño (cabe junto al que falla), grande |
| no | `greedy` | 1 | grande, pequeño |
| sí | `fifo` | 2 | ninguno |

**Clase patógena**: el valor por defecto escrito a mano en el flow (`fail-fast: false`, `allocator:
fifo`, `processes: 1`, `stats: false`). Tiene que ganar a la global igual que cualquier otro.

## 4. Ejecuciones que no lanzan nada, en cada formato

Si no se ha lanzado nada, no hay fallo que contar: exit 0 y un informe que se pueda leer.

| Formato | `--dry-run` | Todos los jobs saltados (`--fast` sin nada en staging), con `--stats` |
|---|---|---|
| `text` | los comandos | los saltos y la tabla |
| `json` | `dryRun`, sin exit codes | `skipped: 2`, sin exit codes, y `stats` a cero |
| `junit` | los casos, sin fallos | los casos, como `skipped` |
| `codeclimate`, `sarif` | ninguna incidencia | ninguna incidencia |
| `agent-hook` | nada en stdout | nada en stdout |
