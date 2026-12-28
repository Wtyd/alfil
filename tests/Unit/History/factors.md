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
