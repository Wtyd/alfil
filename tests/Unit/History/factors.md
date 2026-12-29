# Tabla de factores — historial de ejecuciones en dos ubicaciones (4.1)

```
COMPONENTE: RunHistoryStore (escritura y rotación) y RunHistoryReader (lectura)
INVARIANTE(S):
  I1. Se escribe solo en `.alfil/history/`. `.githooks/history/` (hasta 4.0) solo se lee y se rota.
  I2. Un historial anterior a 4.1 sigue apareciendo en `profile` y `profile:list` sin hacer nada.
  I3. Ninguna ejecución se pierde ni se cuenta dos veces: el mismo nombre de fichero en las dos
      ubicaciones es una ejecución, y manda la de `.alfil/`.
  I4. Solo se borra lo que cae fuera de la ventana (`history-size`), por antigüedad, esté donde esté.
CLASE PATÓGENA: la misma ejecución en las dos ubicaciones. Si la rotación borra una copia y deja
  la otra, la ejecución «vuelve» y ocupa plaza otra vez.
```

| Factor | Clases de equivalencia | AVL |
|---|---|---|
| runs en `.alfil/history/` | ninguno · algunos | — |
| runs en `.githooks/history/` | ninguno · algunos · más recientes que los de `.alfil/` | — |
| solapamiento | disjuntos · el mismo fichero en ambas | — |
| `history-size` N frente a la unión U (tras escribir) | U < N · U = N · U > N | U = N−1, N, N+1; N = 1 |
| otras entradas | `.gitignore` propio · fichero que no casa con `<ts>-<slug>.json` · otro flow | — |

## Lectura

| `.alfil/history/` | `.githooks/history/` | `listRuns()` |
|---|---|---|
| — | — | vacío |
| runs | — | esos, de más antiguo a más reciente |
| — | runs | esos (I2) |
| runs | runs distintos | la unión en una sola serie, ordenada por fecha (no por ubicación) |
| run X | el mismo X | X una vez, con el contenido de `.alfil/` (I3) |

## Escritura y rotación

| Situación | Resultado |
|---|---|
| cualquier escritura | fichero en `.alfil/history/`; se crea `.alfil/history/.gitignore` con `*` si no existe (uno que exista no se toca) |
| U ≤ N | no se borra nada |
| U > N | se borran las U − N más antiguas, en la ubicación en que estén |
| X en ambas y X dentro de la ventana | cuenta una vez; las dos copias siguen |
| X en ambas y X fuera de la ventana | se borran las dos copias |
| misma marca de tiempo y flow ya en `.githooks/history/` | la nueva lleva sufijo `-1`: no la tapa |
| otro flow en cualquiera de las dos | intacto |

Tests: `tests/System/History/RunHistoryStoreTest.php` (`the_window_counts_both_locations_and_drops_the_oldest`
materializa la tabla de rotación) y `RunHistoryReaderTest.php` (`it_reads_the_runs_of_both_locations_as_one_series`).
`RunHistoryRotationTest` cubre el orden de `staleFiles()`.

---

# Qué ejecuciones se guardan (`FlowRunner`, `FlowsRunner`)

INVARIANTE: una ejecución se guarda si el `history-size` **que le toca a su comando** es mayor que 0, o con
`--save-history`. Cómo haya acabado no cuenta, salvo que la hayan interrumpido.

| Factor | Clases de equivalencia |
|---|---|
| comando | `flow` · `flows` con varios flows · meta-flow · `job` · `hook:run` |
| `history-size` global (`flows.options`) | ausente · 0 · N |
| `history-size` del flow | ausente · 0 · N |
| `--save-history` · `--dry-run` | no · sí |
| resultado | OK · KO · interrumpida (`InterruptedRunTest`) |

