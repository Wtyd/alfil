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
| Distancia al ancestro, rama principal | dentro del paso 1, del 2, del 3, fuera del límite | 1, 5, 49 / 51, 120 / 400 / 1300 |
| Distancia al ancestro, rama propia | igual | 0, 1, 48 / 60, 130 |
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
| superficial | fuera del límite | accesible | remoto | `null` | sí | `null` |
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
  fetch van con `-c maintenance.auto=false`.
- **Pedir una raíz como si fuera un corte**: con git 2.39 cada `--deepen` alarga todos los cortes
  del clon, así que un segundo fetch por paso alargaría otra vez la principal y el límite de
  profundidad se doblaría. Solo se piden los commits de HEAD que están en `.git/shallow`.

Cobertura: `MergeBaseFinderTest` (todas las filas; las de varios pasos solo fallan con git 2.56, en CI) y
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
