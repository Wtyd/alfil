# Tabla de factores — `flow --repeat` (src/Flaky, FlowRunner::runRepeated)

Componentes con varios factores interactuando: `JunitReport` (parser), `FlapAggregator`
(clasificador), `FlowRunner::runRepeated()` (bifurcación y guards) y `JobAbstract::getJunitPath()`
(resolución de la ruta). El CLAUDE.md exige esta tabla antes de tocarlos.

Invariante global: **un test nunca cuenta como "pasó" en una pasada cuyo junit no se pudo leer**.
Clase patógena: una pasada que crashea sin escribir junit. Sin el borrado previo (anti-stale) se
leería el junit de la pasada anterior y el test saldría verde.

---

## A. Clasificador (`FlapAggregator`) — por (job, test-id) cruzando N pasadas

Factores por pasada `k`:

- **F1 — estado del fichero junit del job**: `ok` | `corrupt` (no parsea, truncado, vacío, raíz
  inesperada) | `missing` (no existe tras la pasada) | `stale` (no se pudo borrar antes de la pasada).
- **F2 — presencia del test-id** (si F1=ok): `present` | `absent-from-file`.
- **F3 — estado del testcase** (si present): `passed` | `failure` | `error` | `skipped` | `warning`.

Normalización:

| F1 | F2 | F3 | Cuenta como |
|---|---|---|---|
| corrupt / missing / stale | — | — | **anomalía de pasada** del job: sale del denominador de todos sus tests |
| ok | absent-from-file | — | `x` (ausencia neutral) |
| ok | present | passed | `g` (GREEN) |
| ok | present | failure, error | `n` (NONGREEN) |
| ok | present | skipped, warning | `s` (NEUTRAL) |

`exec = g + n`, `T = --flap-threshold` (entero ≥ 1, default 1).

| # | Condición | Clase | Exit |
|---|---|---|---|
| 1 | g>0 ∧ n=0 ∧ s=0 ∧ x=0 | `stable-pass` | 0 |
| 2 | n>0 ∧ g=0 ∧ s=0 ∧ x=0 | `stable-fail` | 1 |
| 3 | g>0 ∧ n>0 ∧ min(g,n) ≥ T | `flaky` | 1 |
| 4 | g>0 ∧ n>0 ∧ min(g,n) < T | `suspect` | 0 |
| 5 | g>0 ∧ n=0 ∧ (s>0 ∨ x>0) | `stable-pass-with-skips` | 0 |
| 6 | n>0 ∧ g=0 ∧ (s>0 ∨ x>0) | `stable-fail-with-skips` | 1 |
| 7 | exec=0 ∧ s>0 | `always-skipped` | 0 |
| ~~8~~ | ~~exec=0 ∧ s=0 ∧ x>0~~ | **inalcanzable** | — |
| 9 | anomalías de pasada (ortogonal) | lista `anomalies[]` + aviso | 0 salvo fila 9b |
| 9b | job con junit sin **ninguna** pasada legible | `inconclusive` | 1 |
| 10 | test-id repetido en una pasada | se fusiona (gana el peor: n > g > s) + `collisions[]` | — |

Precedencia: g>0 ∧ n>0 decide flaky/suspect aunque haya s o x (filas 3/4 antes que 5/6).

**Fila 8 eliminada al implementar.** La card la describía como "id que aparece y desaparece", pero un
test solo existe como fila si alguna pasada legible lo reportó, y entonces aporta g, n o s. Por tanto
`g=n=s=0 ∧ x>0` no puede darse. El caso real (id presente en unas pasadas y ausente en otras) ya lo
recogen las filas 5, 6 y 7 con `x>0`, y el informe expone `absent` por test.

AVL del umbral: T=2 con min(g,n) ∈ {1 → suspect, 2 → flaky, 3 → flaky}. Con T=1 la fila 4 es inalcanzable.

Identidad: `classname` (o `class`, o `file`) + `::` + `name` verbatim. El sufijo de dataset
(`with data set #0` / `with data set "label"`) ya viene en `name`.

## B. Bifurcación del comando

