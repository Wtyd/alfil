# Ficheros de un merge en curso — tabla de factores

`MergeFilter::ownFiles()` decide qué ficheros distintos de `HEAD` son propios del merge. Lo
consumen `FileUtils::getModifiedFiles()` (modo `fast`, condiciones `only-files` de los hooks,
unión con el diff de `fast-branch`) y `FileUtils::getWorktreeDiffFiles()` (`fast-dirty`).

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

## C · `merge-files`

| Valor | Resultado |
|---|---|
| ausente, `own` | tablas A y B |
| `all` | el conjunto de siempre, sin aviso |
| otro | error de configuración |
| en las `options` de un flow | aviso; se ignora |

Aviso por stderr: solo si se excluye algo, y una vez por ejecución.
