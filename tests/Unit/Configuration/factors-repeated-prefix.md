# Factores — prefijo de ejecutable repetido

Componente: `RepeatedExecutablePrefix::warnings()`.
Test: `RepeatedExecutablePrefixTest` (unitario, decision table) y `CheckConfigurationFileJsonTest` (cableado).

El comando que recibe el checker es el que construye el job **sin prefijo** (conf:check no lo aplica):
el prefijo sale repetido cuando ese comando ya empieza por él.

## Factores

| Factor | Clases | Frontera |
|---|---|---|
| A. Origen del prefijo | global (`flows.options`) · options de un flow · `executable-prefix` propio del job · job con `''` (opt-out) · job con un valor que no es una cadena · ninguno | opt-out con global declarado |
| B. Comparación | igual palabra a palabra · `./x` frente a `x` (y al revés) · comparte solo parte de la palabra (`./x-2`) · prefijo de varias palabras (`docker exec app`) completo / solo las primeras palabras · espacios repetidos · el comando es solo el prefijo | `./x-2`, multi-palabra parcial |
| C. Participación en flows | en ningún flow · en un flow · en dos flows con prefijos distintos · en un meta-flow | dos flows |
| D. Prefijo del flow | igual que el global · distinto · `''` | `''` en flow con global declarado |

## Decision table

| # | A | B | C/D | Esperado |
|---|---|---|---|---|
| 1 | flow | igual | un flow | 1 warning que nombra job y flow (AC-001) |
| 2 | job propio | igual | — | 1 warning que dice "its own 'executable-prefix'" |
| 3 | opt-out `''` + global | igual | — | nada (AC-002) |
| 4 | global | parcial `./x-2` | — | nada (AC-003) |
| 5 | global | `./x` vs `x` | — | warning |
| 6 | global | `x` vs `./x` | — | warning |
| 7 | global | multi-palabra completo | — | warning |
| 8 | global | multi-palabra, solo las 2 primeras | — | nada |
| 9 | global | espacios repetidos | — | warning |
| 10 | global | comando == prefijo | — | warning |
| 11 | global | igual | en ningún flow | warning que nombra `flows.options` |
| 12 | flow A = P, flow B = Q | empieza por P | dos flows | warning solo para P y flow A |
| 13 | global P + flow `''` | empieza por P | job solo en ese flow | warning por `flows.options` (lo usa `alfil job`) |
| 14 | ninguno | — | — | nada |
| 15 | global P y flow A = P | igual | un flow | un único warning (no duplicado por flow) |
| 16 | job propio que no es una cadena + global | igual | — | nada: es un error de `JobConfiguration`, y `conf:check` sigue leyendo el fichero para decirlo |
