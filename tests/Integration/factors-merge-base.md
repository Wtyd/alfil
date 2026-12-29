# Factores — commit común con la rama principal

Componente: `MergeBaseFinder::find(string $mainBranch): ?string` (lo usa
`FileUtils::getBranchDiffFiles()`, modo `--fast-branch`).

## Invariante

Devuelve el commit común de HEAD y la rama principal siempre que esté a menos de 1250 commits de
las dos puntas (50 + 200 + 1000) y el remoto conteste en 60 s. Si no, `null`, nunca un error ni una
espera sin fin. No hace ningún `fetch` en un clon al que no le falta nada.

## Factores

| Factor | Clases de equivalencia | Valores |
|---|---|---|
| Clon | completo, completo de una rama, superficial de una rama, superficial de todas, superficial con profundidad suficiente | `git clone` con `--single-branch`, `--depth`, `--no-single-branch` |
| Distancia al ancestro, rama principal | dentro del paso 1, del 2, del 3, fuera del límite | 1, 5, 49 / 51, 120 / 400, 1249 / 1250, 1300 |
| Distancia al ancestro, rama propia | igual | 0, 1, 48 / 60, 130 / 400, 1249 / 1250, 1300 |
| HEAD | rama, desacoplado, commit local que el remoto no tiene | |
| Remoto | accesible, inaccesible, no configurado, no contesta, rechaza pedir un commit por su id (protocolo anterior a git 2.18) | |
| Rama principal | en el remoto, solo en local, en ninguno | `main`, `ghost` |
| Historias | con ancestro común, sin él | rama `--orphan` |

## Tabla

| Clon | Distancia | Remoto | Rama principal | Esperado | ¿fetch? | Estado pre-fix |
|---|---|---|---|---|---|---|
| completo | cualquiera | — | remoto | commit | no | OK |
| completo de una rama | cualquiera | accesible | remoto | commit | sí | **`null`**, y el clon quedaba superficial |
| superficial, profundidad suficiente | dentro | — | remoto | commit | no | OK |
| superficial | pasos 1, 2 y 3, en cada punta | accesible | remoto | commit | sí | **`null`** |
| superficial | dentro, HEAD desacoplado o con commit local | accesible | remoto | commit | sí | **`null`** |
| superficial | dentro | rechaza ids | remoto | commit | sí | **`null`** |
| superficial | fuera del límite en la principal (1250, 1300) | accesible | remoto | `null` | sí | `null` |
| superficial | fuera del límite en la rama propia o en las dos (1250, 1300) | accesible | remoto | `null` | sí | **commit** con git 2.39: llegaba a 2450 |
| superficial | — | inaccesible, sin remoto, no contesta | — | `null` | intento | `null`; sin límite si no contesta |
| cualquiera | — | accesible | ninguno | `null` | intento | `null` |
| completo | — | sin remoto | local | commit | no | OK |
| completo | sin ancestro común | accesible | remoto | `null` | **no** | `null`, con fetch |

## Clases patógenas

- **La rama propia lejos del ancestro** con la principal cerca: `git fetch --deepen` solo alarga lo
  que lleva a los commits que se piden. Pidiendo solo la rama principal, HEAD se queda en un commit
  y no aparece el ancestro por muchos pasos que se den. Se piden también los commits donde se corta
  la historia de HEAD (no el propio HEAD: puede ser un commit que el remoto no ha visto).
- **Primer paso con `--deepen`**: la rama principal todavía no está en el clon y `--deepen` no le
  pone límite, así que bajaría toda su historia. El primer paso usa `--depth`.
- **La principal y los cortes de HEAD en el mismo fetch** (git 2.56; con 2.39 no pasa): el fetch
  sale con 0, alarga HEAD y deja la principal como estaba, así que solo cuenta el primer paso.
  Van en dos fetch, primero los cortes (su fallo no cuenta: un servidor puede negarse a servir
  commits por id) y después la principal, cuyo `FETCH_HEAD` es el que queda.