| `--repeat` | `--dry-run` | `--format` | jobs con junit en el plan | rutas junit | Resultado |
|---|---|---|---|---|---|
| ausente / 1 | * | * | * | * | `run()` intacto |
| 0, negativo, no entero | * | * | * | * | error, exit 1 |
| ≥ 2 | sí | * | * | * | `run()` (repeat ignorado) |
| ≥ 2 | no | junit, sarif, codeclimate, claude-code | * | * | error, exit 1 |
| ≥ 2 | no | text, json, vacío | ninguno | — | error, exit 1 |
| ≥ 2 | no | text, json, vacío | ≥ 1 | dos jobs con la misma ruta | error, exit 1 |
| ≥ 2 | no | text, json, vacío | ≥ 1 | distintas | `runRepeated()` |

`--flap-threshold`: 0, negativo o no entero → error, exit 1. Con `--repeat` < 2 → aviso "ignored".

**Unicidad de rutas en el plan, no en `conf:check`.** `extends` copia todas las claves del padre:
`phpunit-git extends phpunit` hereda su `log-junit`. Dos jobs pueden compartir ruta legítimamente
mientras no se repitan en el mismo flow, así que la comprobación vive en `runRepeated()`.

## C. Ruta junit por job (`JobAbstract::getJunitPath()`)

| `junit` | type con `log-junit` en ARGUMENT_MAP | `log-junit` | Ruta | `conf:check` |
|---|---|---|---|---|
| string no vacía | * | ausente | `junit` | — |
| string no vacía | sí | igual | `junit` | — |
| string no vacía | sí | distinto | `junit` | warning |
| ausente | sí (phpunit, paratest) | string no vacía | `log-junit` | — |
| ausente | sí | ausente | null | — |
| ausente | no (custom, pest, phpstan…) | — | null | — |
| no string / vacía | * | * | null (salvo derivación) | warning |

## D. `--keep-junit=DIR` (`JunitArchive`, `FlowRunner::runRepeated()`)

Invariantes:

- **I1** — payload JSON y exit code idénticos con y sin `--keep-junit`. Por construcción: la pasada
  lee sus `JunitReport` y solo después copia.
- **I2** — al terminar, `DIR` no contiene ningún `<job>.pass-<N>.xml` de un job del plan que no haya
  escrito esta ejecución.
- **I3** — si `DIR` no se puede usar, no corre ninguna pasada.

Clase patógena: restos de una ejecución anterior con más pasadas (`tests.pass-7.xml` cuando ahora
`--repeat=3`). Sin el borrado previo quedarían junto a las pasadas de esta ejecución como si fueran suyas.

| Factor | Clases de equivalencia | AVL |
|---|---|---|
| K1 `--keep-junit` | ausente / vacío · dado | — |
| K2 modo | `--repeat` < 2 · ≥ 2 · ≥ 2 con `--dry-run` | repeat = 1, 2 |
| K3 estado de `DIR` | no existe · no se puede crear (un componente es fichero) · es un fichero · no escribible · vacío · con restos propios · con ficheros ajenos | resto con N ≤ repeat, N > repeat |
| K4 junit de (job, pasada) | `ok` · `corrupt` · `missing` · `stale` | — |
| K5 nombres de job | planos · con caracteres fuera de `[A-Za-z0-9_.-]` · numéricos · dos que colisionan al sanear | — |
| K6 patrón de resto | `<job>.pass-<N>.xml` exacto · algo antes o después · sin número · otra extensión · job ajeno al plan · directorio con ese nombre | — |

| K1 | K2 | K3 / K5 | Resultado |
|---|---|---|---|
| ausente | * | * | comportamiento de las tablas A–C |
| dado | repeat < 2 | * | aviso `--keep-junit has no effect without --repeat=N (N >= 2). Ignoring.`; `DIR` ni se crea ni se valida |
| dado | ≥ 2 + dry-run | * | `run()`; `DIR` intacto, sin aviso |
| dado | ≥ 2 | nombres que colisionan | error, exit 1, 0 pasadas, `DIR` sin crear |
| dado | ≥ 2 | es un fichero · no se puede crear · no escribible | error, exit 1, 0 pasadas |
| dado | ≥ 2 | resto propio imborrable | error, exit 1, 0 pasadas |
| dado | ≥ 2 | no existe | se crea con sus padres; pasadas normales |
| dado | ≥ 2 | restos propios | borrados antes de la pasada 1, cualquiera que sea su N |
| dado | ≥ 2 | ficheros ajenos (K6 salvo el exacto) | intactos |

