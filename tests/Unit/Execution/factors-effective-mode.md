# Modo en que corre un job — tabla de factores

El modo se puede declarar en cinco sitios y lo resuelven tres caminos distintos: `FlowRunner::prepare()`,
`FlowsRunner::prepare()` y `HookRunner::executeRef()`. Los tres acaban en `FlowPreparer::resolveMode()`.
Test: `EffectiveModeTest`.

## Invariante

Lo lance quien lo lance, el job corre en el modo del primero de estos niveles que declare uno:

1. la línea de comandos: `--fast`, `--fast-branch`, `--fast-dirty` o `--files`
2. `execution` del job
3. `execution` de la referencia del hook
4. la regla `on` del flow que casa con la rama
5. `execution` del flow
6. `full`

Sale de leer juntas dos páginas de la documentación: `execution-modes.md` («Where to set the mode») ordena
1, 2, 3 y 6, y `configuration/flows.md` («Resolution cascade») ordena 1, 4, 5 y 6. Que el job gane a `on` no
lo dice ninguna con esas palabras: si se decidiera lo contrario, cambian las filas 21, 24, 27, 29, 30, 32,
33, 35 y 36.

## Qué se mira

Los ficheros que recibe el job. La cabecera `Settings:` y el `executionMode` del JSON cuentan lo que resolvió
`EffectiveOptionsResolver`, y eso no lo prueba: en la fila 25, `flow` dice `full` y el job recibe solo lo que
hay en staging.

## Factores

| Factor | Clases |
|---|---|
| Ruta | `flow` · `flows` con un flow · hook |
| Línea de comandos | nada · un modo · `--files` (el hook no tiene) |
| `execution` del job | no declara · `full` · reduce |
| `execution` de la referencia | no declara · `full` · reduce (solo el hook) |
| `on` | no declara · no casa con la rama · casa y dice `full` · casa y reduce |
| `execution` del flow | no declara · `full` · reduce |

`full` va aparte de los que reducen porque el código lo trata aparte. Y cada nivel reduce con un modo distinto
(`fast` el flow, `fast-dirty` el job, `fast-branch` la regla `on`) para que los ficheros digan cuál ganó.

## `on` × flow × job, sin nada en la línea de comandos

«—» es que no lo declara. Las que hoy corren en otro modo van sin test: entran en `declaredModes` con su arreglo.

| # | `on` | flow | job | Corre en | `flow` | `flows` | hook |
|---|---|---|---|---|---|---|---|
| 1 | — | — | — | `full` | sí | sí | sí |
| 2 | — | — | `full` | `full` | sí | sí | sí |
| 3 | — | — | `fast-dirty` | `fast-dirty` | sí | sí | sí |
| 4 | — | `full` | — | `full` | sí | sí | sí |
| 5 | — | `full` | `full` | `full` | sí | sí | sí |
| 6 | — | `full` | `fast-dirty` | `fast-dirty` | sí | sí | sí |
| 7 | — | `fast` | — | `fast` | sí | **hoy no**: `full` | sí |
| 8 | — | `fast` | `full` | `full` | **hoy no**: `fast` | sí | sí |
| 9 | — | `fast` | `fast-dirty` | `fast-dirty` | **hoy no**: `fast` | sí | sí |
| 10 | no casa | — | — | `full` | sí | sí | sí |
| 11 | no casa | — | `full` | `full` | sí | sí | sí |
| 12 | no casa | — | `fast-dirty` | `fast-dirty` | sí | sí | sí |
| 13 | no casa | `full` | — | `full` | sí | sí | sí |
| 14 | no casa | `full` | `full` | `full` | sí | sí | sí |
| 15 | no casa | `full` | `fast-dirty` | `fast-dirty` | sí | sí | sí |
| 16 | no casa | `fast` | — | `fast` | sí | sí | sí |
| 17 | no casa | `fast` | `full` | `full` | **hoy no**: `fast` | **hoy no**: `fast` | sí |
| 18 | no casa | `fast` | `fast-dirty` | `fast-dirty` | **hoy no**: `fast` | **hoy no**: `fast` | sí |
| 19 | `full` | — | — | `full` | sí | sí | sí |
| 20 | `full` | — | `full` | `full` | sí | sí | sí |
| 21 | `full` | — | `fast-dirty` | `fast-dirty` | sí | sí | sí |
| 22 | `full` | `full` | — | `full` | sí | sí | sí |
| 23 | `full` | `full` | `full` | `full` | sí | sí | sí |
| 24 | `full` | `full` | `fast-dirty` | `fast-dirty` | sí | sí | sí |
| 25 | `full` | `fast` | — | `full` | **hoy no**: `fast` | sí | **hoy no**: `fast` |
| 26 | `full` | `fast` | `full` | `full` | sí | sí | sí |
| 27 | `full` | `fast` | `fast-dirty` | `fast-dirty` | sí | sí | sí |
| 28 | `fast-branch` | — | — | `fast-branch` | sí | sí | **hoy no**: `full` |
| 29 | `fast-branch` | — | `full` | `full` | **hoy no**: `fast-branch` | **hoy no**: `fast-branch` | sí |
| 30 | `fast-branch` | — | `fast-dirty` | `fast-dirty` | **hoy no**: `fast-branch` | **hoy no**: `fast-branch` | sí |
| 31 | `fast-branch` | `full` | — | `fast-branch` | sí | sí | **hoy no**: `full` |
| 32 | `fast-branch` | `full` | `full` | `full` | **hoy no**: `fast-branch` | **hoy no**: `fast-branch` | sí |
| 33 | `fast-branch` | `full` | `fast-dirty` | `fast-dirty` | **hoy no**: `fast-branch` | **hoy no**: `fast-branch` | sí |
| 34 | `fast-branch` | `fast` | — | `fast-branch` | sí | sí | **hoy no**: `fast` |
| 35 | `fast-branch` | `fast` | `full` | `full` | **hoy no**: `fast-branch` | **hoy no**: `fast-branch` | sí |
| 36 | `fast-branch` | `fast` | `fast-dirty` | `fast-dirty` | **hoy no**: `fast-branch` | **hoy no**: `fast-branch` | sí |