- **Mantenimiento en segundo plano entre dos fetch** (git 2.56 lo lanza con `--detach` al acabar
  cada fetch): el fetch siguiente falló de forma intermitente en CI con la principal a medias.
  Hipótesis no confirmada (no se ve su stderr): compiten por el cerrojo de `.git/shallow`. Los
  fetch van con `-c maintenance.auto=false`, y `its_fetches_start_no_maintenance` lo ve con
  cualquier git: mira qué comandos lanza cada fetch, no si llegan a competir.
- **Pedir una raíz como si fuera un corte**: con git 2.39 cada `--deepen` alarga todos los cortes
  del clon, así que un segundo fetch por paso alargaría otra vez la principal y el límite de
  profundidad se doblaría. Solo se piden los commits de HEAD que están en `.git/shallow`.
- **La rama propia fuera del límite** (git 2.39; con 2.56 no pasa): por lo mismo, cuando HEAD sí
  tiene cortes los dos fetch de cada paso alargaban las dos ramas dos veces (50 + 2·200 + 2·1000 =
  2450), y una base a 1300 commits se encontraba. Lo vio el QA de la rc-4.2.0. Desde el segundo paso
  la principal solo se pide si su historia sigue cortada donde estaba antes del fetch de los cortes
  de HEAD: si ese fetch ya la alargó (2.39), o si ya está completa, no hay segundo fetch. Con 2.56
  los cortes de la principal no se mueven y la secuencia de comandos es la de antes.

Cobertura: `MergeBaseFinderTest` (todas las filas; las de varios pasos solo fallan con git 2.56, en CI,
y las de la rama propia fuera del límite solo con git 2.39),
`ExecutionModesReleaseTest::phar_fast_branch_analyses_only_the_branch_in_a_shallow_clone` y
`::phar_fast_branch_looks_1250_commits_back_along_the_branch` (la frontera 1249 / 1250 en la rama propia,
contra el binario y con el git de cada runner).

## Rama principal que se le pide

Invariante: la de `main-branch`; la que se detecta en el repositorio solo vale si no hay ninguna configurada.

| `main-branch` | Detectada | Se compara con |
|---|---|---|
| `develop` | `main` | `develop` |
| — | `main` | `main` |
| `develop` | — | `develop` |
| — | — | nada: no se pide el diff |

Clase patógena: la primera. Con la detectada por delante el run sigue en verde y solo cambia qué ficheros se
analizan. Por cada comando: `FlowRunnerTest`, `FlowsRunnerTest` y `JobRunnerTest`, en
`the_configured_main_branch_wins_over_the_detected_one`.

## Clon de un runner

| Qué baja la CI | HEAD | `main-branch` | Se analiza |
|---|---|---|---|
| la rama, con un commit | la rama | configurada | lo de la rama |
| el merge de la PR, con un commit | suelto, en el merge | de `GITHUB_BASE_REF` | lo de la rama, y no lo que `main` haya avanzado |

`ExecutionModesReleaseTest::phar_fast_branch_analyses_only_the_branch_in_a_shallow_clone`.

## Motivo del fallo (BUG-53)

`getFailure()` dice por qué `find()` devolvió `null`; `null` cuando encontró el commit. Cada
camino que termina en `null` fija el suyo, y el fallback a la rama local lo borra si encuentra el
commit. El fallo del fetch de los cortes de HEAD no cuenta: se borra en cuanto llega la principal.

| Camino | Motivo |
|---|---|
| superficial, fuera del límite | `not in the last 1250 commits of each branch` |
| fetch fallido (sin remoto, inaccesible, rama que no está) | `could not fetch <main> from origin` |
| se agotan los 60 s (antes o durante un fetch) | `fetching from origin took more than 60s` |
| completo sin ancestro común, o deja de ser superficial sin él | `the branches share no history` |
| encontrado | `null` |

`FileUtils::getBranchDiffFailure()` lo envuelve en `no common ancestor with origin/<main> (<motivo>)`
y `FlowPreparer` avisa una vez por run: `fast-branch: <frase>. Running <fallback>.` Tabla del aviso
en `tests/Unit/Execution/FlowPreparerBranchFallbackWarningTest.php`.
