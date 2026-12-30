# Factores — interrupción de una ejecución

Componentes: `SignalTrap` (anota la señal) y los dos bucles de `FlowExecutor`, que son quienes la
leen y hacen el trabajo.

## Invariante

Cuando Alfil recibe SIGHUP, SIGINT o SIGTERM mientras corren sus jobs, no queda vivo ningún proceso
que estos hayan lanzado, no arranca ninguno más y el exit code es `128 + señal` en cualquier comando
y formato. El informe se emite igual, con lo interrumpido marcado como tal.

## Factores

| Factor | Clases de equivalencia |
|---|---|
| Señal | SIGHUP (1), SIGINT (2), SIGTERM (15) |
| Quién la recibe | solo Alfil · Alfil y los jobs a la vez (Ctrl-C, un runner que cancela) · solo un job (el sistema, sin memoria) |
| Momento | con los jobs corriendo · mientras se para uno que se pasó de su `timeout` · entre la consulta de la bandera y la recogida de los que han acabado |
| Bucle | secuencial (`runJob()`), pool (`executeParallel()`), pool forzado por el muestreo de memoria |
| Comando | `flow`, `flows`, `job`, `hook:run` con otra ref detrás, `flow --repeat` |
| Formato | texto, `json`, `agent-hook` (su exit es siempre 0 salvo este caso) |
| Trabajo pendiente | nada, jobs en cola, otro flow detrás, otra pasada detrás |
| Pasada de `--repeat` cortada | la primera (no hay informe), otra (informe de las que acabaron, sin la cortada) |
| Respuesta del job a SIGTERM | muere, la ignora (hace falta SIGKILL tras 5 s) |
| Señales | una, varias durante la limpieza |
| `pcntl` | cargada, no cargada |

Con más de tres factores, la tabla es un pairwise: `InterruptedRunTest::interruptedRuns`. La pasada cortada
solo cambia el informe, así que va aparte: `InterruptedRunTest::repeatedRuns`.

## Clases patógenas

- **Ctrl-C en una terminal, o un runner que cancela**: la señal llega a todo el grupo, también a los
  jobs. Un job que muere por ella no ha fallado. La bandera se consulta antes de recoger los jobs
  terminados y otra vez después de recogerlos, por si llega en medio
  (`FlowExecutorTest::a_job_that_dies_of_the_signal_of_the_run_before_it_is_seen_was_interrupted`); en el
  bucle secuencial, después de que el proceso acabe. Allí no puede haber un
  `Process::wait()`: lanza una excepción si el job murió por una señal, y se lleva el informe y el exit.
- **La señal ya está cuando el pool mira por primera vez**: no arranca ningún job y lo único que se
  escribe es el aviso por stderr, con la señal por su nombre
  (`FlowExecutorTest::a_signal_is_announced_by_its_name_before_the_jobs_are_stopped`). El mismo aviso
  lo ve `InterruptedRunTest` desde fuera, en un proceso real.
- **Solo muere un job**: no hay interrupción. Es un KO más, con `128 + señal`, y la cola sigue
  (`FlowExecutorTest::signalsFromOutside`).
- **La señal llega mientras se para otro job**: esa espera dura hasta 5 s y deja un hueco libre. No se
  llena.
- **Segunda señal durante la limpieza**: el manejador solo anota la primera. Si hiciera el trabajo,
  la segunda lo dejaría a medias.
- **`agent-hook`**: `exitCodeFor()` devuelve 0 pase lo que pase; el exit de una interrupción se
  decide antes.
- **`ignore-errors-on-exit`, entrada vacía tolerada, fix aplicado**: las tres convierten un exit
  distinto de cero en OK. Un job matado es KO siempre.

## Descartado: respetar una señal heredada como ignorada

`nohup` deja SIGHUP ignorada, y una shell hace lo mismo con SIGINT en lo que lanza en segundo plano.
No se puede saber: PHP instala su propio manejador al arrancar y `/proc/self/status` ya no la muestra
como ignorada (comprobado en 7.4 y 8.4). Tampoco servía antes: los procesos que lanza PHP no heredan
el «ignorar», así que los jobs morían igual y solo quedaba Alfil. Para que una ejecución sobreviva a
su terminal hace falta otra sesión (`setsid`).

Cobertura: `SignalTrapTest`, `InterruptedRunTest` y `InterruptedRunReleaseTest`.
