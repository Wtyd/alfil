# Factores — `only-files` y `exclude-files` de una entrada

Componente: `FlowPreparer::resolveAdmissionSkipReason()`. Test: `FlowPreparerAdmissionTest`.

## Invariante

La regla mira **todos** los ficheros del modo en que corre ese job, estén o no en sus `paths`, y
solo decide si corre. No recorta nada: al que corre le llega lo que ese modo deja en sus `paths`,
cumpla la regla o no.

## 1. Regla × modo

| Factor | Clases |
|---|---|
| Modo en que corre el job | `full` · `fast` (lo que hay en staging) · `fast-branch` (la rama y staging) · `fast-dirty` (el árbol de trabajo) |
| Quién lo dice | la línea de comandos · el job · el flow |
| Ficheros del modo | alguno · ninguno · no se pueden calcular |

Tres entradas del mismo flow, cada una con un `only-files` que solo casa con un fichero: `staged`
con el de staging (A), `branch` con el de la rama (B) y `dirty` con el del árbol de trabajo (C).

| Modo | Ficheros del modo | `staged` recibe | `branch` recibe | `dirty` recibe |
|---|---|---|---|---|
| `full` | — | sus `paths` | sus `paths` | sus `paths` |
| `fast` | A | A | no casa | no casa |
| `fast-branch` | B, A | B, A | B, A | no casa |
| `fast-dirty` | C | no casa | no casa | C |
| `fast-branch` | no se pueden calcular; cae a `full` | sus `paths` | sus `paths` | sus `paths` |
| `fast`, `fast-branch` | ninguno | sin cambios | sin cambios | sin cambios |
| `fast-dirty` | no se pueden calcular (sin repositorio) | sin cambios | sin cambios | sin cambios |

**Clase patógena**: el modo lo dice el job o el flow. La regla y el recorte resuelven el modo cada
uno por su lado, y si no coinciden la regla mira los ficheros de otro modo, o ninguno.

Sin fila, hasta que se arreglen: `fast-branch` que cae a `fast` (`fast-branch-fallback: fast`), que hoy
corre sin mirar la regla; y sin cambios con el modo declarado en el job, que hoy da otro motivo.

## 2. Las dos reglas a la vez

Tiene que haber **un** fichero que cumpla las dos.

| `only-files` | `exclude-files` | Ficheros | Corre |
|---|---|---|---|
| `src/**` | `src/vendor/**` | uno cumple las dos; otro, ninguna | sí |
| `src/**` | `src/**` | todos cumplen `only-files`, ninguno se libra de `exclude-files` | no |
| `src/**` | `src/vendor/**` | **uno cumple `only-files` y otro distinto se libra de `exclude-files`** | no |

**Clase patógena**: la última. Con las reglas miradas por separado, cada una encuentra su fichero.

## 3. La regla de la referencia y la de la entrada

En un hook hay dos: la de la referencia decide si corre el flow, y la de cada entrada, si corre su job.

| La referencia pide `src/**`; la entrada, `src/Api/**` | El flow | Su job | El que lo necesita | Los demás |
|---|---|---|---|---|
| ningún fichero cumple la primera | no corre | – | – | – |
| uno cumple la primera y no la segunda | corre | saltado, por su regla | `needs api was skipped` | corren |
| uno cumple las dos | corre | corre | corre | corren |

`HookRunnerPatternMatchTest::the_files_are_checked_for_the_ref_and_then_for_each_entry_of_its_flow`.