| K4 | `<job>.pass-<k>.xml` |
|---|---|
| `ok` | copia byte a byte |
| `corrupt` | copia byte a byte: lo escribió esta pasada y es el que hay que abrir |
| `missing` | no se crea |
| `stale` | no se crea: es de una pasada anterior |

Un job sin junit declarado nunca genera fichero. Una copia que falla a mitad de ejecución avisa por
stderr y no cambia nada más: siguen las pasadas y el exit code lo decide el informe.

Saneado del nombre: todo byte fuera de `[A-Za-z0-9_.-]` pasa a `-` (una letra multibyte, un guion por byte).

Sin test: «resto propio imborrable». Con `DIR` escribible, `unlink()` solo falla con sticky bit y
fichero de otro usuario, o con atributos del sistema de ficheros; no se reproduce sin un segundo usuario.
El estado `stale` tampoco se reproduce de extremo a extremo por el mismo motivo: K4 se cubre en
`JunitReportTest` (`wasWritten()`) y las filas `ok`/`corrupt`/`missing` además en `RepeatTest`.

## E. Motivo del fallo (`FailureReason`, `JunitReport::getFailures()`, `FlapAggregator`)

Invariantes:

- **I1** — Σ `count` de los `failures` de un test = su `failed`. Por construcción: un motivo por
  (test, pasada), el del primer hijo `failure`/`error`.
- **I2** — el payload sin `failures` es idéntico al de antes de existir el campo.
- **I3** — ningún contenido de un junit que parsea hace fallar el comando.

Lo que escriben las herramientas (fixtures en `fixtures/`, junit reales de una misma batería de fallos):

| | PHPUnit 9.6 / 13.4, ParaTest 6 / 7 | Pest 1 | Pest 5.4 |
|---|---|---|---|
| Atributo `message` | no existe | no existe | no existe |
| Inicio del texto | `Clase::método` en su línea (con dataset, PHPUnit 9.6 y ParaTest 6 añaden ` (args)`) | `/ruta/del/fichero.php::name` en su línea | el `name` del testcase **pegado al mensaje** |
| `<error>` | `Tipo: mensaje`; vacío → `Tipo: ` | `Tipo: mensaje` | `Tipo: mensaje`; vacío → `Tipo` |
| Tras el mensaje | línea en blanco y traza | línea en blanco y traza | `at ruta:línea` |
| Test sin afirmaciones | PHPUnit 9.6 y ParaTest 6, `<error>`; PHPUnit 13.4 y ParaTest 7, nada (verde) | nada (verde) | nada (verde) |
| Profundidad de la clase | PHPUnit, dentro de su suite; ParaTest, colgada de la raíz | las dos cosas en un mismo fichero | dentro de su suite |

| Factor | Clases de equivalencia |
|---|---|
| P1 hijos del testcase | ninguno · `skipped` · `warning` · un `failure` · un `error` · varios `failure` · `failure`+`error` · `error`+`failure` · `skipped`+`failure` · `system-out` antes |
| P2 atributo `message` | ausente · vacío · solo espacios · una línea · varias líneas · con prefijo de tipo |
| P3 atributo `type` | ausente · con espacios alrededor · FQCN |
| P4 forma del texto | PHPUnit (línea de identidad) · PHPUnit 9.6 con dataset · clase con puntos · Pest 1 (el fichero en vez de la clase) · Pest (nombre pegado) · Pest con dataset y `describe` · `Tipo: msg` · `Tipo: ` vacío · `Tipo` solo · `Tipo:` solo · vacío · solo espacios · sin prefijo · multilínea · CRLF · líneas en blanco al principio · CDATA · entidades · marcado anidado |
| P5 contenido | ASCII · multibyte (2 y 4 bytes) · espacios y tabuladores · longitud 199, 200, 201 (AVL) |
| P6 testcase duplicado | verde+rojo · rojo+verde · rojo+rojo con motivos distintos · neutro+rojo · rojo+neutro |
| P7 fichero | UTF-8 inválido → `corrupt`, sin tests ni motivos |
| G1 agrupación entre pasadas | mismo tipo y mensaje · difieren solo en números / hex / UUID / hora · difieren en palabras · mismo mensaje y otro tipo · sin tipo ni texto · empate de `count` · pasada anómala o saltada |

Extracción del mensaje:

| P2 | P4 | `message` |
|---|---|---|
| una línea | * | el atributo (sin `Tipo: `) |
| varias líneas | * | su primera línea |
| ausente / vacío / espacios | PHPUnit · Pest 1 | la línea siguiente a la de identidad, sin `Tipo: ` |
| ausente / vacío / espacios | Pest | lo que sigue al nombre, sin `Tipo: `, hasta el salto de línea |
| ausente / vacío / espacios | `Tipo: ` vacío · `Tipo` solo · vacío · solo espacios | `""` |
| ausente / vacío / espacios | sin prefijo | primera línea del texto |

Reglas:

- **Identidad.** La primera línea es de identidad si contiene `::<name>` precedido de algo sin espacios y
  seguido de nada o de ` (`: se descarta entera. Si no, y el texto empieza por `<name>`, se quita el
  nombre. Con `name` vacío no se quita nada. Al atributo `message` no se le aplica.
- **Tipo.** Se quita `Tipo: ` como prefijo; una primera línea que es `Tipo` o `Tipo:` da mensaje vacío.
  `Error` no es prefijo de `Errors were found`.
- **Una línea.** La primera de lo que queda, **aunque esté vacía**: con mensaje vacío, la primera línea
  no vacía es la traza. Espacios colapsados; tope de 200 caracteres con `…` incluido.
- **Un motivo por testcase**: el primer `failure`/`error` en orden de documento. En un testcase
  duplicado, el de la primera aparición no verde.
- **Clave de grupo**: tipo + mensaje mostrado con UUID, tokens hexadecimales de 7 o más caracteres con
  algún dígito, y números (`5.123`, `12:34:56`) sustituidos por `#`. El grupo enseña el mensaje de la
  primera pasada en que apareció. Orden: `count` descendente y, en empate, aparición.

Costes aceptados:

- `…404 is identical to 200` y `…500 is identical to 200` son el mismo grupo (decisión del usuario:
  tipo + mensaje normalizado).
- Un junit sin atributo `message` cuyo texto empiece por casualidad por el nombre del test pierde ese prefijo.
- Dos mensajes iguales en sus primeros 199 caracteres son el mismo grupo: la clave sale del mensaje ya recortado.


## F. Las opciones del flow, pasada a pasada

Invariantes:

- **I1** — Las N pasadas corren siempre. Lo que corta una (un `needs` que falla, `fail-fast`, `timeout`) no
  llega a la siguiente.
- **I2** — Una pasada en la que el job de tests no escribe su junit, sea por lo que sea, sale de los
  recuentos de todos sus tests y se nombra en `anomalies`.
- **I3** — El exit code lo decide el informe: lo que haría fallar una ejecución suelta (un job sin junit en
  rojo, el `time-budget`) no lo cambia.

Clase patógena: la **primera** pasada cortada. Las demás las ejecuta el mismo `FlowExecutor`; si algo de la
primera quedara en él (el `fail-fast` ya disparado, el job que falló), no correría ninguna más.

| Factor | Clases de equivalencia |
|---|---|
| O1 qué impide que los tests corran | `needs` de un job que falla · `--fail-fast` tras un job que falla · `timeout` del propio job |
| O2 en qué pasadas | ninguna · la primera · todas |
| O3 qué hace fallar la ejecución sin tocar los tests | un job sin junit en rojo · `time-budget` con `fail-after` superado |
| O4 qué escribiría una ejecución suelta | `history-size` · `--save-history` · `reports` · `--report-*` |

| Opción | Pasadas | El job de tests | `T::t` | `anomalies` | Exit |
|---|---|---|---|---|---|
| `needs` · `--fail-fast` | ninguna | corre en todas | N pasadas | — | 0 |
| `needs` · `--fail-fast` | la primera | saltado en esa | N−1 pasadas | esa, `missing` | 0 |
| `needs` · `--fail-fast` | todas | no corre nunca | sin fila | todas, `missing` | 1, en `inconclusiveJobs` |
| `timeout` | la primera | matado en esa (cuenta como fallido) | N−1 pasadas | esa, `missing` | 0 |
| `timeout` | todas | matado siempre | sin fila | todas, `missing` | 1, en `inconclusiveJobs` |
| `time-budget` superado | todas | corre en todas | N pasadas | — | 0 (sin `--repeat`, 1) |
| O4 | — | — | — | — | no se escribe ni el historial ni ningún informe |

Tests: la sección «Table F» de `RepeatTest`.
