# Ficheros de un merge en curso — tabla de factores

`MergeFilter::ownFiles()` decide qué ficheros distintos de `HEAD` son propios del merge. Lo
consumen `FileUtils::getModifiedFiles()` (modo `fast`, unión con el diff de `fast-branch`) y
`FileUtils::getWorktreeDiffFiles()` (`fast-dirty`). Lo que dejan fuera lo dice
`FileUtils::getMergedFilesLeftOut()`: no se revisa, pero cuenta para decidir qué corre (tablas E y F).

## A · Qué le pasó al fichero (merge con conflictos, un solo padre fusionado)

| # | Fichero | vs `HEAD` | vs `MERGE_HEAD` | Conflicto | ¿Se revisa? |
|---|---|---|---|---|---|
| A1 | nuevo o cambiado solo en la otra rama, tal cual | ≠ | = | no | no |
| A2 | cambiado en las dos, fusión automática | ≠ | ≠ | no | sí |
| A3 | cambiado en la otra y retocado a mano | ≠ | ≠ | no | sí |
| A4 | conflicto resuelto a mano | ≠ | ≠ | sí | sí |
| A5 | conflicto resuelto con la versión de la otra rama | ≠ | = | sí | sí |
| A6 | conflicto resuelto con la versión propia | = | ≠ | sí | sí |
| A7 | conflicto resuelto borrándolo | — | — | sí | no: no hay fichero |
| A8 | cambiado solo en la rama propia | = | ≠ | no | no |
| A9 | conflicto sin resolver (solo `fast-dirty`) | ≠ | ≠ | sí | sí |
| A10 | sin seguimiento (solo `fast-dirty`) | — | — | no | sí, siempre |
| A11 | añadido al stage durante el merge | ≠ | ≠ | no | sí |

## B · Estado de git

| # | Estado | Conjunto |
|---|---|---|
| B1 | sin merge | el de siempre |
| B2 | merge con conflictos | tabla A |
| B3 | merge limpio con `--no-commit` | tabla A (solo A1-A3, A8, A11) |
| B4 | octopus con `--no-commit` | distintos de todos los padres |
| B5 | merge en un worktree enlazado (`.git` es un fichero) | tabla A |
| B6 | `git commit -a` (índice temporal) | tabla A |
| B7 | `git merge --squash` | el de siempre: no hay `MERGE_HEAD` |
| B8 | commit siguiente a un merge con conflictos | el de siempre |
| B9 | `git cherry-pick` parado en un conflicto | el de siempre: lo anota en `CHERRY_PICK_HEAD` |
| B10 | `git rebase` parado en un conflicto | el de siempre: lo anota en `REBASE_HEAD` |
| B11 | merge sin conflictos, en el hook `pre-merge-commit` | todo lo que trae: git aún no ha escrito `MERGE_HEAD` |

## C · `merge-files`

| Valor | Resultado |
|---|---|
| ausente, `own` | tablas A y B |
| `all` | el conjunto de siempre, sin aviso |
| otro | error de configuración |
| en las `options` de un flow | aviso; se ignora |

Aviso por stderr: solo si se excluye algo, y una vez por ejecución.

## D · Comando y modo (`MergeFilesTest::invocations`)

| Modo | Qué mira | `flow` | `flows` | `job` |
|---|---|---|---|---|
| `fast` | el índice | sí | sí | sí |
| `fast-dirty` | el árbol de trabajo y lo que no tiene seguimiento | sí | — | — |
| `fast-branch` | el diff de la rama y el índice: lo del merge solo está en el índice | sí | sí | sí |

Cada fila, con `merge-files` ausente y con `all`.

## E · El merge no cambia nada propio

La lista sale vacía, igual que sin cambios. `FileUtils::getMergedFilesLeftOut()` distingue los dos
casos y lo consume `ExecutionContext::isEffectiveSetEmpty()`.

| # | Lista | ¿Se dejó algo fuera? | Job | Resultado |
|---|---|---|---|---|
| E1 | vacía | no | cualquiera | saltado: `no changes to validate` |
| E2 | vacía | sí | no recibe ficheros | corre entero |
| E3 | vacía | sí | recibe ficheros | saltado: `no staged files match its paths` |
| E4 | con ficheros | sí | no recibe ficheros | corre entero |

Clase patógena: E2. `pre-merge-commit` corre antes de que git anote el merge y lo ve entero; si lo
bloquea, el merge queda en curso sin nada propio, y sin E2 bastaba con repetir `git commit` para que
entrase sin pasar los tests.

E1-E3 por modo, en `FlowPreparerTest::modeFilteringDecisionTable` (filas 4-7, 12-14, 21-23 y 26-31);
con git, `MergeFilterTest`, `MergeFilesTest` y, desde el binario, `MergeFilesReleaseTest`.

## F · `only-files` / `exclude-files` durante un merge

Deciden **si corre** algo, así que miran todo lo que trae el merge: lo propio y lo que viene tal cual.
Valen igual en la referencia de un hook (`HookRunner`) y en la entrada de un flow
(`ExecutionContext::getChangeSet()`), en los tres modos rápidos.

| # | Regla | Casa con | ¿Hay algo propio? | Resultado |
|---|---|---|---|---|
| F1 | ninguna | — | no | corre |
| F2 | `only-files` | lo que viene tal cual | no · sí | corre |
| F3 | `only-files` | lo propio | sí | corre |
| F4 | `only-files` | nada | no · sí | saltado |
| F5 | `exclude-files` | nada | no | corre |
| F6 | `exclude-files` | lo que viene tal cual | no | saltado: no queda nada |
| F7 | `exclude-files` | lo que viene tal cual | sí | corre |
| F8 | `exclude-files` | lo propio | sí | corre |
| F9 | `exclude-files` | las dos cosas | sí | saltado |

Un job que recibe ficheros, admitido por F2, sigue sin revisar lo que viene tal cual.

Clase patógena: F2, F5 y F8. Mirando solo lo propio, los tests se saltaban y el merge que habían
parado entraba con repetir `git commit`.

En `FlowPreparerAdmissionTest::rulesOverAMerge` y `HookRunnerTest::conditionsOverAMerge`; con git,
`MergeFilesTest::hookConditions` y `MergeFilesReleaseTest::rules`.