## Referencia del hook × job

Un hook a un flow, sin modo en la referencia, es la tabla de arriba. Con modo, el `execution` del flow da
igual: cada fila se prueba con el flow sin declarar, con `full` y con `fast-branch`.

| Referencia | Job | Corre en | Hook a un flow | Hook a un job |
|---|---|---|---|---|
| — | — | `full` | arriba | sí |
| — | `full` | `full` | arriba | sí |
| — | `fast` | `fast` | arriba | sí |
| `full` | — | `full` | sí | sí |
| `full` | `full` | `full` | sí | sí |
| `full` | `fast` | `fast` | **hoy no**: `full` | **hoy no**: `full` |
| `fast` | — | `fast` | sí | sí |
| `fast` | `full` | `full` | **hoy no**: `fast` | **hoy no**: `fast` |
| `fast` | `fast` | `fast` | sí | sí |

## Línea de comandos

| Línea de comandos | `on` | flow | job | Recibe | `flow` | `flows` |
|---|---|---|---|---|---|---|
| `--fast` | `full` | `full` | `full` | los de `fast` | sí | sí |
| `--fast-branch` | `fast` | `fast` | `fast-dirty` | los de `fast-branch` | sí | sí |
| `--fast-dirty` | — | `fast` | `full` | los de `fast-dirty` | sí | sí |
| `--files` | `fast-branch` | `full` | `fast-dirty` | los que se le dan | sí | sí |

## Por qué fallan las «hoy no»

- `FlowRunner::prepare()` y `FlowsRunner::prepare()` pasan el modo resuelto a `FlowPreparer` como si viniera de
  la línea de comandos, y así gana al del job (8, 9, 17, 18, 29, 30, 32, 33, 35 y 36).
- No lo pasan cuando es `full`: en la 25, `flow` cae al `execution` del flow.
- `FlowsRunner::prepare()` solo lo pasa si el flow declara `on`, y el flow que construye `prepareMultiple()` no
  lleva `execution`: en la 7 no queda ninguno.
- `HookRunner::executeRef()` no mira `on` (25, 28, 31 y 34) y pasa el modo de la referencia como el de la línea
  de comandos, que gana al del job.

Quitar sin más el `!== FULL`, o hacer que el hook pase el modo de `on`, arregla unas filas y rompe otras que
hoy salen bien: por eso tienen test también las que ningún fallo toca.

## Fuera de la tabla

La documentación no dice qué debe pasar en ninguno de estos casos: `on` con una referencia que declara modo, y
`flows` con varios flows que declaran modos distintos. `flows.options.execution`, el nivel 4 de «Resolution
cascade», no existe en el código.
