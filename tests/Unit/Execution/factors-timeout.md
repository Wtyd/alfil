# `timeout` por job — tabla de factores

El límite lo aplican dos bucles distintos: `FlowExecutor::collectFinished()` en paralelo y
`FlowExecutor::runJob()` en secuencial. Cada fila se prueba en los dos salvo que diga lo contrario.

| Factor | Clases |
|---|---|
| Camino | secuencial · paralelo |
| Duración frente a `timeout` | menor · mayor · sin `timeout` |
| Cómo habría terminado el job | exit 0 · exit ≠ 0 · `ignore-errors-on-exit` |
| Reacción a SIGTERM | muere · la ignora (SIGKILL tras la gracia) — ya cubierto en `ProcessTerminatorTest` |
| Vecinos en vuelo | ninguno · uno que sigue · otro que también vence |
| Cola | vacía · job que cabe al liberarse los cores · job con `needs` del matado |
| `fail-fast` | no · sí |
| `fail-after` | ausente · menor que `timeout` · mayor (aviso en `conf:check`) |
| Espera antes de empezar | ninguna · más larga que el `timeout`: su turno, un hueco (`cores`), un `needs`, memoria |

| # | Caso | Resultado |
|---|---|---|
| T1 | dura menos que `timeout` | el suyo, sin `killedReason` |
| T2 | dura más | KO, `killedReason: timeout of Ns exceeded`, en ~N s |
| T3 | dura más con `ignore-errors-on-exit` | KO igualmente |
| T4 | dura más; un vecino sigue | el vecino termina con su propio resultado |
| T5 | dura más; la cola espera sus cores | el siguiente arranca (los cores se liberan) |
| T6 | dura más; hay un job con `needs` de él | `needs X failed` |
| T7 | dura más con `fail-fast` | la cola se salta por fail-fast |
| T8 | sin `timeout`, pasa `fail-after` | KO al terminar, sin matar (lo de siempre) |
| T9 | espera en la cola más que su `timeout` y luego dura menos | el suyo: el reloj de un job empieza con él |

| `timeout` en la config | Resultado |
|---|---|
| entero ≥ 1 | válido |
| 0, negativo, string, float, null | error |
| < `fail-after` o < `warn-after` | aviso: el umbral no se alcanza nunca |
| = `fail-after` | válido (se alcanzan los dos) |
| en `commit-msg` | error: no aplica (se valida dentro del propio proceso) |