| comando | global | del flow | flag | Se guarda |
|---|---|---|---|---|
| `flow`, meta-flow | ausente / 0 | ausente | no | no |
| `flow`, meta-flow | N | ausente | no | sí |
| `flow` | N | 0 | no | no: manda el del flow |
| `flow` | N | 0 | sí | sí, con la ventana de 100 |
| `flow` | ausente | N | no | sí |
| `flows a b` | N | 0 en los dos | no | sí, como `a+b`: el de cada flow no se mira |
| `flows a b` | ausente | N en los dos | no | no: ídem |
| `job`, `hook:run` | N | * | — | no |
| cualquiera | * | * | `--dry-run` | no |
| cualquiera, con un job KO | N | ausente | no | sí, con sus recuentos |

Tests: `tests/System/Commands/HistoryPersistenceTest.php` (`the_history_size_that_counts_is_the_one_of_the_command`
materializa las filas en las que el global y el del flow no dicen lo mismo, y las de `job` y `hook:run`).

---

# Qué entra en la serie de `profile` (`ProfileCommand`, `RunHistoryReader`)

INVARIANTE: `count` + `excluded` = ejecuciones que quedan tras `--since` y `--last`. Un valor que falta se
cuenta aparte; nunca vale 0.

| Factor | Clases de equivalencia | AVL |
|---|---|---|
| métrica | `time` · `peak-memory` · `peak-cores` | — |
| de quién | el flow · un job (`--job`) | — |
| ejecución | con `--stats` · sin él | — |
| el job en la ejecución | está · no está (renombrado, u otro reparto) | — |
| `--since` frente a la fecha de una ejecución | el mismo día · el siguiente · ausente | D, D+1 |
| `--last` frente a las N que quedan | menor · igual · mayor · ausente | N−1, N, N+1 |
| serie (`Percentiles`, probado en `PercentilesTest`) | un valor · plana · variada | 1, 2; p95 ≠ máximo desde 20 |

| métrica | de quién | Valores de la serie | `excluded` |
|---|---|---|---|
| `time` | flow | todas | 0 |
| `time` | job | las que tienen el job | las que no |
| `peak-memory` · `peak-cores` | flow | las hechas con `--stats` | las demás |
| `peak-memory` | job | las que tienen el job **y** `--stats` | las demás |
| `peak-cores` | job | error, exit 1 | — |

| `--since` | `--last` | Quedan |
|---|---|---|
| el día D de una ejecución | — | esa y las posteriores |
| D+1 | — | solo las posteriores |
| — | < N | las más recientes |
| — | ≥ N | todas |
| deja M | < M | las `--last` más recientes |
| deja M | > M | las M |

Tests: `tests/System/Commands/ProfileCommandTest.php` (`a_metric_is_read_from_the_runs_that_recorded_it` y
`since_and_last_choose_the_runs_of_the_series` son estas dos tablas).

---

# La memoria que se aprende del historial (`RunHistoryReader::peakMemoryP95ByJob()`)

INVARIANTE: un job reserva el p95 de sus picos, no el máximo: una ejecución suelta que se dispara no le
cambia la reserva. Un fichero que no se entiende no aporta nada y no estorba a los demás.

| Factor | Clases de equivalencia | AVL |
|---|---|---|
| picos altos entre los de un job | menos del 5 % · más | 1 y 2 de 20 |
| dónde están las ejecuciones | `.alfil/history/` · `.githooks/history/` · repartidas | — |
| de qué flow son | uno · varios (el job gasta lo mismo en todos) | — |
| contenido | bueno · no es JSON · cortado · un escalar · `jobs` que no es lista · job sin nombre · pico ausente, `null` o texto | — |
| la entrada `*.json` | un fichero · un directorio · un fichero sin permiso de lectura · uno que parece legible y falla al leerlo | — |

CLASES PATÓGENAS: el directorio y el fichero que otro Alfil borra al rotar justo antes de leerlo. `is_readable()` los da por
buenos y leerlos es un error, así que ni el flow ni el hook arrancan. No se comprueba antes: se lee y se admite que falle. La
segunda se prueba con un enlace a `/proc/self/mem`, que pasa las comprobaciones y falla siempre.

Tests: `tests/System/History/RunHistoryReaderTest.php` (`the_memory_of_a_job_is_the_p95_of_its_peaks`,
`what_is_not_a_peak_teaches_nothing` y `an_entry_that_cannot_be_read_teaches_nothing`).
